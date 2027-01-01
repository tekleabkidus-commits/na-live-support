<?php

declare(strict_types=1);

use App\Domain\Reports\Live\LiveNumbers;
use App\Domain\Reports\Query\ReportViewer;
use App\Jobs\Realtime\CloseLiveConnections;
use App\Support\Settings\SettingsRepository;
use Database\Seeders\Support\LiveScene;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

/*
|--------------------------------------------------------------------------
| Doc 15 FR-10 — the alert feed of the live floor (B5-B08 … B10, B5-C12, B5-C13)
|--------------------------------------------------------------------------
|
| The scene has three alerts of its own: E is close to its first reply target (2 min ago), F missed it (4 min ago), and A
| has waited past the cap of 30 minutes (since 10 min). Everything else is written by the test that needs it.
|
*/

require_once __DIR__.'/../../Support/live-floor.php';

beforeEach(fn () => Bus::fake([CloseLiveConnections::class]));
afterEach(function (): void {
    cleanupTenants($GLOBALS['live_tenants'] ?? []);
    $GLOBALS['live_tenants'] = [];
});

/**
 * @param  array<string, mixed>  $floor
 * @return array<string, mixed>|null
 */
function alertOf(array $floor, string $kind): ?array
{
    return collect($floor['alerts'])->firstWhere('kind', $kind);
}

/** @param list<string> $names */
function flagged(LiveScene $s, array $names, string $reason, bool $returned = false): void
{
    foreach ($names as $name) {
        $s->world->insert('rescue_flags', ['ticket_id' => $s->tickets[$name]->id, 'reason' => $reason, 'flagged_at' => $s->world->at($s->ago(3)), 'auto_returned' => $returned, 'cleared_at' => $returned ? $s->world->at($s->ago(2)) : null]);
    }
}

it('FR-10: newest first, each with its own words, its time and the one place to go to', function () {
    ['scene' => $s, 'boss' => $boss] = liveScene();
    $alerts = floorSeenBy($boss)['alerts'];

    expect(array_column($alerts, 'kind'))->toBe(['sla_warned', 'sla_breached', 'starved'])
        ->and(array_column($alerts, 'hidden'))->toBe([false, false, false])
        ->and(array_column($alerts, 'over'))->toBe([false, false, false]);
    [$close, $missed, $starved] = $alerts;
    $f = $s->tickets['F'];
    $number = DB::table('tickets')->where('id', $f->id)->value('number');
    expect($missed['title'])->toBe('SLA breached')
        ->and($missed['text'])->toBe("#{$number} · Fixture F · Deposits — the first reply target was missed")
        ->and($missed['link'])->toBe(['href' => '/inbox/t/'.$f->id, 'label' => 'Open ticket'])
        ->and(strtotime($missed['at']))->toBeBetween(time() - 250, time() - 238)
        ->and($starved['text'])->toBe('A ticket in Deposits waited longer than 30 min and stands at the head of the queue. This rule is always on.')
        ->and($starved['link'])->toBe(['queue' => $s->deposits, 'label' => 'Open queue'])
        // a missed target is more urgent than one that is close, and both than a rule that already helps
        ->and($missed['urgency'])->toBeLessThan($close['urgency'])->and($close['urgency'])->toBeLessThan($starved['urgency']);
});

it('a target that was answered in the end is said to be over, and does not count as an alert any more', function () {
    ['scene' => $s, 'boss' => $boss] = liveScene();
    DB::connection('pgsql_platform')->table('sla_instance_stages')->whereIn('instance_id', DB::connection('pgsql_platform')->table('sla_instances')->where('ticket_id', $s->tickets['F']->id)->pluck('id'))
        ->update(['cleared_at' => DB::raw('clock_timestamp()')]);
    $floor = floorSeenBy($boss);

    expect(alertOf($floor, 'sla_breached')['over'])->toBeTrue()
        ->and(alertOf($floor, 'sla_breached')['text'])->toContain('it is answered now')
        ->and(app(LiveNumbers::class)->value('live.alerts', ReportViewer::of($boss))['value'])->toBe(2);
});

it('B5-B10, SEC-05: outside the scope an alert says that something happened and where, never which ticket or whose', function () {
    ['scene' => $s] = liveScene();
    $leader = supervisor('Dept', [$s->bonuses]);
    $alerts = floorSeenBy($leader)['alerts'];

    expect(array_column($alerts, 'hidden'))->toBe([true, true, true])
        ->and(array_column($alerts, 'text'))->toBe(['A ticket in Payments — outside your scope, so the details stay hidden', 'A ticket in Payments — outside your scope, so the details stay hidden', 'A queue in Payments — outside your scope, so the details stay hidden'])
        ->and(array_column($alerts, 'link'))->toBe([null, null, null]);
    $written = (string) json_encode($alerts, JSON_UNESCAPED_UNICODE);
    foreach (['Fixture', 'Deposits', $s->deposits, $s->tickets['F']->id, $s->tickets['E']->id, $s->people['sara']->identifier(), $s->people['hana']->identifier()] as $secret) {
        expect(str_contains($written, $secret))->toBeFalse($secret);
    }
});

it('B5-C12, B5-C13: a lost agent is one alert with the number of tickets, and says whether they go back by themselves', function () {
    ['scene' => $s, 'boss' => $boss] = liveScene();
    $abel = $s->people['abel']->identifier();
    flagged($s, ['G'], 'heartbeat_lost');

    $lost = alertOf(floorSeenBy($boss), 'heartbeat_lost');
    expect($lost['text'])->toBe('Abel Fixture cannot be reached. 1 open ticket is flagged.')
        ->and($lost['auto_return'])->toBeFalse()
        ->and($lost['note'])->toBe('Auto-return is off: the tickets stay with this agent until you act.')
        ->and($lost['agent_id'])->toBe($abel)
        ->and($lost['link'])->toBe(['href' => '/inbox?view=rescue', 'label' => 'Open Rescue']);

    app(SettingsRepository::class)->set('routing.rescue.auto', true);
    expect(alertOf(floorSeenBy($boss), 'heartbeat_lost')['note'])->toBe('Auto-return is on: the tickets go back to the queue by themselves.');
});

it('B5-C13: tickets that went back already ask nothing of anybody', function () {
    ['scene' => $s, 'boss' => $boss] = liveScene();
    app(SettingsRepository::class)->set('routing.rescue.auto', true);
    $abel = $s->people['abel']->identifier();
    $s->world->event($s->ago(2), 'ticket.assigned', ['ticket_id' => $s->tickets['G']->id, 'old_assignee_id' => $abel, 'new_assignee_id' => null, 'by' => null]);
    DB::connection('pgsql_platform')->table('tickets')->where('id', $s->tickets['G']->id)->update(['assignee_id' => null]);
    flagged($s, ['G'], 'heartbeat_lost', returned: true);

    $back = alertOf(floorSeenBy($boss), 'heartbeat_lost');
    expect($back['text'])->toBe('Abel Fixture could not be reached. 1 ticket went back to the queue.')
        ->and($back['note'])->toBe('Auto-return is on: you have nothing to do.')
        ->and($back['over'])->toBeTrue()->and($back['link'])->toBeNull();
});

it('B5-C12, Doc 11 FR-16: a line that takes no messages is one alert for its open chats, and says that auto-return does not apply', function () {
    ['scene' => $s, 'boss' => $boss] = liveScene();
    app(SettingsRepository::class)->set('routing.rescue.auto', true);
    DB::connection('pgsql_platform')->table('tickets')->whereIn('id', [$s->tickets['E']->id, $s->tickets['F']->id])->update(['channel_unreachable' => true]);

    $seen = floorSeenBy($boss)['alerts'];
    $alerts = array_values(array_filter($seen, fn (array $one): bool => $one['kind'] === 'channel_unreachable'));
    expect($alerts)->toHaveCount(1)
        ->and($alerts[0]['title'])->toBe('Rescue: channel unreachable')
        ->and($alerts[0]['text'])->toContain('2 conversations in Payments cannot be answered.')
        ->and($alerts[0]['note'])->toBe('Auto-return does not apply here: the tickets stay with their agents until the line is back.')
        ->and($alerts[0]['auto_return'])->toBeFalse()
        ->and($alerts[0]['link'])->not->toBeNull();

    DB::connection('pgsql_platform')->table('tickets')->where('tenant_id', $s->tenantId)->update(['channel_unreachable' => false]);
    expect(array_column(floorSeenBy($boss)['alerts'], 'kind'))->not->toContain('channel_unreachable');
});

it('Doc 11 EC-03: tickets whose queue is gone are one alert that leads to the place where they are placed', function () {
    ['scene' => $s, 'boss' => $boss] = liveScene();
    DB::connection('pgsql_platform')->table('tickets')->whereIn('id', [$s->tickets['A']->id, $s->tickets['B']->id])->update(['queue_id' => null, 'department_id' => $s->payments]);
    flagged($s, ['A', 'B'], 'orphaned');

    $alert = alertOf(floorSeenBy($boss), 'orphaned');
    expect($alert['text'])->toBe('A queue in Payments was deleted while 2 tickets were open. They are not routed until you place them.')
        ->and($alert['link']['label'])->toBe('Place these tickets');
});

it('Doc 05: a reply window that closes counts down to its end, and is gone when the customer writes again', function () {
    ['scene' => $s, 'boss' => $boss] = liveScene();
    $chat = DB::table('tickets')->where('id', $s->tickets['E']->id)->value('conversation_id');
    $ends = $s->world->at($s->ago(-8));
    DB::connection('pgsql_platform')->table('conversations')->where('id', $chat)->update(['reply_window_expires_at' => $ends]);
    $s->world->event($s->ago(1), 'telegram.window.closing', ['conversation_id' => $chat]);

    $alert = alertOf(floorSeenBy($boss), 'window_closing');
    expect(strtotime($alert['until']))->toBe(strtotime($ends))->and($alert['text'])->toContain('the time to reply on Telegram is running out');

    $s->world->event($s->ago(0), 'telegram.window.reopened', ['conversation_id' => $chat]);
    expect(alertOf(floorSeenBy($boss), 'window_closing'))->toBeNull();
});

it('Doc 05, Doc 14: a line that is not well stays in the feed until it is well; the newest state alone is shown', function () {
    ['scene' => $s, 'boss' => $boss] = liveScene();
    $line = (string) Str::uuid7();
    $s->world->event($s->ago(300), 'channel.health.changed', ['channel' => 'telegram_direct', 'channel_ref_id' => $line, 'status' => 'degraded']);
    $s->world->event($s->ago(200), 'channel.health.changed', ['channel' => 'telegram_direct', 'channel_ref_id' => $line, 'status' => 'down']);
    $gateway = $s->world->insert('sms_gateways', ['name' => '[FIXTURE] gateway', 'driver' => 'http_generic', 'health' => 'down', 'circuit_state' => 'open']);
    $s->world->event($s->ago(100), 'sms.gateway.health_changed', ['gateway_id' => $gateway, 'old_health' => 'healthy', 'new_health' => 'down']);
    $floor = floorSeenBy($boss);

    expect(collect($floor['alerts'])->where('kind', 'channel_health')->values()->all())->toHaveCount(1)
        ->and(alertOf($floor, 'channel_health'))->toMatchArray(['tone' => 'bad', 'over' => false, 'text' => 'Telegram is down: nothing is sent or received'])
        ->and(alertOf($floor, 'gateway'))->toMatchArray(['tone' => 'bad', 'text' => '[FIXTURE] gateway is switched off for now after repeated failures. 0 messages wait.']);

    $s->world->event($s->ago(1), 'channel.health.changed', ['channel' => 'telegram_direct', 'channel_ref_id' => $line, 'status' => 'healthy']);
    expect(alertOf(floorSeenBy($boss), 'channel_health'))->toMatchArray(['tone' => 'good', 'over' => true, 'text' => 'Telegram is well again']);
});

it('Doc 09 FR-17 / Doc 08 BR-03: an anomaly carries its size; who may not know of responsible-gaming talk reads the numbers without it', function () {
    ['scene' => $s, 'boss' => $boss] = liveScene();
    $scan = function (int $minutes, string $kind, string $readers, array $whole, ?array $without) use ($s): void {
        $id = $s->world->insert('ai_decisions', ['surface' => 'supervisor', 'task' => 'anomaly_scan', 'provider' => 'fixture', 'model' => 'm', 'layer_hashes' => '{}',
            'response_payload' => ['alerts' => $whole] + ($without === null ? [] : ['alerts_without_rg' => $without]), 'created_at' => $s->world->at($s->ago($minutes))]);
        $s->world->event($s->ago($minutes), 'ai.anomaly.detected', ['decision_id' => $id, 'kind' => $kind, 'readers' => $readers]);
    };
    $scan(5, 'volume', 'all', [['kind' => 'volume', 'delta_pct' => 80]], [['kind' => 'volume', 'delta_pct' => 60]]);
    $scan(6, 'sentiment', 'with_rg_key', [['kind' => 'sentiment', 'delta_pct' => -30]], []);
    $scan(7, 'volume', 'without_rg_key', [], [['kind' => 'volume', 'delta_pct' => 210]]);
    $scan(8, 'volume', 'all', [['kind' => 'volume', 'delta_pct' => 90]], null);   // from before the second list: a sum over every row

    $all = collect(floorSeenBy($boss)['alerts'])->where('kind', 'ai_anomaly');
    expect($all->pluck('text')->all())->toBe(['New messages are 80% above their usual level', 'The mood of incoming messages fell clearly below its average', 'New messages are 90% above their usual level'])
        ->and($all->first()['link']['href'])->toBe('/reports/customer?preset=today');
    expect(collect(floorSeenBy(supervisor('All'))['alerts'])->where('kind', 'ai_anomaly')->pluck('text')->all())
        ->toBe(['New messages are 60% above their usual level', 'New messages are 210% above their usual level']);
});

it('B5-B09: "today" reaches back past the hour the board shows', function () {
    ['scene' => $s, 'boss' => $boss] = liveScene();
    $s->world->event($s->ago(150), 'sla.breached', ['ticket_id' => $s->tickets['G']->id, 'stage' => 'next_response', 'instance_id' => null, 'due_at' => null, 'late_fired' => false]);
    $kinds = fn (string $window): array => collect(knockAs($boss, 'GET', '/reports/live/alerts'.$window)->assertOk()->json('alerts'))->countBy('kind')->sortKeys()->all();

    expect($kinds(''))->toBe(['sla_breached' => 1, 'sla_warned' => 1, 'starved' => 1])
        ->and($kinds('?window=today'))->toBe(['sla_breached' => 2, 'sla_warned' => 1, 'starved' => 1]);
});
