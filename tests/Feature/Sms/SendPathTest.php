<?php

declare(strict_types=1);

use App\Domain\Sms\Broadcasts\BroadcastWriter;
use App\Domain\Sms\Catalog\SendableEvent;
use App\Domain\Sms\Dlr\DlrApplier;
use App\Domain\Sms\Pipeline\EnqueueSms;
use App\Domain\Sms\Pipeline\SendPipeline;
use App\Domain\Sms\Pipeline\SendRequest;
use App\Jobs\Sms\SendSmsJob;
use App\Models\SmsGateway;
use App\Models\SmsMessage;
use App\Models\SmsTemplate;
use App\Support\Settings\SettingsRepository;
use App\Support\Timers\DueSet;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;

require_once __DIR__.'/PipelineSupport.php';

/*
| Doc 14 FR-05 / FR-11 / FR-13 / FR-17 / EC-12 — what the first real SMS would meet, read against the vendor's notes
| (docs/vendors/GEEZSMS-API-NOTES.md): a test that is really sent, a wait that has no small limit, a cancel that holds
| for the rows already in the lane, a refusal said inside a 200, a report about a message that got no id.
*/

/** @param array<string, mixed> $s */
function sendPathEnqueue(array $s, SendableEvent $event = SendableEvent::TicketResolved): SmsMessage
{
    $id = DB::transaction(fn () => app(EnqueueSms::class)->enqueue(new SendRequest($event, $s['ticket']->customer_id, $s['ticket']->identifier())))->smsMessageId;

    return SmsMessage::query()->findOrFail($id);
}

it('FR-05: a test-send leaves: its row is handed to the lane and reaches the gateway', function (): void {
    $s = smsPipeScene(['sms.templates.view', 'sms.templates.edit']);
    Queue::fake();
    $template = SmsTemplate::query()->where('event', 'ticket_resolved')->where('language', 'en')->firstOrFail();

    $id = $this->actingAs($s['user'], 'staff')->postJson('https://localhost/admin/sms/api/templates/'.$template->identifier().'/test-send', ['phone' => '+251900005678'])->assertStatus(201)->json('sms_message_id');
    bindTenant($s['tenant']);
    Queue::assertPushedOn('sms-transactional', SendSmsJob::class, fn (SendSmsJob $job): bool => $job->smsMessageId === $id);
    smsPipeRunJob($id);
    expect(DB::table('sms_messages')->where('id', $id)->first(['state', 'is_test', 'provider_id']))->state->toBe('sent')->is_test->toBeTrue()->provider_id->not->toBeNull();
});

it('T-04 / EC-12: the job may wait as long as its message may, however often it is given back; its log does not grow with every look', function (): void {
    $s = smsPipeScene();
    Queue::fake();
    $row = sendPathEnqueue($s);

    Queue::assertPushed(SendSmsJob::class, fn (SendSmsJob $job): bool => abs($job->retryUntil - time() - 24 * 3600) < 30 && ! property_exists($job, 'tries'));

    foreach (SmsGateway::query()->get() as $gateway) { // the shape of every gateway is used up for a long time
        Redis::connection('volatile')->command('hmset', ['t:'.$row->tenant_id.':sms-rate:gw:'.$gateway->identifier(), ['tokens' => '-100000', 'ts' => (string) microtime(true)]]);
    }
    expect(app(SendPipeline::class)->run($row->identifier()))->toBe(1);
    $length = count($row->refresh()->guard_log);
    foreach (range(1, 5) as $n) {
        app(SendPipeline::class)->run($row->identifier());
    }
    expect($row->refresh()->state)->toBe('queued')->and(count($row->guard_log))->toBe($length);
});

it('EC-12: every row that becomes `queued` has an end: also one that a hold released', function (): void {
    $s = smsPipeScene();
    Queue::fake();
    app(SettingsRepository::class)->set('sms.hold_all_sends', true);
    $row = sendPathEnqueue($s);
    expect($row->state)->toBe('held');
    $member = DueSet::member($row->tenant_id, $row->identifier());
    $far = (int) ((microtime(true) + 90000) * 1_000_000);
    expect(app(DueSet::class)->due('sms_queued_ttl', $far))->not->toContain($member);

    app(SettingsRepository::class)->set('sms.hold_all_sends', false);
    $this->artisan('sms:release-held', ['--now' => (int) ((microtime(true) + 120) * 1_000_000)])->assertSuccessful();
    bindTenant($s['tenant']);
    expect($row->refresh()->state)->toBe('queued')->and(app(DueSet::class)->due('sms_queued_ttl', $far))->toContain($member);
});

it('EC-12: a sweep that looks a moment too early asks again at the end of the waiting time, and does not forget the row', function (): void {
    $s = smsPipeScene();
    Queue::fake();
    $row = sendPathEnqueue($s);
    $member = DueSet::member($row->tenant_id, $row->identifier());
    $end = (int) $row->refresh()->queued_at->format('Uu') + 24 * 3600 * 1_000_000;
    app(DueSet::class)->schedule('sms_queued_ttl', $member, $end - 800_000); // the job's clock counts whole seconds

    $this->artisan('sms:sweep-queued-ttl', ['--now' => $end - 400_000])->assertSuccessful();
    bindTenant($s['tenant']);
    expect($row->refresh()->state)->toBe('queued');
    $this->artisan('sms:sweep-queued-ttl', ['--now' => $end + 1])->assertSuccessful();
    bindTenant($s['tenant']);
    expect($row->refresh()->state)->toBe('failed')->and($row->fail_reason)->toBe('no_route_available');
});

it('FR-17: a cancel also stops the messages that already wait in the lane', function (): void {
    $s = smsPipeScene();
    Queue::fake();
    $template = SmsTemplate::query()->where('event', 'service_announcement')->where('language', 'en')->firstOrFail();
    $broadcast = app(BroadcastWriter::class)->create('[FIXTURE] Cancel me', $template->identifier(), [], $s['user']);
    app(BroadcastWriter::class)->launch($broadcast, $s['user'], null);
    $id = (string) DB::transaction(fn () => app(EnqueueSms::class)->enqueue(new SendRequest(SendableEvent::ServiceAnnouncement, $s['ticket']->customer_id, broadcastId: $broadcast->identifier())))->smsMessageId;
    app(BroadcastWriter::class)->cancel($broadcast->refresh(), $s['user']);

    smsPipeRunJob($id, 'sms-broadcast');
    expect(DB::table('sms_messages')->where('id', $id)->first(['state', 'skip_reason', 'gateway_id']))->state->toBe('skipped')->skip_reason->toBe('broadcast_canceled')->gateway_id->toBeNull();
    expect(json_decode(smsPipeOutbox('sms.skipped')[0]->payload, true)['reason'] ?? null)->toBe('broadcast_canceled');
});

it('FR-11 / NFR-04: "error" inside a 200 is a refusal, never `sent`; the same answer without an error is taken', function (mixed $flag, string $state): void {
    $s = smsPipeScene();
    Queue::fake();
    Http::fake(['*' => Http::response(['error' => $flag, 'msg' => '[FIXTURE] answer', 'data' => ['api_log_id' => 77]])]);
    $row = sendPathEnqueue($s);
    smsPipeRunJob($row->identifier());

    expect($row->refresh()->state)->toBe($state)->and($row->fail_reason)->toBe($state === 'failed' ? 'refused_by_vendor' : null);
})->with(['true' => [true, 'failed'], 'a text' => ['insufficient balance', 'failed'], 'false' => [false, 'sent'], 'zero' => [0, 'sent'], 'an empty list' => [[], 'sent'], 'a list' => [['bad number'], 'failed']]);

it('FR-13 / EC-03: a report with an id finds the message that was taken without one, and never one that has another id', function (): void {
    $s = smsPipeScene();
    Queue::fake();
    Http::fake(['*' => Http::response(['error' => false])]); // §4: no answer to a send is documented, so there may be no id
    $row = sendPathEnqueue($s);
    smsPipeRunJob($row->identifier());
    expect($row->refresh()->state)->toBe('sent')->and($row->provider_id)->toBeNull();
    $gateway = SmsGateway::query()->findOrFail($row->gateway_id);
    $report = fn (int $id): array => ['message_status' => 'success', 'log' => 'async x', 'phone' => substr($row->phone, 1), 'message' => $row->rendered_body, 'api_log_id' => $id];

    expect(app(DlrApplier::class)->apply($gateway, $report(501)))->not->toBe('unknown_provider_id')
        ->and($row->refresh()->provider_id)->toBe('501')->and($row->raw_dlrs)->toHaveCount(1);
    expect(app(DlrApplier::class)->apply($gateway, $report(502)))->toBe('unknown_provider_id')
        ->and($row->refresh()->provider_id)->toBe('501')->and($row->raw_dlrs)->toHaveCount(1);
});

it('C-08: a customer whose language nobody knows gets the tenant\'s language, not English', function (): void {
    $s = smsPipeScene();
    Queue::fake();
    app(SettingsRepository::class)->set('tenant.default_language', 'am');
    DB::table('customers')->where('id', $s['ticket']->customer_id)->update(['language' => null]);

    expect(sendPathEnqueue($s)->language)->toBe('am');
});

it('FR-13: on the managed host the gateway is told the platform\'s own address for its reports', function (): void {
    $of = static function (array $env): string {
        $code = 'foreach ('.var_export($env, true).' as $k => $v) { putenv("$k=$v"); $_ENV[$k] = $_SERVER[$k] = $v; } require "vendor/autoload.php"; echo (require "config/sms.php")["dlr_callback_base"];';

        return trim((string) shell_exec('cd '.escapeshellarg(base_path()).' && php -r '.escapeshellarg($code)));
    };

    expect($of(['LARAVEL_CLOUD' => '1', 'APP_URL' => 'https://support.fixture.example']))->toBe('https://support.fixture.example')
        ->and($of(['LARAVEL_CLOUD' => '1', 'APP_URL' => 'https://support.fixture.example', 'SMS_DLR_CALLBACK_BASE' => 'https://other.fixture.example']))->toBe('https://other.fixture.example');
});
