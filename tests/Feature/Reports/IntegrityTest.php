<?php

declare(strict_types=1);

use App\Domain\Reports\Query\MetricQuery;
use App\Domain\Reports\Query\ReportFilters;
use App\Domain\Reports\Store\Aggregator;
use App\Domain\Reports\Store\Filler;
use App\Domain\Reports\Store\Projector;
use App\Domain\Reports\Store\ReportHealth;
use App\Domain\Reports\Store\ReportState;
use App\Domain\Reports\Store\Rhythm;
use App\Domain\Reports\Store\Sampler;
use App\Domain\Reports\Store\Touches;
use App\Jobs\Reports\ReportTouchConsumer;
use Database\Seeders\Support\GoldenWeek;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\GoldenScene;

/*
|--------------------------------------------------------------------------
| Doc 15 FR-04, FR-06, NFR-06, T-02, T-06, EC-02, EC-03, FS-01, AC-02, AC-06, AC-10, R-02
|--------------------------------------------------------------------------
|
| The four nets under the numbers: repeated, late and mixed-up events end in the same numbers; the nightly check sees one
| wrong row; the badge goes when it does; and the rebuild brings a month that was spoiled on purpose back to the truth.
|
*/

/** @return array<string, array{want: float|int|null, got: float|null}> what differs from the paper */
function goldenDrift(GoldenScene $scene): array
{
    $wrong = [];
    foreach (GoldenWeek::expected() as $key => $want) {
        $got = app(MetricQuery::class)->total($key, $scene->range(), ReportFilters::none(), $scene->viewer())->value;
        if ($got === null || abs($got - (float) $want) >= 0.00001) {
            $wrong[$key] = ['want' => $want, 'got' => $got];
        }
    }

    return $wrong;
}

/** Hands one event to the consumer as the outbox relay does. */
function hearEvent(string $id): void
{
    app()->call([new ReportTouchConsumer($id), 'handle']);
}

it('comes to the same numbers when every event comes twice, late and in any order (AC-06, C-09)', function (int $seed): void {
    GoldenScene::run(function (GoldenScene $scene) use ($seed): void {
        app(Filler::class)->fill(); // the calendar is written down; the counting itself is left to the events
        DB::table('report_touches')->delete();
        /** @var list<string> $events */
        $events = DB::table('events')->orderBy('id')->pluck('id')->all();
        mt_srand($seed);
        $twice = [...$events, ...$events];
        usort($twice, static fn (): int => mt_rand(-1, 1));
        foreach (array_chunk($twice, 60) as $some) {
            foreach ($some as $id) {
                hearEvent($id);
            }
            app(Projector::class)->drain(); // counted in between, so that every order of counting is tried too
        }
        // What no event tells: the hour's look finds it.
        app(ReportState::class)->put('looked', ['at_us' => (time() - 60 * 86_400) * 1_000_000]);
        app(Rhythm::class)->look();
        app(Projector::class)->drain();

        expect(goldenDrift($scene))->toBe([])
            ->and(app(Sampler::class)->check(1000, 100_000)['drifted'])->toBe(0);
    }, counted: false);
})->with([1, 2]);

it('leaves spam out everywhere, and counts it everywhere once it turns out to be real (AC-02, EC-03, Doc 06 AC-06)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        expect(goldenDrift($scene))->toBe([]); // the week holds a spam ticket with a reply, a queue and a wait
        $ticket = $scene->week->tickets['spam'];
        DB::connection('pgsql_platform')->table('tickets')->where('id', $ticket->id)->update(['status' => 'open']);
        $on = $scene->week->world->day(6, '12:00:00');
        $scene->week->world->event($on, 'ticket.status_changed', ['ticket_id' => $ticket->id, 'conversation_id' => $scene->week->chats['spam'], 'old_status' => 'spam', 'new_status' => 'open', 'actor_type' => 'staff', 'actor_id' => null]);
        hearEvent($scene->week->world->event($on, 'ticket.spam_unmarked', ['ticket_id' => $ticket->id, 'conversation_id' => $scene->week->chats['spam'], 'restored_status' => 'open', 'actor_type' => 'staff', 'actor_id' => null]));
        $scene->count();

        $drift = goldenDrift($scene);
        $got = array_map(static fn (array $one): ?float => $one['got'], $drift);
        expect($got['tickets.created'])->toBe(9.0)->and($got['queue.volume_in'])->toBe(6.0)->and($got['agent.handled'])->toBe(5.0)->and($got['telegram.messages_in'])->toBe(9.0)
            ->and($got['telegram.messages_out'])->toBe(6.0)->and($got['tickets.backlog'])->toBe(5.0)
            ->and($got['tickets.frt.median'])->toBe(300.0) // 120, 300, 300, 4200, 51600
            ->and($drift)->not->toHaveKey('tickets.resolved')->not->toHaveKey('csat.avg');
        $first = app(MetricQuery::class)->series('tickets.created', $scene->range(), 'day', ReportFilters::none(), $scene->viewer());
        expect($first[3]->value)->toBe(1.0); // on Thursday, when it came, not on the day somebody noticed

        DB::connection('pgsql_platform')->table('tickets')->where('id', $ticket->id)->update(['status' => 'spam']);
        $later = $scene->week->world->day(6, '13:00:00');
        $scene->week->world->event($later, 'ticket.status_changed', ['ticket_id' => $ticket->id, 'conversation_id' => $scene->week->chats['spam'], 'old_status' => 'open', 'new_status' => 'spam', 'actor_type' => 'staff', 'actor_id' => null]);
        hearEvent($scene->week->world->event($later, 'ticket.spam_marked', ['ticket_id' => $ticket->id, 'conversation_id' => $scene->week->chats['spam'], 'conversation_blocked' => false, 'actor_type' => 'staff', 'actor_id' => null]));
        $scene->count();
        expect(goldenDrift($scene))->toBe([]);
    });
});

it('counts a merged ticket as one contact and no second piece of work, and takes it back when it is unmerged (EC-02)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $ticket = $scene->week->tickets['merged'];
        DB::connection('pgsql_platform')->table('tickets')->where('id', $ticket->id)->update(['status' => 'open', 'merged_into' => null, 'closed_at' => null]);
        $on = $scene->week->world->day(0, '10:20:00');
        $scene->week->world->event($on, 'ticket.status_changed', ['ticket_id' => $ticket->id, 'conversation_id' => null, 'old_status' => 'closed', 'new_status' => 'open', 'actor_type' => 'staff', 'actor_id' => null]);
        hearEvent($scene->week->world->event($on, 'ticket.unmerged', ['source_ticket_id' => $ticket->id, 'target_ticket_id' => $scene->week->tickets['one']->id, 'restored_status' => 'open', 'actor_type' => 'staff', 'actor_id' => null]));
        $scene->count();
        $got = array_map(static fn (array $one): ?float => $one['got'], goldenDrift($scene));

        expect($got['tickets.merge_rate'])->toBe(0.0)->and($got['tickets.backlog'])->toBe(5.0)->and($got)->not->toHaveKey('tickets.created');
    });
});

it('sees one wrong row, takes the badge away, puts it right and gives the badge back (NFR-06, FS-01)', function (Closure $spoil, string $family): void {
    GoldenScene::run(function (GoldenScene $scene) use ($spoil, $family): void {
        $state = static fn (): string => app(ReportHealth::class)->now()['state'];
        expect($state())->toBe('unchecked'); // counted, never checked: no badge
        $first = app(Sampler::class)->check(1000, 100_000);
        expect($first['drifted'])->toBe(0, (string) DB::table('report_checks')->value('details'))->and($state())->toBe('verified');

        $spoil();
        $found = app(Sampler::class)->check(1000, 100_000);
        expect($found['drifted'])->toBeGreaterThan(0)->and($found['families'])->toContain($family)->and($state())->toBe('drift')
            ->and(app(ReportHealth::class)->now()['families'])->toBe($found['families']);

        $scene->count();
        expect(app(Sampler::class)->check(1000, 100_000)['drifted'])->toBe(0)->and($state())->toBe('verified')->and(goldenDrift($scene))->toBe([]);
    });
})->with([
    'a value was changed' => [static fn () => DB::table('report_facts')->where('fact', 'ticket.first_reply')->limit(1)->update(['value' => 7, 'row_hash' => 'changed']), 'agent'],
    'a fact is missing' => [static fn () => DB::table('report_facts')->where('fact', 'sms.sent')->limit(1)->delete(), 'sms'],
    'an hour counts too much' => [static fn () => DB::table('reports_aggregates')->where('metric', 'ticket.created')->where('grain', 'hour')->limit(1)->update(['n' => 5, 'total' => 5]), 'customer'],
    'a day is missing' => [static fn () => DB::table('reports_aggregates')->where('metric', 'sla.met')->where('grain', 'day')->limit(1)->delete(), 'sla'],
    'a spread does not fit its count' => [static fn () => DB::table('reports_aggregates')->where('metric', 'ticket.first_reply')->where('grain', 'day')->limit(1)->update(['dist' => '{"1": 1}']), 'agent'],
]);

it('raises the alarm with the exit code of the nightly command, and is silent when all is well', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $id = $scene->tenant->identifier();
        expect(Artisan::call('reports:check', ['--tenant' => $id]))->toBe(0)
            ->and(DB::table('report_checks')->count())->toBe(1);
        DB::table('reports_aggregates')->where('metric', 'ticket.created')->update(['n' => 99, 'total' => 99]);
        expect(Artisan::call('reports:check', ['--tenant' => $id]))->toBe(1)
            ->and(DB::table('report_checks')->orderByDesc('ran_at')->value('drifted'))->toBeGreaterThan(0);
    });
});

it('brings a month that was spoiled on purpose back to the truth (AC-10)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $id = $scene->tenant->identifier();
        Artisan::call('reports:check', ['--tenant' => $id]); // closes the month as well
        DB::table('reports_aggregates')->where('metric', 'ticket.first_reply_bh')->update(['n' => 40, 'total' => 1, 'dist' => '{"1": 40}']);
        DB::table('report_facts')->where('fact', 'ticket.first_reply_bh')->update(['value' => 1]);
        expect(array_keys(goldenDrift($scene)))->toBe(['tickets.frt_bh.median', 'tickets.frt_bh.p90', 'tickets.frt_bh.avg']);

        $months = [$scene->week->world->day(0, ''), $scene->week->world->day(6, '')];
        foreach (array_unique(array_map(static fn (string $day): string => substr($day, 0, 7), $months)) as $month) {
            $begun = microtime(true);
            expect(Artisan::call('reports:rebuild', ['metric' => 'tickets.frt_bh.median', 'range' => $month, '--tenant' => $id]))->toBe(0)
                ->and(microtime(true) - $begun)->toBeLessThan(900); // §12: a month in 15 minutes
        }
        expect(goldenDrift($scene))->toBe([])
            ->and(app(ReportHealth::class)->now()['state'])->toBe('unchecked') // the badge waits for the next check
            ->and(app(Sampler::class)->check(1000, 100_000)['drifted'])->toBe(0);
    });
});

it('takes away a stored month that nothing stands behind (AC-10)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        app(Aggregator::class)->closeMonths();
        $zone = new DateTimeZone($scene->week->world->zone);
        $month = (new DateTimeImmutable($scene->week->world->day(0, ''), $zone))->modify('first day of -2 months')->setTime(0, 0);
        $ghost = ['id' => (string) Str::uuid7(), 'grain' => 'month', 'bucket' => $month->format(DATE_ATOM)] + (array) DB::table('reports_aggregates')->where('metric', 'ticket.created')->where('grain', 'day')->first();
        DB::table('reports_aggregates')->insert($ghost);

        expect(Artisan::call('reports:rebuild', ['metric' => 'tickets.created', 'range' => $month->format('Y-m'), '--tenant' => $scene->tenant->identifier()]))->toBe(0)
            ->and(DB::table('reports_aggregates')->where('id', $ghost['id'])->exists())->toBeFalse()->and(goldenDrift($scene))->toBe([]);
    });
});

it('closes the months only in its turn, so that no late event falls between the day and the month (FR-04, R-02)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $lock = ["hashtextextended('reports:' || ?, 0)", [$scene->tenant->identifier()]];
        $other = DB::connection('pgsql_platform'); // the projector, counting at this moment
        $other->select("SELECT pg_advisory_lock({$lock[0]})", $lock[1]);
        try {
            expect(static fn () => DB::transaction(static function (): void {
                DB::statement("SET LOCAL lock_timeout = '300ms'");
                app(Aggregator::class)->closeMonths();
            }))->toThrow(QueryException::class, 'lock timeout')->and(app(ReportState::class)->get('months'))->toBe([]);
        } finally {
            $other->select("SELECT pg_advisory_unlock({$lock[0]})", $lock[1]);
        }
        app(Aggregator::class)->closeMonths();
        expect(app(ReportState::class)->get('months'))->toHaveKey('closed_until');
    });
});

it('refuses a number or a range it does not know, and touches nothing', function (string $metric, string $range): void {
    GoldenScene::run(function (GoldenScene $scene) use ($metric, $range): void {
        expect(Artisan::call('reports:rebuild', ['metric' => $metric, 'range' => $range, '--tenant' => $scene->tenant->identifier()]))->toBe(2)
            ->and(DB::table('report_touches')->count())->toBe(0);
    });
})->with([['tickets.nothing', '2026-12'], ['live.waiting', '2026-12'], ['tickets.created', '2026-13'], ['tickets.created', 'last week'], ['tickets.created', '2026-12-31..2026-12-01']]);

it('keeps the others counting when one object cannot be counted, and tries it again later (FS-05)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        app(Filler::class)->fill();
        DB::table('report_touches')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $scene->tenant->identifier(), 'source_type' => 'ticket', 'source_id' => 'not-a-uuid']);
        $scene->count();
        $left = DB::table('report_touches')->get(['source_id', 'failures', 'retry_at']);

        expect(goldenDrift($scene))->toBe([])->and($left)->toHaveCount(1)->and($left[0]->source_id)->toBe('not-a-uuid')->and((int) $left[0]->failures)->toBe(1)->and($left[0]->retry_at)->not->toBeNull()
            ->and(app(Touches::class)->ready())->toBe(0);
    }, counted: false);
});
