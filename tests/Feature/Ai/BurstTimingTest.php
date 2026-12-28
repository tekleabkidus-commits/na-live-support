<?php

declare(strict_types=1);

use App\Domain\Ai\Pipeline\InboundClassification;
use App\Domain\Ai\Pipeline\RouteExecutor;
use App\Domain\Ai\Providers\ProviderDriver;
use App\Domain\Ai\Providers\ProviderRegistry;
use App\Domain\Ai\Providers\ProviderResponse;
use App\Domain\Conversations\Inbound\BatchTailHint;
use App\Jobs\Ai\ClassifyInboundMessage;
use App\Jobs\Conversations\ConfirmBatchTail;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| Doc 04 EC-01 + Doc 09 FR-06/EC-01 — one answer per burst, no message lost
|--------------------------------------------------------------------------
|
| "Same-second burst from one customer → single AI turn decision on the batch
| tail (Doc 09 consumes batch_tail=true hint set by a 2 s debounce)."
|
| The older tests confirmed the tail BY HAND and only then classified. In the
| running system the classification job is on the queue long before the 2 s are
| over, and a tail confirmed for an earlier message is still remembered when the
| next one arrives. So these tests keep the real order of things: the real jobs,
| a real queue worker, and real seconds (created_at is the database's own clock;
| the app role cannot write it, so no test can fake it either).
|
| The three promises, each read back from the decision log:
|   1. a message is dropped only when a NEWER customer message takes the burst;
|   2. every customer message is in exactly one classification;
|   3. a burst gets one answer.
*/

/** A model that reads the text: harm words score high, everything else is a normal question. */
final class ReadingDriver implements ProviderDriver
{
    public function complete(array $payload): ProviderResponse
    {
        $harm = str_contains((string) json_encode($payload), 'cannot stop betting');

        return new ProviderResponse((string) json_encode(['intent' => $harm ? 'rg_risk' : 'deposits', 'sentiment' => 0, 'urgency' => 1, 'spam' => 0.0, 'rg_risk' => $harm ? 0.95 : 0.05, 'confidence' => 0.8]), 10, 10);
    }

    public function embeddings(array $payload): ProviderResponse
    {
        return new ProviderResponse('', 0, 0, [], [array_fill(0, 1024, 0.5)]);
    }

    public function stream(array $payload, callable $onDelta): ProviderResponse
    {
        return $this->complete($payload);
    }
}

/** Counts the answers: every executed route is one act towards the customer. */
final class CountingExecutor implements RouteExecutor
{
    /** @var list<string> */
    public array $routes = [];

    public function execute(string $route, string $decisionId, string $conversationId, string $messageId, string $language, array $classification): void
    {
        $this->routes[] = $route;
    }
}

/** @return object{tenant: string, conversation: string, customer: string, executor: CountingExecutor} */
function burstScene(): object
{
    $tenant = activateTenant(createTenant());
    bindTenant($tenant);
    Cache::flush();
    registerFakeChannel();
    $customer = (string) Str::uuid7();
    DB::table('customers')->insert(['id' => $customer, 'tenant_id' => $tenant->identifier(), 'created_source' => 'telegram', 'language' => 'en']);
    $conversation = anotherConversation($tenant->identifier(), 'burst', $customer)->identifier();

    app(ProviderRegistry::class)->swap('fake-burst', new ReadingDriver);
    $executor = new CountingExecutor;
    app()->instance(RouteExecutor::class, $executor);
    config([
        'ai.default_routing.fast' => [['provider' => 'fake-burst', 'model' => 'm']],
        'ai.default_routing.strong' => [['provider' => 'fake-burst', 'model' => 'm']],
        'queue.default' => 'database',
    ]);

    return (object) ['tenant' => $tenant->identifier(), 'conversation' => $conversation, 'customer' => $customer, 'executor' => $executor];
}

/** The stored row and its place in the last-message race — what NormalizeInbound leaves behind. */
function burstMessage(object $scene, string $text, string $author = 'customer'): string
{
    $id = (string) Str::uuid7();
    DB::table('messages')->insert([
        'id' => $id, 'tenant_id' => $scene->tenant, 'conversation_id' => $scene->conversation, 'direction' => 'in',
        'author_type' => $author, 'author_id' => $author === 'customer' ? $scene->customer : (string) Str::uuid7(),
        'kind' => 'text', 'body' => '[FIXTURE] '.$text, 'language' => 'en',
    ]);
    // The guard in NormalizeInbound (Doc 05 FR-11): the owner's phone never takes part.
    if ($author === 'customer') {
        app(BatchTailHint::class)->recordArrival($scene->conversation, $id);
        ConfirmBatchTail::dispatch($scene->conversation, $id)->onQueue('webchat-in')->delay(2);
    }

    return $id;
}

/** The outbox relay's half: the event is durable, its consumer is on the queue. */
function relayBurstMessage(object $scene, string $messageId): ClassifyInboundMessage
{
    return new ClassifyInboundMessage(inboxSeedEvent('message.received', [
        'tenant_id' => $scene->tenant, 'message_id' => $messageId, 'conversation_id' => $scene->conversation,
        'customer_id' => $scene->customer, 'kind' => 'text',
    ]));
}

/** A message as it really happens: stored, relayed at once, and a free worker looks at the queue. */
function arrives(object $scene, string $text, string $author = 'customer', bool $workerIsFree = true): string
{
    $id = burstMessage($scene, $text, $author);
    dispatch(relayBurstMessage($scene, $id));
    if ($workerIsFree) {
        workerPass();
    }

    return $id;
}

/** One look at the queue: every job that is due runs, a delayed one stays. */
function workerPass(string $queues = 'webchat-in,ai,ai-background'): void
{
    $tenantId = app(TenantContext::class)->tenantId();
    Artisan::call('queue:work', ['connection' => 'database', '--queue' => $queues, '--stop-when-empty' => true, '--sleep' => 0]);
    bindTenant($tenantId);
}

/** The workers keep looking until nothing is left, however long a job asked to wait. */
function workUntilQuiet(): void
{
    $deadline = microtime(true) + 15;
    do {
        workerPass();
        if (DB::table('jobs')->count() === 0) {
            expect(DB::table('failed_jobs')->count())->toBe(0);

            return;
        }
        usleep(100_000);
    } while (microtime(true) < $deadline);
    test()->fail('the queue never became empty: '.DB::table('jobs')->pluck('payload')->implode("\n"));
}

function pause(float $seconds): void
{
    usleep((int) ($seconds * 1_000_000));
}

/** Which texts each classification read, oldest classification first. @return list<string> */
function classifiedTexts(object $scene): array
{
    return DB::table('ai_decisions')->where('conversation_id', $scene->conversation)->where('task', 'classify_message')->orderBy('created_at')->orderBy('id')->pluck('request_payload')
        ->map(fn (string $payload): string => str_replace(['[FIXTURE] ', "\n"], ['', ' + '], json_decode($payload, true)['burst']))->all();
}

it('the reported bug, as reported: A is the confirmed tail, B is newer and not confirmed yet — B is classified', function (): void {
    $scene = burstScene();
    $a = burstMessage($scene, 'A');
    expect(app(BatchTailHint::class)->confirm($scene->conversation, $a))->toBeTrue();
    pause(2.1);
    $b = burstMessage($scene, 'B');

    expect(app(InboundClassification::class)->classify($b))->not->toBeNull('a newer message was dropped for an older one');
});

it('classification BEFORE the confirm: a second message, while the first one is still remembered as the tail, is classified — and its gambling-harm check runs', function (): void {
    $scene = burstScene();
    arrives($scene, 'where is my deposit');
    workUntilQuiet();
    expect(app(BatchTailHint::class)->tailFor($scene->conversation))->not->toBeNull('the first tail is gone — this test would prove nothing');

    arrives($scene, 'I cannot stop betting');
    workUntilQuiet();

    expect(classifiedTexts($scene))->toBe(['where is my deposit', 'I cannot stop betting'])
        ->and($scene->executor->routes)->toBe(['handoff_path', 'rg_override']);
});

it('classification BEFORE the confirm, inside a burst: free workers do not answer the first half — one classification, one answer', function (): void {
    $scene = burstScene();
    arrives($scene, 'hello');
    pause(0.7);
    arrives($scene, 'my deposit');
    pause(0.7);
    $last = arrives($scene, 'is missing');
    workUntilQuiet();

    expect(classifiedTexts($scene))->toBe(['hello + my deposit + is missing'])
        ->and(DB::table('ai_decisions')->where('conversation_id', $scene->conversation)->value('message_id'))->toBe($last)
        ->and($scene->executor->routes)->toHaveCount(1);
});

it('classification AFTER the confirm: busy workers reach three messages late — the two bursts keep one classification each, and no text is read twice', function (): void {
    $scene = burstScene();
    arrives($scene, 'A', workerIsFree: false);
    pause(2.2);
    arrives($scene, 'B1', workerIsFree: false);
    pause(0.3);
    arrives($scene, 'B2', workerIsFree: false);
    pause(3.1);
    workerPass('webchat-in'); // every confirm first …
    workUntilQuiet();         // … then the classifications

    expect(classifiedTexts($scene))->toBe(['A', 'B1 + B2'])
        ->and($scene->executor->routes)->toHaveCount(2);
});

it('a burst of twelve: one answer, and the model reads all twelve — the newest ones are not cut off', function (): void {
    $scene = burstScene();
    $texts = array_map(fn (int $n): string => 'part '.$n, range(1, 12));
    foreach ($texts as $text) {
        arrives($scene, $text);
    }
    workUntilQuiet();

    expect(classifiedTexts($scene))->toBe([implode(' + ', $texts)])
        ->and($scene->executor->routes)->toHaveCount(1);
});

it('the owner\'s phone takes no part (Doc 05 FR-11): it drops no customer message, joins no burst, and does not tie two bursts together', function (): void {
    $scene = burstScene();
    arrives($scene, 'A');
    pause(1.3);
    arrives($scene, 'the owner writes', 'agent');
    pause(1.3);
    arrives($scene, 'B');
    pause(0.3);
    arrives($scene, 'the owner writes again', 'agent');
    workUntilQuiet();

    expect(classifiedTexts($scene))->toBe(['A', 'B'])
        ->and($scene->executor->routes)->toHaveCount(2);
});

it('a worker whose clock runs ahead takes the job too early: it is put back, nothing is lost and nothing is answered twice (C-11)', function (): void {
    $scene = burstScene();
    foreach (['A', 'B'] as $text) {
        $job = relayBurstMessage($scene, burstMessage($scene, $text));
        expect($job->delay)->toBe(3, 'the queue no longer waits: every message would use up one of its three attempts');
        $job->delay = null; // due at once
        dispatch($job);
    }
    workerPass();
    expect(classifiedTexts($scene))->toBe([], 'answered before the two seconds were over');
    workUntilQuiet();

    expect(classifiedTexts($scene))->toBe(['A + B'])
        ->and($scene->executor->routes)->toHaveCount(1);
});

it('a rule that refreshes the classification during the wait (Doc 12 classify_refresh) does not take the customer\'s answer away', function (): void {
    $scene = burstScene();
    $id = arrives($scene, 'I cannot stop betting', workerIsFree: false);
    expect(app(InboundClassification::class)->classifyOnly($id))->not->toBeNull();
    workerPass('ai-background');
    workUntilQuiet();

    expect($scene->executor->routes)->toBe(['rg_override']);
});

it('a refresh is never refused because the customer wrote more: it was asked for this message', function (): void {
    $scene = burstScene();
    $a = burstMessage($scene, 'A');
    burstMessage($scene, 'B');

    expect(app(InboundClassification::class)->classifyOnly($a))->not->toBeNull()
        ->and($scene->executor->routes)->toBe([]);
});
