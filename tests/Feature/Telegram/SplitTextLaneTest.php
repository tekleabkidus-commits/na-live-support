<?php

declare(strict_types=1);

use App\Domain\Conversations\Adapters\AdapterRegistry;
use App\Domain\Conversations\Inbound\InboundAuthorResolvers;
use App\Domain\Conversations\Media\SourceUrlResolvers;
use App\Domain\Conversations\Outbound\ComposeOutbound;
use App\Domain\Conversations\Outbound\LaneWorker;
use App\Domain\Telegram\Api\TelegramApi;
use App\Domain\Telegram\Api\TelegramApiError;
use App\Domain\Telegram\Outbound\MessageSplitter;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\TelegramBot;
use App\Models\User;
use App\Providers\TelegramServiceProvider;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Tests\Support\Adapters\ScriptedTelegramApi;

/*
|--------------------------------------------------------------------------
| Doc 05 FR-16 / EC-09 — a long text leaves as ordered lane messages
|--------------------------------------------------------------------------
|
| The real compose door, the real lane and the provider's own Telegram adapter; only the
| Bot API answers from a script, because a part has to FAIL here on demand. (The same
| journey over HTTP, both modes: LaneRoundtripTest.)
*/

/** @return array{api: ScriptedTelegramApi, conversation: Conversation, agent: User, tenant: string} */
function splitScene(): array
{
    [$tenant, $conversation, $ticket] = ticketFixture('open');
    activateTenant($tenant);
    bindTenant($tenant);

    $api = new ScriptedTelegramApi;
    app()->instance(TelegramApi::class, $api);
    foreach ([AdapterRegistry::class, InboundAuthorResolvers::class, SourceUrlResolvers::class] as $singleton) {
        app()->forgetInstance($singleton);
    }
    (new TelegramServiceProvider(app()))->boot();

    $bot = TelegramBot::query()->create([
        'telegram_bot_id' => 8144038610, 'username' => 'fixture_split_bot', 'display_name' => 'Fixture Split Bot',
        'bot_token' => '8144038610:FAKECREDpppppppppppppppppppppppppppp', 'mode' => 'direct',
    ]);
    $conversation->forceFill(['channel' => 'telegram', 'channel_ref_id' => $bot->id, 'external_chat_id' => '900000778'])->save();

    runListProjector(inboxSeedEvent('ticket.created', [
        'tenant_id' => $tenant->identifier(), 'ticket_id' => $ticket->identifier(),
        'conversation_id' => $conversation->identifier(), 'customer_id' => $ticket->customer_id,
        'source' => 'agent', 'actor_type' => 'agent', 'actor_id' => null,
    ]));
    bindTenant($tenant);
    $agent = grantPermissions(inboxScopedActor('All', 'Fixture Split Agent'), ['tickets.view', 'conversations.view', 'tickets.reply'], 'Fixture Split Role');

    return ['api' => $api, 'conversation' => $conversation, 'agent' => $agent, 'tenant' => $tenant->identifier()];
}

/** About 9,000 numbered words: three parts, and any lost or repeated word shows. */
function longText(): string
{
    return implode(' ', array_map(static fn (int $n): string => sprintf('word%04d', $n), range(1, 1100)));
}

function splitCompose(array $scene, string $body, ?string $key = null): Message
{
    $message = app(ComposeOutbound::class)->compose($scene['conversation'], 'agent', null, 'text', $body, $key);
    bindTenant($scene['tenant']);

    return $message;
}

/** Cycles of the lane at one instant. Telegram's own per-chat pacing is not under test: its bucket is emptied. */
function splitCycles(int $cycles, ?CarbonImmutable $now = null): void
{
    for ($i = 0; $i < $cycles; $i++) {
        Redis::connection('volatile')->command('flushdb');
        app(LaneWorker::class)->processOnce($now ?? CarbonImmutable::now('UTC'));
    }
}

/** @return list<string> what Telegram was asked to send, shortened to the annotation (or the whole short text) */
function splitSent(ScriptedTelegramApi $api): array
{
    return array_map(static function (array $call): string {
        $text = $call['params']['text'];

        return preg_match('/\((?:part|ክፍል) \d+\/\d+\)$/u', $text, $m) === 1 ? $m[0] : $text;
    }, $api->calls);
}

/** @return list<string> */
function splitStates(array $scene): array
{
    return Message::query()->where('conversation_id', $scene['conversation']->identifier())->where('direction', 'out')
        ->orderBy('created_at')->orderBy('id')->pluck('delivery_state')->all();
}

function splitRetry(array $scene, Message $message, ?User $as = null): Illuminate\Testing\TestResponse
{
    $response = test()->actingAs($as ?? $scene['agent'], 'staff')
        ->postJson('https://localhost/inbox/thread/'.$message->conversation_id.'/messages/'.$message->identifier().'/retry');
    bindTenant($scene['tenant']);

    return $response;
}

function contentRefused(): TelegramApiError
{
    return TelegramApiError::fromResponse('sendMessage', 400, ['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: fixture refusal']);
}

it('FR-16: a long reply leaves as parts 1, 2, 3 — every word once, in order, before the next reply', function (): void {
    $scene = splitScene();
    $first = splitCompose($scene, longText());
    splitCompose($scene, 'the next reply');

    splitCycles(6);

    expect(splitSent($scene['api']))->toBe(['(part 1/3)', '(part 2/3)', '(part 3/3)', 'the next reply'])
        ->and(splitStates($scene))->toBe(['sent', 'sent', 'sent', 'sent'])
        ->and($first->splitPosition()['index'])->toBe(1);

    $words = implode(' ', array_map(static fn (array $call): string => (string) preg_replace('/\s+\(part .*$/', '', $call['params']['text']), array_slice($scene['api']->calls, 0, 3)));
    expect($words)->toBe(longText(), 'a word was lost, repeated or moved');
});

it('a text that fits is untouched: one message, no annotation, no split metadata', function (): void {
    $scene = splitScene();
    $body = str_repeat('a', 4096);

    $message = splitCompose($scene, $body);
    splitCycles(2);

    expect($scene['api']->calls)->toHaveCount(1)
        ->and($scene['api']->calls[0]['params']['text'])->toBe($body)
        ->and($message->refresh()->channel_meta)->toBe([]);
});

it('T-03: the same send repeated under its key writes no second set of parts', function (): void {
    $scene = splitScene();

    $first = splitCompose($scene, longText(), 'fixture-key-1');
    $again = splitCompose($scene, longText(), 'fixture-key-1');
    splitCycles(6);

    expect($again->identifier())->toBe($first->identifier())
        ->and(splitSent($scene['api']))->toBe(['(part 1/3)', '(part 2/3)', '(part 3/3)']);

    $keys = Message::query()->where('conversation_id', $scene['conversation']->identifier())->where('direction', 'out')->pluck('client_idempotency_key')->all();
    expect(count(array_unique($keys)))->toBe(3, 'each part is its own send and needs its own key');
});

it('T-03: a split send knows its own text again — carriesText is true for the same long text and false for a changed one', function (): void {
    $scene = splitScene();
    $compose = app(ComposeOutbound::class);

    $long = splitCompose($scene, longText(), 'fixture-key-p5');
    $short = splitCompose($scene, 'a short text', 'fixture-key-p5b');

    expect($compose->carriesText($scene['conversation'], $long, longText()))->toBeTrue()
        ->and($compose->carriesText($scene['conversation'], $long, longText().' changed'))->toBeFalse()
        ->and($compose->carriesText($scene['conversation'], $short, 'a short text'))->toBeTrue()
        ->and($compose->carriesText($scene['conversation'], $short, 'another short text'))->toBeFalse();
});

it('a temporary failure of part 2 holds part 3 back, then order continues', function (): void {
    $scene = splitScene();
    splitCompose($scene, longText());
    $now = CarbonImmutable::now('UTC');
    $scene['api']->script(['message_id' => 1]);
    $scene['api']->script(TelegramApiError::fromResponse('sendMessage', 502, ['ok' => false, 'error_code' => 502, 'description' => 'Bad Gateway']));

    splitCycles(4, $now);
    expect(splitStates($scene))->toBe(['sent', 'failed_retryable', 'queued']);

    splitCycles(4, $now->addSeconds(2));
    expect(splitSent($scene['api']))->toBe(['(part 1/3)', '(part 2/3)', '(part 2/3)', '(part 3/3)'])
        ->and(splitStates($scene))->toBe(['sent', 'sent', 'sent']);
});

it('EC-09: part 2 fails for good — the lane holds, and retry RESUMES at part 2, never at part 1', function (): void {
    $scene = splitScene();
    splitCompose($scene, longText());
    splitCompose($scene, 'the next reply');
    $scene['api']->script(['message_id' => 1]);
    $scene['api']->script(contentRefused());
    $now = CarbonImmutable::now('UTC');

    splitCycles(8, $now);
    splitCycles(2, $now->addMinutes(9));
    expect(splitSent($scene['api']))->toBe(['(part 1/3)', '(part 2/3)'], 'something overtook the failed part')
        ->and(splitStates($scene))->toBe(['sent', 'failed_final', 'queued', 'queued']);

    $failed = Message::query()->where('delivery_state', 'failed_final')->sole();
    splitRetry($scene, $failed)->assertStatus(202)->assertJson(['message_id' => $failed->identifier(), 'delivery_state' => 'queued']);
    splitCycles(8, $now->addMinutes(9));

    expect(splitSent($scene['api']))->toBe(['(part 1/3)', '(part 2/3)', '(part 2/3)', '(part 3/3)', 'the next reply'])
        ->and(splitStates($scene))->toBe(['sent', 'sent', 'sent', 'sent'])
        ->and(DB::table('audit_log')->where('action_key', 'conversation.message_retried')->where('entity_id', $failed->identifier())->where('actor_id', $scene['agent']->identifier())->count())->toBe(1);
});

it('EC-09 + FR-15: after 10 minutes the lane goes on WITHOUT the later parts — once warned — and a late retry still sends 2 then 3', function (): void {
    $scene = splitScene();
    splitCompose($scene, longText());
    splitCompose($scene, 'the next reply');
    $scene['api']->script(['message_id' => 1]);
    $scene['api']->script(contentRefused());
    $now = CarbonImmutable::now('UTC');
    splitCycles(4, $now);

    splitCycles(5, $now->addMinutes(11));
    expect(splitSent($scene['api']))->toBe(['(part 1/3)', '(part 2/3)', 'the next reply'], 'part 3 must never be sent with a hole before it')
        ->and(splitStates($scene))->toBe(['sent', 'failed_final', 'queued', 'sent'])
        ->and(DB::table('outbox')->where('name', 'conversation.lane_skipped')->count())->toBe(1);

    splitRetry($scene, Message::query()->where('delivery_state', 'failed_final')->sole())->assertStatus(202);
    splitCycles(5, $now->addMinutes(12));
    expect(array_slice(splitSent($scene['api']), 3))->toBe(['(part 2/3)', '(part 3/3)'])
        ->and(splitStates($scene))->toBe(['sent', 'sent', 'sent', 'sent']);
});

it('EC-04: a conversation blocked between two parts sends nothing more', function (): void {
    $scene = splitScene();
    splitCompose($scene, longText());
    splitCycles(1);
    DB::table('conversations')->where('id', $scene['conversation']->identifier())->update(['state' => 'blocked']);

    splitCycles(4);

    expect($scene['api']->calls)->toHaveCount(1)
        ->and(splitStates($scene))->toBe(['sent', 'canceled', 'canceled']);
});

it('Telegram counts an emoji as two: no part is over 4,096 in ITS units, and Amharic text gets an Amharic annotation', function (): void {
    $units = static fn (string $text): int => intdiv(strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);

    // 3,000 characters — under the limit by characters, 6,000 by Telegram's count.
    $emoji = MessageSplitter::split(str_repeat('😀', 3000), 4096);
    expect($emoji)->toHaveCount(2);

    $amharic = MessageSplitter::split(trim(str_repeat('ሰላም ገንዘቤ አልገባም። ', 400)), 4096, 'am');
    expect($amharic[0]['text'])->toEndWith('(ክፍል 1/'.count($amharic).')');

    foreach ([...$emoji, ...$amharic] as $part) {
        expect($units($part['text']))->toBeLessThanOrEqual(4096)
            ->and(mb_check_encoding($part['text'], 'UTF-8'))->toBeTrue();
    }

    $scene = splitScene();
    splitCompose($scene, trim(str_repeat('ሰላም ገንዘቤ አልገባም። ', 400)));
    splitCycles(3);
    expect(splitSent($scene['api']))->toBe(['(ክፍል 1/2)', '(ክፍል 2/2)']);
});

it('FR-13: only a failed reply can be retried, only by someone who may reply, only in its own conversation', function (): void {
    $scene = splitScene();
    $message = splitCompose($scene, 'short');
    splitRetry($scene, $message)->assertStatus(409)->assertJson(['code' => 'message_not_failed']);

    $scene['api']->script(contentRefused());
    splitCycles(1);
    expect($message->refresh()->delivery_state)->toBe('failed_final');

    $viewer = grantPermissions(inboxScopedActor('All', 'Fixture Viewer'), ['tickets.view', 'conversations.view'], 'Fixture Viewer Role');
    splitRetry($scene, $message, $viewer)->assertForbidden();

    test()->actingAs($scene['agent'], 'staff')
        ->postJson('https://localhost/inbox/thread/'.$scene['conversation']->identifier().'/messages/'.Illuminate\Support\Str::uuid7().'/retry')
        ->assertNotFound();
    bindTenant($scene['tenant']);

    splitRetry($scene, $message)->assertStatus(202);
    splitRetry($scene, $message)->assertStatus(409); // pressed twice: queued once
    splitCycles(3);
    expect($message->refresh()->delivery_state)->toBe('sent')->and($scene['api']->calls)->toHaveCount(2);
});

it('T-03: Send again puts back the later parts that are in no lane, also when part 1 still waits in its lane', function (): void {
    $scene = splitScene();
    $first = splitCompose($scene, longText(), 'fixture-key-parts');
    $ids = Message::query()->where('conversation_id', $scene['conversation']->identifier())->where('direction', 'out')->orderBy('id')->pluck('id')->all();
    $lane = sprintf('t:%s:lane:%s', $scene['tenant'], $scene['conversation']->identifier());
    $redis = Redis::connection('durable');

    // Parts 2 and 3 are gone from the lane; part 1 is still there.
    $redis->lrem($lane, 0, $ids[1]);
    $redis->lrem($lane, 0, $ids[2]);
    expect($redis->command('lrange', [$lane, 0, -1]))->toBe([$first->identifier()]);

    splitCompose($scene, longText(), 'fixture-key-parts');

    expect($redis->command('lrange', [$lane, 0, -1]))->toBe($ids, 'the later parts were not put back behind part 1');

    splitCycles(6);
    expect(splitSent($scene['api']))->toBe(['(part 1/3)', '(part 2/3)', '(part 3/3)']);
});
