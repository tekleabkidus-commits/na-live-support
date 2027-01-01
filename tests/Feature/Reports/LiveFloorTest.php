<?php

declare(strict_types=1);

use App\Domain\Inbox\Status\AgentStatus;
use App\Domain\Reports\Live\FloorPoke;
use App\Domain\Reports\Live\FloorStore;
use App\Domain\Reports\Live\FloorView;
use App\Domain\Reports\Live\LiveNumbers;
use App\Domain\Reports\Query\ReportViewer;
use App\Domain\Routing\Supervision\QueueTableRow;
use App\Domain\Routing\Waiting\WaitingSets;
use App\Events\Conversations\RealtimePush;
use App\Jobs\Realtime\CloseLiveConnections;
use App\Jobs\Reports\AnnounceFloor;
use App\Models\User;
use App\Support\Tenancy\RlsSession;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;

/*
|--------------------------------------------------------------------------
| Doc 15 FR-05 / FR-10 — the live floor against a floor written by hand
|--------------------------------------------------------------------------
|
| Every expected number is counted from Database\Seeders\Support\LiveScene, which says who waits, who holds what and what
| happened today. The scene is committed, because the platform connection writes it; afterEach removes it.
|
*/

require_once __DIR__.'/../../Support/live-floor.php';

// No WebSocket server listens here, and closing somebody's connection is tried five times (Doc 07 SEC-01).
beforeEach(fn () => Bus::fake([CloseLiveConnections::class]));
afterEach(function (): void {
    cleanupTenants($GLOBALS['live_tenants'] ?? []);
    $GLOBALS['live_tenants'] = [];
});

it('FR-10: the six tiles, the queues and the people show exactly what is written in the scene', function () {
    ['scene' => $s, 'boss' => $boss] = liveScene();
    $floor = floorSeenBy($boss);

    // A, B, C and D wait; the spam ticket and the one from a test chat never count (BR-02)
    expect($floor['tiles']['waiting'])->toMatchArray(['key' => 'live.waiting', 'state' => 'ok', 'value' => 4])
        ->and($floor['tiles']['oldest_wait']['value'])->toBeBetween(2400, 2410)
        ->and($floor['tiles']['oldest_wait'])->toMatchArray(['cap_minutes' => 30, 'past_cap' => true])
        ->and($floor['tiles']['active_chats']['value'])->toBe(3)
        ->and($floor['tiles']['agents_online'])->toMatchArray(['value' => 2, 'of' => 3, 'away' => 1, 'lost' => 0])
        ->and($floor['tiles']['sla_at_risk'])->toMatchArray(['value' => 1, 'stages' => ['first_response' => 1]])
        ->and($floor['tiles']['breaches_today'])->toMatchArray(['value' => 1, 'yesterday' => 1])
        ->and($floor['degraded'])->toBeFalse()->and($floor['failed'])->toBe([]);

    // longest wait first (B5-B02)
    expect(array_column($floor['queues'], 'name'))->toBe(['Deposits', 'Bonuses', 'Safer play']);
    $deposits = $floor['queues'][0];
    expect($deposits)->toMatchArray(['queue_id' => $s->deposits, 'department' => 'Payments', 'depth' => 2, 'starved' => 1, 'eligible' => 2, 'online' => 2, 'members' => 3, 'throughput_30m' => 2])
        ->and($deposits['spark'])->toBe([0, 0, 0, 0, 0, 0, 1, 0, 1, 0, 0, 0])
        ->and(array_column($deposits['temporary'], 'name'))->toBe(['Abel Fixture'])
        ->and($floor['queues'][1])->toMatchArray(['depth' => 1, 'eligible' => 0, 'online' => 0, 'starved' => 0]);

    $agents = array_column($floor['agents'], null, 'name');
    expect(array_keys($agents))->toEqualCanonicalizing(['Sara Fixture', 'ሃና Fixture', 'Abel Fixture'])
        ->and($agents['Sara Fixture'])->toMatchArray(['status' => 'online', 'origin' => 'self', 'load' => 1, 'capacity' => 5, 'own_capacity' => false, 'today' => ['handled' => 1, 'resolved' => 1, 'csat' => 5, 'csat_n' => 1]])
        ->and($agents['ሃና Fixture']['today'])->toBe(['handled' => 0, 'resolved' => 0, 'csat' => null, 'csat_n' => 0])
        ->and($agents['Abel Fixture'])->toMatchArray(['status' => 'away', 'load' => 1, 'today' => ['handled' => 1, 'resolved' => 0, 'csat' => null, 'csat_n' => 0]]);

    // B5-B13: a department in which nothing can wait is named
    expect(array_column($floor['no_queues'], 'id'))->toBe([$s->verification]);
});

it('Doc 11 §8: the row of a queue agrees with the contract Doc 11 wrote for it', function () {
    ['scene' => $s, 'boss' => $boss] = liveScene();
    app(WaitingSets::class)->rebuild(static fn (object $row): int => 1);
    $sets = app(WaitingSets::class);
    $sets->remove($s->deposits, $s->tickets['Test']->id); // the router waits for test chats too, the numbers do not (N-14)
    $contract = app(QueueTableRow::class)->row($s->deposits);
    $row = floorSeenBy($boss)['queues'][0];

    foreach (['queue_id', 'depth', 'eligible', 'online'] as $key) {
        expect($row[$key])->toBe($contract[$key], $key);
    }
    /** @var array{keys: list<string>} $fixture */
    $fixture = json_decode((string) file_get_contents(base_path('fixtures/routing/contracts/doc15-queue-table-row.json')), true);
    // band and degraded are what a customer is told; they stand in the opened queue (LiveInterventionsTest)
    expect(array_diff($fixture['keys'], ['band', 'degraded'], array_keys($row)))->toBe([]);
});

it('FR-05: every live number of the dictionary is the number of the floor', function (string $key, int $expected) {
    ['boss' => $boss] = liveScene();
    $number = app(LiveNumbers::class)->value($key, ReportViewer::of($boss));

    expect($number)->toMatchArray(['state' => 'live', 'key' => $key, 'degraded' => false]);
    $key === 'live.oldest_wait'
        ? expect($number['value'])->toBeBetween($expected, $expected + 10)->and($number['unit'])->toBe('seconds')
        : expect($number['value'])->toBe($expected)->and($number['unit'])->toBe('count');
})->with([
    'waiting' => ['live.waiting', 4],
    'oldest wait' => ['live.oldest_wait', 2400],
    'active chats' => ['live.active_chats', 3],
    'agents online' => ['live.agents_online', 2],
    'at risk' => ['live.sla_at_risk', 1],
    'breaches today' => ['live.breaches_today', 1],
    // E is close, F is missed, one ticket stands past the cap
    'alerts' => ['live.alerts', 3],
]);

it('BR-03: a stored number is refused by the live reader', function () {
    ['boss' => $boss] = liveScene();
    app(LiveNumbers::class)->value('sla.breaches', ReportViewer::of($boss));
})->throws(InvalidArgumentException::class);

it('SEC-01: each scope sees its own part of the floor', function () {
    ['scene' => $s] = liveScene();

    $dept = floorSeenBy(supervisor('Dept', [$s->bonuses]));
    expect(array_column($dept['queues'], 'name'))->toBe(['Bonuses'])
        ->and($dept['tiles']['waiting']['value'])->toBe(1)->and($dept['tiles']['active_chats']['value'])->toBe(1)
        ->and($dept['tiles']['breaches_today']['value'])->toBe(0)->and($dept['tiles']['sla_at_risk']['value'])->toBe(0)
        ->and(array_column($dept['agents'], 'name'))->toBe(['Abel Fixture'])
        ->and(array_column($dept['departments'], 'id'))->toBe([$s->bonuses]);

    // the team of Sara: her work, and nobody else's
    $team = floorSeenBy(supervisor('Team', team: $s->team));
    expect($team['tiles']['active_chats']['value'])->toBe(1)->and($team['tiles']['sla_at_risk']['value'])->toBe(1)->and($team['tiles']['breaches_today']['value'])->toBe(0)
        ->and(array_column($team['agents'], 'name'))->toBe(['Sara Fixture']);

    $own = floorSeenBy(supervisor('Own'));
    expect($own['queues'])->toBe([])->and($own['tiles']['waiting']['value'])->toBe(0)->and($own['tiles']['active_chats']['value'])->toBe(0)->and($own['agents'])->toBe([]);

    // one department chosen on the screen narrows the tiles too; a foreign one is not taken
    $boss = supervisor('All', more: ['customers.rg_flag.view']);
    expect(floorSeenBy($boss, $s->payments)['tiles']['waiting']['value'])->toBe(2)
        ->and(floorSeenBy(supervisor('Dept', [$s->bonuses]), $s->payments)['department'])->toBeNull();
});

it('Doc 08 BR-03: without the right to such cases the responsible-gaming queue is absent, in the table and in every number', function () {
    ['scene' => $s] = liveScene();
    $floor = floorSeenBy(supervisor('All'));

    expect(array_column($floor['queues'], 'name'))->toBe(['Deposits', 'Bonuses'])
        ->and($floor['tiles']['waiting']['value'])->toBe(3)
        ->and((string) json_encode($floor))->not->toContain($s->saferQueue);
});

it('BR-04, AC-04: without the individual-metrics right no personal result is anywhere in the answer; names, status and load stay', function () {
    liveScene();
    $floor = floorSeenBy(supervisor('All'));
    $entitled = floorSeenBy(supervisor('All', more: ['reports.agents.individual']));

    expect($floor['people'])->toBeFalse()->and(array_column($floor['agents'], 'name'))->toContain('Sara Fixture');
    foreach ($floor['agents'] as $agent) {
        expect($agent)->not->toHaveKey('today')->toHaveKeys(['status', 'load', 'capacity', 'since']);
    }
    $json = (string) json_encode($floor);
    foreach (['handled', 'resolved', 'csat'] as $word) {
        expect($json)->not->toContain('"'.$word);
    }
    expect($entitled['people'])->toBeTrue()->and($entitled['agents'][0])->toHaveKey('today');
});

it('Doc 07 FR-28: a status says who set it, and a person with a limit of their own shows it', function () {
    ['scene' => $s, 'boss' => $boss, 'tenant' => $tenant] = liveScene();
    app(AgentStatus::class)->force($boss, $s->people['hana']->identifier(), 'away');
    DB::connection('pgsql_platform')->table('user_routing_capacity')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $tenant, 'user_id' => $s->people['abel']->identifier(), 'capacity' => 2, 'set_by' => $boss->identifier()]);
    Redis::connection('volatile')->command('del', [sprintf('t:%s:agent_heartbeat:%s', $tenant, $s->people['sara']->identifier())]);
    $agents = array_column(floorSeenBy($boss)['agents'], null, 'name');

    expect($agents['ሃና Fixture'])->toMatchArray(['status' => 'away', 'origin' => 'forced', 'set_by' => 'Marta Fixture'])
        ->and($agents['Sara Fixture'])->toMatchArray(['status' => 'away', 'origin' => 'lost', 'set_by' => null])
        ->and($agents['Abel Fixture'])->toMatchArray(['capacity' => 2, 'own_capacity' => true, 'origin' => 'self']);
    // the loss was written down by Doc 07's own rule, not only shown
    expect(DB::table('agent_statuses')->where('user_id', $s->people['sara']->identifier())->value('reason'))->toBe('heartbeat_lost');
});

it('R-03, NFR-02: many events and many screens cost one look at the truth a second, and one announcement', function () {
    ['boss' => $boss] = liveScene();
    Event::fake([RealtimePush::class]);
    Bus::fake([AnnounceFloor::class, CloseLiveConnections::class]);
    $store = app(FloorStore::class);
    usleep(1_050_000 - (int) (microtime(true) * 1e6) % 1_000_000);

    $looks = 0;
    DB::listen(static function ($query) use (&$looks): void {
        $looks += str_contains($query->sql, 'AS oldest') ? 1 : 0;
    });
    $first = $store->read();
    for ($i = 0; $i < 40; $i++) {
        FloorPoke::changed('ticket.assigned');
        $last = $store->read();
    }
    // forty events and forty readers within a moment: at most two different seconds were touched
    expect($looks)->toBeLessThanOrEqual(2)->and($last['version'])->toBeLessThanOrEqual($first['version'] + 40);
    expect(count(Event::dispatched(RealtimePush::class)))->toBeLessThanOrEqual(2)->toBeGreaterThanOrEqual(1);
    Bus::assertDispatched(AnnounceFloor::class); // the last change is told too

    // and what goes out is a number, nothing else (SEC-05)
    /** @var RealtimePush $push */
    $push = Event::dispatched(RealtimePush::class)->first()[0];
    expect($push->channelName)->toEndWith('.supervisor')->and($push->eventName)->toBe('floor.changed')->and(array_keys($push->payload))->toBe(['v', 'version']);

    usleep(1_050_000 - (int) (microtime(true) * 1e6) % 1_000_000);
    expect($store->read())->toMatchArray(['behind' => false, 'version' => $store->version()]);
});

it('says that a newer picture is on its way while the second is not over', function () {
    liveScene();
    $store = app(FloorStore::class);
    usleep(1_050_000 - (int) (microtime(true) * 1e6) % 1_000_000);
    $store->read();
    FloorPoke::changed('ticket.assigned');

    expect($store->read()['behind'])->toBeTrue();
});

it('announces nothing while nobody looks, and ignores events that change nothing on a floor', function () {
    liveScene();
    Event::fake([RealtimePush::class]);
    FloorPoke::changed('ticket.assigned');
    Event::assertNotDispatched(RealtimePush::class);

    $store = app(FloorStore::class);
    $store->read();
    $version = $store->version();
    FloorPoke::changed('kb.article.viewed');
    expect($store->version())->toBe($version);
});

it('EC-08: a change nobody told of is corrected by the next look at the truth', function () {
    ['scene' => $s, 'boss' => $boss] = liveScene();
    $store = app(FloorStore::class);
    $kept = $store->read();
    DB::connection('pgsql_platform')->table('tickets')->where('id', $s->tickets['B']->id)->update(['assignee_id' => $s->people['hana']->identifier()]);

    // the same version, but older than the quiet time
    $kept['picture']['read_us'] -= (FloorStore::QUIET_SECONDS + 1) * 1_000_000;
    app(App\Support\Cache\TenantCache::class)->put('reports:live:floor', ['picture' => $kept['picture'], 'version' => $kept['version']], 60, 'test');
    usleep(1_050_000 - (int) (microtime(true) * 1e6) % 1_000_000);

    expect(app(FloorView::class)->for($boss)['tiles']['waiting']['value'])->toBe(3);
});

it('FS-03: without Redis the floor goes on, read from the records, and says so', function () {
    ['boss' => $boss] = liveScene();
    foreach (['volatile', 'durable', 'default', 'cache'] as $name) {
        config(["database.redis.{$name}.host" => '127.0.0.1', "database.redis.{$name}.port" => 1, "database.redis.{$name}.timeout" => 0.2]);
    }
    config(['cache.default' => 'redis']);
    app()->forgetInstance('redis');
    app()->forgetInstance('cache');
    app()->forgetInstance('cache.store');
    Redis::clearResolvedInstances();
    Illuminate\Support\Facades\Cache::clearResolvedInstances();

    try {
        $floor = app(FloorStore::class)->read();
        expect($floor['degraded'])->toBeTrue()->and($floor['picture']['failed'])->toBe([])
            ->and(array_sum(array_column($floor['picture']['queues'], 'depth')))->toBe(4)
            ->and(array_column($floor['picture']['agents'], 'status', 'name'))->toMatchArray(['Sara Fixture' => 'online', 'Abel Fixture' => 'away']);
        FloorPoke::changed('ticket.assigned'); // an event never fails for the sake of a screen
    } finally {
        app()->forgetInstance('redis');
        app()->forgetInstance('cache');
        Redis::clearResolvedInstances();
        Illuminate\Support\Facades\Cache::clearResolvedInstances();
    }
});

it('B5-B17: a part that cannot be read takes its own tiles down and nothing else', function () {
    ['boss' => $boss] = liveScene();
    // the question for the closing reply windows, which only the alerts ask, does not come back
    DB::connection()->beforeExecuting(function (string $sql): void {
        if (str_contains($sql, 'telegram.window.reopened')) {
            throw new RuntimeException('[FIXTURE] broken');
        }
    });
    $floor = floorSeenBy($boss);

    expect($floor['alerts'])->toBeNull()->and($floor['failed'])->toBe(['alerts'])->and($floor['tiles']['waiting']['value'])->toBe(4);
    expect(app(LiveNumbers::class)->value('live.alerts', ReportViewer::of($boss))['state'])->toBe('error');
});

it('SEC-05: the supervisor channel opens for this company and this right only', function () {
    ['boss' => $boss, 'tenant' => $tenant] = liveScene();
    $agent = grantPermissions(User::factory()->create(), ['tickets.view', 'reports.view'], 'No floor');
    // the null broadcaster of the suite says yes to everything: the real one, as in production
    config(['broadcasting.default' => 'reverb']);
    require base_path('routes/channels.php');
    $ask = function (User $user, string $channel): int {
        app(TenantContext::class)->clear();
        app(RlsSession::class)->clear();

        return $this->actingAs($user, 'staff')->postJson('https://localhost/broadcasting/auth', ['channel_name' => $channel, 'socket_id' => '123.456'])->status();
    };

    expect($ask($boss, "private-tenant.{$tenant}.supervisor"))->toBe(200)
        ->and($ask($boss, 'private-tenant.'.Str::uuid7().'.supervisor'))->toBe(403)
        ->and($ask($agent, "private-tenant.{$tenant}.inbox"))->toBe(200) // the same person is let in elsewhere
        ->and($ask($agent, "private-tenant.{$tenant}.supervisor"))->toBe(403);
});
