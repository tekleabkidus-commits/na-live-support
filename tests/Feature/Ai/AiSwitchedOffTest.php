<?php

declare(strict_types=1);

use App\Domain\Ai\Guards\FixturesOnlyEgress;
use App\Domain\Ai\Providers\FakeDriver;
use App\Domain\Ai\Providers\ProviderRegistry;
use App\Jobs\Ai\GenerateTicketSubject;
use App\Jobs\Ai\OcrReceiptConsumer;
use App\Jobs\Ai\TranscribeVoiceConsumer;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/*
|--------------------------------------------------------------------------
| ADR 0026 §6 "AI off must be quiet" — the AI jobs that start by themselves
|--------------------------------------------------------------------------
|
| With EGRESS_OFF=ai the owner has decided that there is no AI. A job that
| finds this out must end, not fail: three attempts and a line in failed_jobs
| for every new ticket is an alarm about nothing, and ops:doctor repeats it.
| A provider that is ON and does not answer is a different thing. It keeps the
| Doc 09 FS-03 path: three attempts, then the failed job somebody must see.
|
| These run on the REAL queue worker (database queue, queue:work), because
| "no failed job" is the worker's verdict, not the job's.
*/

/** The job's event for a ticket (or its first message) whose customer has just written. */
function selfStartedAiJob(string $job): object
{
    [, $tenantId, $conversation, $ticket] = copilotScene();
    Cache::flush(); // no provider is remembered as broken from an earlier test
    $messageId = copilotCustomerMessage($tenantId, $conversation, '[FIXTURE] my deposit has not arrived');
    if ($job === GenerateTicketSubject::class) {
        return (object) ['ticket' => $ticket->identifier(), 'message' => $messageId, 'event' => inboxSeedEvent('ticket.created', ['tenant_id' => $tenantId, 'ticket_id' => $ticket->identifier(), 'conversation_id' => $conversation->identifier(), 'customer_id' => $ticket->customer_id, 'source' => 'ai_handoff', 'actor_type' => 'ai', 'actor_id' => null])];
    }

    // The same provider also reads files, so that its trouble is met by these jobs too (ADR 0088).
    config(['ai.default_routing.image' => $addis = [['provider' => 'addis', 'model' => 'm']], 'ai.default_routing.audio' => $addis]);
    ob_start();
    imagejpeg(imagecreatetruecolor(20, 20));
    Storage::fake((string) config('media.disk'))->put($key = "t/{$tenantId}/fixture-0", (string) ob_get_clean());
    DB::table('messages')->where('id', $messageId)->update(['media' => json_encode([$job === TranscribeVoiceConsumer::class ? ['kind' => 'voice', 'mime' => 'audio/ogg', 'storage_key' => $key, 'scan_status' => 'clean'] : ['kind' => 'photo', 'mime' => 'image/jpeg', 'storage_key' => $key, 'scan_status' => 'clean']])]);

    return (object) ['ticket' => $ticket->identifier(), 'message' => $messageId, 'event' => inboxSeedEvent(
        $job === TranscribeVoiceConsumer::class ? 'media.needs_transcript' : 'media.needs_ocr',
        ['tenant_id' => $tenantId, 'message_id' => $messageId, 'index' => 0, 'storage_key' => '[FIXTURE] fixture/key'],
    )];
}

/** Queue it, and let a real worker try it until the line is empty. */
function workUntilDone(string $job, string $eventId): void
{
    config(['queue.default' => 'database']);
    $tenantId = app(App\Support\Tenancy\TenantContext::class)->tenantId();
    dispatch(new $job($eventId));
    expect(DB::table('jobs')->count())->toBe(1, 'nothing was queued — the test would prove nothing');
    // --memory: the worker runs inside the test process. A full run is over the default 128 MB, and
    // the worker would then stop after the first attempt.
    Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'ai,ai-background', '--stop-when-empty' => true, '--sleep' => 0, '--memory' => 1024]);
    expect(DB::table('jobs')->count())->toBe(0);
    bindTenant($tenantId);
}

dataset('AI jobs that start by themselves', [
    'the ticket subject' => [GenerateTicketSubject::class],
    'the text of a voice message' => [TranscribeVoiceConsumer::class],
    'the reading of a receipt photo' => [OcrReceiptConsumer::class],
]);

it('AI switched off: the job ends quietly — no failed job, and nothing is written', function (string $job): void {
    $scene = selfStartedAiJob($job);
    $media = DB::table('messages')->where('id', $scene->message)->value('media');
    $decisions = DB::table('ai_decisions')->count();
    switchAiOff();

    // Many customers: after five refusals the provider also counts as "broken". Still quiet.
    foreach (range(1, 7) as $ignored) {
        workUntilDone($job, $scene->event);
    }

    expect(DB::table('failed_jobs')->pluck('exception')->map(fn (string $e): string => strtok($e, "\n"))->all())->toBe([])
        ->and(DB::table('tickets')->where('id', $scene->ticket)->value('subject'))->toBeNull()
        ->and(DB::table('messages')->where('id', $scene->message)->value('media'))->toBe($media)
        ->and(DB::table('ai_decisions')->count())->toBe($decisions);
})->with('AI jobs that start by themselves');

it('AI switched on, but the provider does not work: the job still fails where people can see it', function (string $job, string $trouble): void {
    $scene = selfStartedAiJob($job);
    switchAiOff();
    match ($trouble) {
        'it answers with an error' => (function (): void {
            config(['egress.off' => ['sms']]);
            Http::fake(['api.addisassistant.com/*' => Http::response('', 500)]);
        })(),
        // A typing mistake in the address is not a decision to have no AI.
        'its address is wrong' => config(['ai.providers.addis.base_url' => 'https://api.addisassistant.example/v1']),
        // One provider is off, the other is on and broken: AI is not off.
        'the second one in the chain is broken' => (function (): void {
            app(ProviderRegistry::class)->swap('fake-second', new FakeDriver(new FixturesOnlyEgress));
            $chain = [['provider' => 'addis', 'model' => 'm'], ['provider' => 'fake-second', 'model' => 'm']];
            config(['ai.default_routing.fast' => $chain, 'ai.default_routing.strong' => $chain, 'ai.default_routing.image' => $chain, 'ai.default_routing.audio' => $chain]);
        })(),
    };

    workUntilDone($job, $scene->event);

    expect(DB::table('failed_jobs')->count())->toBe(1)
        ->and(DB::table('failed_jobs')->value('exception'))->toContain('AllProvidersExhausted');
})->with('AI jobs that start by themselves')->with(['it answers with an error', 'its address is wrong', 'the second one in the chain is broken']);
