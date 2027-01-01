<?php

declare(strict_types=1);

use App\Jobs\Realtime\CloseLiveConnections;
use App\Models\User;
use Illuminate\Support\Facades\Bus;

/*
 | Doc 15 BR-03, FR-13, SEC-04, SEC-05: live widgets on a dashboard and on the wall. The numbers are those written down in
 | Database\Seeders\Support\LiveScene: four wait (A, B, C, D), two of three agents are online, three alerts stand in the feed.
 */

require_once __DIR__.'/../../Support/live-floor.php';

beforeEach(fn () => Bus::fake([CloseLiveConnections::class]));
afterEach(function (): void {
    cleanupTenants($GLOBALS['live_tenants'] ?? []);
    $GLOBALS['live_tenants'] = [];
});

/**
 * @param  array<string, array<string, mixed>>  $specs  id → spec
 * @return list<array<string, mixed>>
 */
function liveWidgets(array $specs): array
{
    $out = [];
    foreach ($specs as $id => $spec) {
        $out[] = ['id' => $id, 'x' => 0, 'y' => count($out) * 5, 'w' => 6, 'h' => 5, 'spec' => $spec];
    }

    return $out;
}

/**
 * @param  array<string, array<string, mixed>>  $specs
 * @return array<string, array<string, mixed>>
 */
function livePreview(User $user, array $specs, ?string $as = null): array
{
    return knockAs($user, 'POST', '/reports/dashboards/preview', ['widgets' => liveWidgets($specs), 'ask' => ['preset' => 'last_30_days'], ...($as === null ? [] : ['as' => $as])])->assertOk()->json('panels');
}

test('a live widget shows the floor of this moment, in the scope of who looks, and says that it is live', function (): void {
    ['scene' => $s, 'boss' => $boss, 'tenant' => $tenant] = liveScene();
    $specs = [
        'waiting' => ['type' => 'kpi_card', 'metrics' => ['live.waiting']],
        'online' => ['type' => 'kpi_card', 'metrics' => ['live.agents_online']],
        'payments' => ['type' => 'kpi_card', 'metrics' => ['live.waiting'], 'filters' => ['department' => [$s->payments]]],
        'queue' => ['type' => 'kpi_card', 'metrics' => ['live.waiting'], 'filters' => ['queue' => [$s->deposits]]],
    ];
    $all = livePreview($boss, $specs);
    expect($all['waiting'])->toMatchArray(['state' => 'live', 'tier' => 'realtime'])
        ->and($all['waiting']['metrics'][0]['total']['value'])->toBe(4)
        ->and($all['online']['metrics'][0]['total'])->toMatchArray(['value' => 2, 'of' => 3])
        ->and($all['payments']['metrics'][0]['total']['value'])->toBe(2)
        ->and(strtotime($all['waiting']['as_of']))->toBeBetween(time() - 20, time() + 2);
    // the floor cannot be cut to one queue: the widget says so instead of showing everybody's four
    expect($all['queue']['state'])->toBe('unavailable')->and($all['queue'])->not->toHaveKey('metrics');

    bindTenant($tenant);
    $leader = supervisor('Dept', [$s->bonuses], ['reports.dashboards.create']);
    expect(livePreview($leader, $specs)['waiting']['metrics'][0]['total']['value'])->toBe(1);
});

test('the feed names tickets for who may see them, and for nobody when it is shown as another role would see it', function (): void {
    ['boss' => $boss] = liveScene();
    $feed = ['feed' => ['type' => 'activity_feed', 'metrics' => []]];
    $own = livePreview($boss, $feed)['feed'];
    expect($own['feed'])->toHaveCount(3)
        ->and($own['feed'][1]['text'])->toContain('Fixture F')
        ->and($own['feed'][1]['href'])->toStartWith('/inbox/t/');

    $as = livePreview($boss, $feed, (string) $boss->getAttribute('role_id'))['feed'];
    expect(array_column($as['feed'], 'href'))->toBe([null, null, null])
        ->and((string) json_encode($as, JSON_UNESCAPED_UNICODE))->not->toContain('Fixture')->not->toContain('Deposits')->toContain('A ticket in Payments');
});

test('the live floor on a wall: the numbers of now, a feed without a ticket or a name (SEC-04, SEC-05)', function (bool $narrow): void {
    ['scene' => $s, 'boss' => $boss] = liveScene();
    if ($narrow) { // a maker without any right to people: what the wall leaves out is not what tells it from its maker
        $boss = grantPermissions(User::factory()->create(['name' => 'Marta Fixture']), ['reports.view', 'reports.supervisor.live', 'reports.dashboards.create', 'tickets.view', 'conversations.view'], 'Live wall maker');
    }
    $url = knockAs($boss, 'POST', '/reports/walls', ['dashboard_id' => null, 'label' => 'Ops room', 'days' => 1])->assertCreated()->json('url');
    auth('staff')->forgetUser();
    test()->flushSession();

    $seen = [];
    $pages = 1;
    for ($page = 0; $page < $pages; $page++) {
        $answer = test()->getJson($url.'/numbers?page='.$page)->assertOk();
        $pages = count($answer->json('wall.pages'));
        $seen += $answer->json('panels');
        foreach (['Fixture', $s->tickets['F']->id, $s->people['sara']->identifier(), $boss->identifier(), '/inbox/'] as $secret) {
            expect(str_contains((string) $answer->getContent(), (string) $secret))->toBeFalse((string) $secret);
        }
    }
    $values = [];
    foreach ($seen as $panel) {
        expect($panel['state'])->not->toBe('error');
        foreach ($panel['metrics'] ?? [] as $head) {
            $values[$head['key']] ??= $head['total']['value'] ?? null;
        }
    }
    // three of the four: the queue of the protected players is not for a corridor either
    expect($values['live.waiting'])->toBe(3)
        ->and(collect($seen)->firstWhere('type', 'activity_feed')['feed'])->toHaveCount(3);
})->with(['its maker may see everything' => false, 'its maker may see no people' => true]);

test('B5-D01, US-05: the wall of the floor has its six numbers, its queues and what needs attention on one page, and a lock where the people would be', function (string $locale): void {
    ['scene' => $s, 'boss' => $boss] = liveScene();
    $boss->forceFill(['locale' => $locale])->save();
    commitFixtures();
    $url = knockAs($boss, 'POST', '/reports/walls', ['dashboard_id' => null, 'label' => 'Ops room', 'days' => 1])->assertCreated()->json('url');
    auth('staff')->forgetUser();
    test()->flushSession();
    $answer = test()->getJson($url.'/numbers')->assertOk();
    $panels = $answer->json('panels');

    expect($answer->json('wall.pages'))->toHaveCount(1)
        ->and(array_keys($panels))->toEqualCanonicalizing(['waiting', 'oldest_wait', 'active_chats', 'agents_online', 'sla_at_risk', 'breaches_today', 'queues', 'attention', 'people'])
        ->and($panels['people'])->toMatchArray(['state' => 'restricted'])->not->toHaveKeys(['rows', 'metrics', 'agents'])
        // the queue of the protected players is absent, not locked: a lock would say that there is one
        ->and($panels['queues']['queues'])->toHaveCount(2)
        ->and(array_keys($panels['queues']['queues'][0]))->toEqualCanonicalizing(['name', 'depth', 'oldest_wait_seconds', 'eligible', 'online'])
        ->and(array_sum(array_column($panels['queues']['queues'], 'depth')))->toBe($panels['waiting']['metrics'][0]['total']['value'])
        ->and((string) $answer->getContent())->not->toContain($s->saferQueue)->not->toContain($s->deposits);

    // every tile says under its number what the number is, as the tile of the page does
    foreach (['waiting', 'active_chats', 'agents_online'] as $tile) {
        expect($panels[$tile]['metrics'][0]['note'] ?? '')->not->toBe('', $tile);
    }
    foreach ($panels['attention']['feed'] as $line) {
        expect($line['text'])->not->toBe('')->not->toContain('reports_live.')->not->toContain(':')
            ->and($line['href'])->toBeNull();
    }
})->with(['en', 'am']);

test('B5-D01: an alarm stands on the card of the number that caused it, and nowhere else', function (): void {
    ['boss' => $boss] = liveScene();
    $cards = [];
    foreach (['waiting', 'oldest_wait', 'sla_at_risk', 'breaches_today'] as $name) {
        $cards[$name] = ['type' => 'kpi_card', 'metrics' => ['live.'.$name]];
    }
    $panels = livePreview($boss, $cards);
    $heads = array_map(static fn (array $panel): array => $panel['metrics'][0], $panels);
    foreach ($heads as $name => $head) {
        $expected = match ($name) {
            'waiting' => null,
            'oldest_wait' => ($head['total']['value'] ?? 0) > 1800 ? 'warning' : null,
            'sla_at_risk' => ($head['total']['value'] ?? 0) > 0 ? 'warning' : null,
            default => ($head['total']['value'] ?? 0) > 0 ? 'bad' : null,
        };
        expect($head['alarm'] ?? null)->toBe($expected, $name);
    }
    expect(array_filter(array_column($heads, 'alarm')))->not->toBe([]); // the scene has at least one: otherwise this proves nothing
});
