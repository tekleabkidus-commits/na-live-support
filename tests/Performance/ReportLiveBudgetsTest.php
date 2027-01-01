<?php

declare(strict_types=1);

use App\Events\Conversations\RealtimePush;
use App\Jobs\Realtime\CloseLiveConnections;
use App\Jobs\Reports\AnnounceFloor;
use App\Jobs\Reports\ReportTouchConsumer;
use App\Models\User;
use App\Support\Tenancy\ResolutionSource;
use App\Support\Tenancy\RlsSession;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/*
 | Doc 15 NFR-02, R-03, AC-07: a tile of the live floor shows an event at most 2 s later, and fifty supervisors cost the
 | database what one costs.
 |
 | What is real here: the consumer that hears the event, the one-second rules of FloorPoke and FloorStore, the door that
 | answers a screen, the records behind it. What is played: the outbox relay and the socket (their own budgets stand in
 | Doc 01 and FoundationBudgetsTest), and the screen, which asks when useFloor.ts asks. NOT proven here: fifty browsers at
 | the same time. That is a load test (Doc 19, L2).
 */

require_once __DIR__.'/../Support/live-floor.php';

/** useFloor.ts: a screen waits a moment after the announcement, so that not all ask at once. */
const SCREEN_SPREAD_MS = 250;
const SCREEN_AGAIN_MS = 1_050;

beforeEach(fn () => Bus::fake([CloseLiveConnections::class, AnnounceFloor::class]));
afterEach(function (): void {
    cleanupTenants($GLOBALS['live_tenants'] ?? []);
    $GLOBALS['live_tenants'] = [];
});

function floorTenant(string $tenant): void
{
    app(TenantContext::class)->clear();
    app(TenantContext::class)->bind($tenant, ResolutionSource::Console);
    app(RlsSession::class)->set($tenant);
}

test('NFR-02, AC-07: a ticket that begins to wait is on the tile ≤ 2 s later, on a floor where something happens all the time', function (): void {
    ['scene' => $s, 'boss' => $boss, 'tenant' => $tenant] = liveScene();
    Event::fake([RealtimePush::class]);
    $door = fn (): array => knockAs($boss, 'GET', '/reports/live/data')->assertOk()->json();
    $first = $door();
    $waiting = $first['tiles']['waiting']['value'];
    $now = static fn (): float => hrtime(true) / 1e6;

    /** @var list<float> $came when each ticket was there */
    $came = [];
    $seen = [];
    $asks = [$now()];          // when the screen will ask
    $held = [];                // when a held-back announcement goes out
    [$pushes, $jobs] = [0, 0];
    $end = $now() + 15_000;
    $nextTicket = $now() + 300;
    while ($now() < $end || (count($seen) < count($came) && $now() < $end + 5_000)) {
        floorTenant($tenant);
        if ($now() >= $nextTicket && $now() < $end) {
            $ticket = $s->waiting('New '.count($came), 0, $s->payments, $s->deposits);
            $ticket->save();
            $event = $s->world->event($s->ago(0), 'ticket.waiting', ['ticket_id' => $ticket->id, 'queue' => $s->deposits, 'position' => 1]);
            $came[] = $now();
            app()->call([new ReportTouchConsumer($event), 'handle']);
            $nextTicket = $now() + random_int(150, 900);
        }
        foreach ($held as $i => $at) {
            if ($now() >= $at) {
                unset($held[$i]);
                app()->call([new AnnounceFloor, 'handle']);
            }
        }
        if (($more = Bus::dispatched(AnnounceFloor::class)->count()) > $jobs) {
            array_push($held, ...array_fill(0, $more - $jobs, $now() + 1_000));
            $jobs = $more;
        }
        if (($more = Event::dispatched(RealtimePush::class)->count()) > $pushes) {
            $pushes = $more;
            $asks = [$now() + random_int(0, SCREEN_SPREAD_MS)]; // one timer: an announcement moves it
        }
        if ($asks !== [] && $now() >= $asks[0]) {
            $got = $door();
            $asks = $got['behind'] ? [$now() + SCREEN_AGAIN_MS] : [];
            for ($shown = $got['tiles']['waiting']['value'] - $waiting; count($seen) < $shown;) {
                $seen[] = $now() - $came[count($seen)];
            }
        }
        usleep(5_000);
    }
    expect(count($seen))->toBe(count($came))->toBeGreaterThan(12);
    sort($seen);
    $p95 = $seen[(int) floor((count($seen) - 1) * 0.95)];
    $stats = ['p50' => $seen[intdiv(count($seen), 2)], 'p99' => $p95, 'max' => $seen[count($seen) - 1]];
    reportBudget('event to tile, p95 (NFR-02)', 2_000.0, $stats);
    assertBudget('event to tile, p95 (NFR-02)', $stats, 2_000.0);
});

test('R-03: one look at the truth costs the same number of queries for a small and for a large floor, and fifty readers share it', function (): void {
    ['scene' => $s, 'tenant' => $tenant] = liveScene();
    $people = [];
    for ($i = 0; $i < 50; $i++) { // different people with different rights: nobody can live from the other's answer
        $people[] = match ($i % 3) {
            0 => supervisor('All', [], ['reports.agents.individual']),
            1 => supervisor('Dept', [$s->payments]),
            default => supervisor('Dept', [$s->bonuses], ['reports.agents.individual']),
        };
    }
    commitFixtures();
    foreach ($people as $one) {
        knockAs($one, 'GET', '/reports/live/data')->assertOk(); // rights and words are in their caches
    }
    $count = static function (User $user): array {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $answer = knockAs($user, 'GET', '/reports/live/data')->assertOk()->json();
        $log = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        return ['all' => count($log), 'looks' => count(array_filter($log, static fn (string $sql): bool => str_contains($sql, 'AS oldest'))),
            'floor' => count(preg_grep('/\b(tickets|events|messages|conversations|sla_instances|queue_members|rescue_flags|csat)\b/', $log) ?: []), 'waiting' => $answer['tiles']['waiting']['value']];
    };
    $newSecond = static function () use ($tenant): void {
        floorTenant($tenant);
        App\Domain\Reports\Live\FloorPoke::changed();
        usleep(1_050_000 - (int) (microtime(true) * 1e6) % 1_000_000);
    };

    $newSecond();
    $small = $count($people[0]);
    floorTenant($tenant);
    for ($i = 0; $i < 120; $i++) {
        $s->waiting('Many '.$i, 1 + $i / 10, $s->payments, $s->deposits)->save();
    }
    $newSecond();
    $large = $count($people[0]);
    expect($small['looks'])->toBe(1)->and($large['looks'])->toBe(1)
        ->and($large['waiting'])->toBe($small['waiting'] + 120)
        ->and($large['all'])->toBe($small['all']);

    // the other forty-nine, each in their own scope, within the time a picture is good for
    $began = hrtime(true);
    $others = array_map($count, array_slice($people, 1));
    $took = (hrtime(true) - $began) / 1e6;
    $looks = array_sum(array_column($others, 'looks'));
    // at most one look for every eight seconds that pass, whoever asks
    expect($looks)->toBeLessThanOrEqual((int) ceil($took / 8_000));
    // who read while somebody else's picture was good: their own rights, and one look for the names in the alerts they may see
    $own = array_filter($others, static fn (array $one): bool => $one['looks'] === 0);
    fwrite(STDERR, sprintf("  [floor] a look at the truth: %d of %d queries; each of %d further readers: %d to %d queries, at most %d of them on the floor; all of them after one another: %.0f ms\n",
        $large['floor'], $large['all'], count($own), min(array_column($own, 'all')), max(array_column($own, 'all')), max(array_column($own, 'floor')), $took));
    expect(max(array_column($own, 'floor')))->toBe(1)
        ->and(array_unique(array_column($others, 'waiting')))->not->toHaveCount(1);
});

test('NFR-02: the floor of fifty agents and five hundred waiting tickets is read and answered well inside the two seconds', function (): void {
    ['scene' => $s, 'boss' => $boss, 'tenant' => $tenant] = liveScene();
    for ($i = 0; $i < 500; $i++) {
        $s->waiting('Crowd '.$i, 1 + $i / 20, $i % 2 === 0 ? $s->payments : $s->bonuses, $i % 2 === 0 ? $s->deposits : $s->bonusQueue)->save();
    }
    $agents = User::factory()->count(50)->create();
    commitFixtures();
    foreach ($agents as $agent) {
        $s->world->insert('queue_members', ['queue_id' => $s->deposits, 'user_id' => $agent->identifier(), 'kind' => 'direct']);
    }
    // A live database has counted its tables; this one was filled a moment ago and PostgreSQL would plan for one row in each.
    DB::connection('pgsql_migrator')->statement('ANALYZE events, messages, tickets, conversations, customers, widgets, queue_members, sla_instances, sla_instance_stages');
    $times = [];
    for ($i = 0; $i < 8; $i++) {
        floorTenant($tenant);
        App\Domain\Reports\Live\FloorPoke::changed('queue.membership_changed');
        usleep(1_050_000 - (int) (microtime(true) * 1e6) % 1_000_000);
        $began = hrtime(true);
        $got = knockAs($boss, 'GET', '/reports/live/data')->assertOk()->json();
        $times[] = (hrtime(true) - $began) / 1e6;
        expect($got['behind'])->toBeFalse()->and($got['tiles']['waiting']['value'])->toBe(504);
    }
    sort($times);
    $stats = ['p50' => $times[4], 'p99' => $times[7], 'max' => $times[7]];
    reportBudget('live floor, 500 waiting (NFR-02)', 500.0, $stats);
    assertBudget('live floor, 500 waiting (NFR-02)', $stats, 500.0);

    // Doc 15 §12: at most 20 MB of Redis for a company's live window. The picture is the one thing kept there.
    floorTenant($tenant);
    $kept = strlen(serialize(app(App\Support\Cache\TenantCache::class)->get('reports:live:floor')));
    fwrite(STDERR, sprintf("  [floor] the picture in Redis: %.0f kB\n", $kept / 1024));
    expect($kept)->toBeGreaterThan(1_000)->toBeLessThan(20 * 1_048_576);
});
