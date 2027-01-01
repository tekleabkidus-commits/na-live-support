<?php

declare(strict_types=1);

use App\Domain\Ai\Providers\ProviderResponse;
use App\Domain\Ai\Supervisor\AnomalyScan;
use App\Domain\Ai\Supervisor\DailyDigest;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
| Doc 08 BR-03 and Doc 09 FR-17 — the sums of the Supervisor (daily digest, hourly scan, its bell) say
| nothing about responsible gaming to a person without customers.rg_flag.view.
*/

const SUMS_YESTERDAY = "date_trunc('day', clock_timestamp()) - interval '10 hours'";
const SUMS_LAST_HOUR = "date_trunc('hour', clock_timestamp()) - interval '30 minutes'";

/** @return array{with: User, without: User} two managers with scope All; one has the RG key */
function sumsReaders(): array
{
    $reader = static function (string $name, array $keys): User {
        $user = inboxScopedActor('All', $name);
        grantPermissions($user, ['tickets.view', 'reports.view', 'reports.supervisor.live', 'ai.decisions.view', ...$keys], $name.' Role');

        return $user;
    };

    return ['with' => $reader('Sums With', ['customers.rg_flag.view']), 'without' => $reader('Sums Without', [])];
}

/** @param array<string, mixed> $with */
function sumsRow(string $tenantId, string $conversation, string $when, array $with): void
{
    platformDecisionRow($tenantId, $with + ['id' => (string) Str::uuid7(), 'tenant_id' => $tenantId, 'surface' => 'chatbot', 'task' => 'chatbot_turn', 'provider' => 'fake', 'model' => 'm',
        'layer_hashes' => '{}', 'conversation_id' => $conversation], $when);
}

/** An override, and the hand-over of the same message. */
function sumsCase(string $tenantId, string $conversation, string $when): void
{
    $message = ['message_id' => (string) Str::uuid7()];
    sumsRow($tenantId, $conversation, $when, $message + ['task' => 'classify_message', 'action' => 'rg_override', 'intent' => 'rg_risk',
        'response_payload' => json_encode(['classification' => ['intent' => 'rg_risk', 'sentiment' => -2, 'urgency' => 1, 'spam' => 0.0, 'rg_risk' => 0.95, 'confidence' => 0.9]])]);
    sumsRow($tenantId, $conversation, $when, $message + ['action' => 'handoff', 'response_payload' => json_encode(['handoff_reason' => 'rg_risk'])]);
}

it('the daily digest: without the RG key neither the facts, nor what the model is asked, nor a line tells of responsible gaming; it still has six lines', function (string $locale): void {
    [, $tenantId, $conversation] = supervisorScene();
    try {
        $readers = sumsReaders();
        $chat = $conversation->identifier();
        sumsRow($tenantId, $chat, SUMS_YESTERDAY, ['action' => 'handoff', 'response_payload' => json_encode(['handoff_reason' => 'no_grounding'])]);
        classifyRow($tenantId, $chat, 'deposits', 0, SUMS_YESTERDAY);
        sumsCase($tenantId, $chat, SUMS_YESTERDAY);
        sumsCase($tenantId, $chat, SUMS_YESTERDAY);

        $facts = [];
        foreach ($readers as $who => $reader) {
            $reader->forceFill(['locale' => $locale])->save();
            $driver = copilotDriver(new ProviderResponse('- a', 1, 1), new ProviderResponse('- a', 1, 1)); // not six lines: the template
            $decision = app(DailyDigest::class)->forRecipient($reader)['decision_id'];
            $payload = json_decode((string) DB::table('ai_decisions')->where('id', $decision)->value('response_payload'), true);
            expect($payload['bullets'])->toHaveCount(6);
            $facts[$who] = $payload['facts'];
            $asked[$who] = json_encode($driver->seen, JSON_UNESCAPED_UNICODE);
            $lines[$who] = implode("\n", $payload['bullets']);
        }

        expect($facts['with'])->toMatchArray(['handoffs' => 3, 'rg_fires' => 2, 'handoffs_by_reason' => ['rg_risk' => 2, 'no_grounding' => 1], 'top_intents' => ['rg_risk' => 2, 'deposits' => 1]])
            ->and($facts['without'])->toMatchArray(['handoffs' => 1, 'handoffs_by_reason' => ['no_grounding' => 1], 'top_intents' => ['deposits' => 1]])
            ->and($facts['without'])->not->toHaveKey('rg_fires')
            ->and($asked['with'])->toContain('responsible-gaming')->toContain('rg_fires')
            ->and($asked['without'])->not->toContain('responsible-gaming')->not->toContain('rg_')
            ->and($lines['with'])->toContain(__('ai.supervisor.digest.rg', ['count' => 2], $locale))
            ->and($lines['without'])->not->toContain('rg_risk')->not->toContain(trim(str_replace(':count', '', trans('ai.supervisor.digest.rg', [], $locale))));
    } finally {
        cleanupTenants([$tenantId]);
    }
})->with(['en', 'am']);

it('the hourly scan keeps two lists, and an alert about responsible gaming, or one that only these rows make, is not in the second', function (): void {
    [, $tenantId, $conversation] = supervisorScene();
    try {
        $readers = sumsReaders();
        $chat = $conversation->identifier();
        foreach (range(1, 6) as $ignored) {
            classifyRow($tenantId, $chat, 'withdrawals', 0, SUMS_LAST_HOUR);
            sumsCase($tenantId, $chat, SUMS_LAST_HOUR);
        }
        // One row a day ago makes a baseline, so the volume can rise too: 12 with these rows, 6 without.
        foreach (range(1, 7) as $day) {
            foreach (range(1, 3) as $ignored) {
                classifyRow($tenantId, $chat, 'deposits', 0, "date_trunc('hour', clock_timestamp()) - interval '30 minutes' - interval '{$day} days'");
            }
        }

        $scan = app(AnomalyScan::class)->run();
        $payload = json_decode((string) DB::table('ai_decisions')->where('id', $scan['decision_id'])->value('response_payload'), true);
        $names = static fn (array $alerts): array => array_map(static fn (array $a): string => $a['kind'].':'.($a['intent'] ?? 'all'), $alerts);
        expect($names($payload['alerts']))->toEqualCanonicalizing(['intent:rg_risk', 'intent:withdrawals', 'volume:all', 'sentiment:all'])
            ->and($names($payload[AnomalyScan::WITHOUT_RG]))->toBe(['intent:withdrawals']);

        // The bell: each reader hears of exactly the alerts of the own list.
        $events = DB::table('outbox')->where('name', 'ai.anomaly.detected')->get();
        $readersOf = [];
        foreach ($events as $event) {
            $told = json_decode((string) $event->payload, true);
            $readersOf[$told['kind'].':'.$told['intent']] = $told['readers'];
            DB::table('events')->insertOrIgnore(['id' => $event->event_id, 'tenant_id' => $event->tenant_id, 'name' => $event->name, 'schema_version' => $event->schema_version, 'payload' => $event->payload]);
            runListProjector($event->event_id);
        }
        expect($readersOf)->toEqualCanonicalizing(['intent:rg_risk' => 'with_rg_key', 'intent:withdrawals' => 'all', 'volume:all' => 'with_rg_key', 'sentiment:all' => 'with_rg_key']);
        $heard = static fn (User $user): array => DB::table('inbox_notifications')->where('category', 'notify.ai.anomaly')->where('user_id', $user->identifier())->pluck('payload')
            ->map(static fn (string $p): string => json_decode($p, true)['kind'].':'.json_decode($p, true)['intent'])->all();
        expect($heard($readers['with']))->toEqualCanonicalizing(['intent:rg_risk', 'intent:withdrawals', 'volume:all', 'sentiment:all'])
            ->and($heard($readers['without']))->toBe(['intent:withdrawals']);
        // The rows only this reader got say so, for the day the key is taken away.
        $marks = DB::table('inbox_notifications')->where('category', 'notify.ai.anomaly')->pluck('payload')->map(static fn (string $p): array => json_decode($p, true))
            ->mapWithKeys(static fn (array $p): array => [$p['kind'].':'.$p['intent'] => $p['readers'] ?? null])->all();
        expect($marks)->toEqualCanonicalizing(['intent:rg_risk' => 'with_rg_key', 'intent:withdrawals' => null, 'volume:all' => 'with_rg_key', 'sentiment:all' => 'with_rg_key']);
    } finally {
        cleanupTenants([$tenantId]);
    }
});

it('an alert that only a reader without the RG key has goes to that reader only', function (string $readers, array $expected): void {
    [, $tenantId] = supervisorScene();
    try {
        $people = sumsReaders();
        $event = (string) Str::uuid7();
        DB::table('events')->insert(['id' => $event, 'tenant_id' => $tenantId, 'name' => 'ai.anomaly.detected', 'payload' => json_encode([
            'tenant_id' => $tenantId, 'decision_id' => (string) Str::uuid7(), 'kind' => 'intent', 'intent' => str_starts_with($readers, 'old:') ? substr($readers, 4) : 'deposits',
        ] + (str_starts_with($readers, 'old:') ? [] : ['readers' => $readers]))]);
        runListProjector($event);

        $told = DB::table('inbox_notifications')->where('category', 'notify.ai.anomaly')->pluck('user_id')->all();
        expect($told)->toEqualCanonicalizing(array_map(static fn (string $who): string => $people[$who]->identifier(), $expected));
    } finally {
        cleanupTenants([$tenantId]);
    }
})->with([
    'all' => ['all', ['with', 'without']],
    'with the key' => ['with_rg_key', ['with']],
    'without the key' => ['without_rg_key', ['without']],
    'an event from before this field, any topic' => ['old:deposits', ['with', 'without']],
    'an event from before this field, this topic' => ['old:rg_risk', ['with']],
]);

it('the bell is asked again when it is read: a row about it is neither shown nor counted after the key was taken away', function (): void {
    [, $tenantId] = supervisorScene();
    try {
        $people = sumsReaders();
        $row = static function (User $to, array $payload) use ($tenantId): void {
            DB::table('inbox_notifications')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $tenantId, 'user_id' => $to->identifier(), 'category' => 'notify.ai.anomaly',
                'payload' => json_encode(['event_id' => (string) Str::uuid7(), 'decision_id' => (string) Str::uuid7()] + $payload)]);
        };
        foreach ($people as $person) {
            $row($person, ['kind' => 'intent', 'intent' => 'rg_risk']); // from before the change
            $row($person, ['kind' => 'volume', 'intent' => 'all', 'readers' => 'with_rg_key']);
            $row($person, ['kind' => 'intent', 'intent' => 'deposits']);
        }

        foreach (['with' => 3, 'without' => 1] as $who => $count) {
            $bell = $this->actingAs($people[$who])->getJson('/inbox/notifications')->assertOk()->json();
            expect($bell['notifications'])->toHaveCount($count)->and($bell['unread'])->toBe($count);
            $page = $this->actingAs($people[$who])->get('/inbox')->assertOk()->viewData('page');
            expect($page['props']['bellUnread'])->toBe($count);
        }
        expect(json_encode($bell['notifications']))->toContain('deposits')->not->toContain('rg_');
    } finally {
        cleanupTenants([$tenantId]);
    }
});

it('the digest of a person without the key counts the scans from before the second list by their ordinary alerts', function (): void {
    [, $tenantId] = supervisorScene();
    try {
        $people = sumsReaders();
        foreach ([[['kind' => 'intent', 'intent' => 'rg_risk']], [['kind' => 'intent', 'intent' => 'deposits']], [['kind' => 'volume', 'intent' => null]], []] as $alerts) {
            platformDecisionRow($tenantId, ['id' => (string) Str::uuid7(), 'tenant_id' => $tenantId, 'surface' => 'supervisor', 'task' => 'anomaly_scan', 'provider' => 'none', 'model' => 'none',
                'layer_hashes' => '{}', 'action' => 'anomaly_scan', 'response_payload' => json_encode(['alerts' => $alerts])], SUMS_YESTERDAY);
        }
        foreach (['with' => 3, 'without' => 1] as $who => $count) {
            copilotDriver(new ProviderResponse('- a', 1, 1), new ProviderResponse('- a', 1, 1));
            $decision = app(DailyDigest::class)->forRecipient($people[$who])['decision_id'];
            expect(json_decode((string) DB::table('ai_decisions')->where('id', $decision)->value('response_payload'), true)['facts']['anomalies'])->toBe($count, $who);
        }
    } finally {
        cleanupTenants([$tenantId]);
    }
});
