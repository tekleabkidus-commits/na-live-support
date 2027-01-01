<?php

declare(strict_types=1);

use App\Domain\Reports\Pages\ReportBook;
use App\Domain\Reports\Query\ReportAsk;
use App\Domain\Reports\Registry\FactCatalog;
use App\Domain\Reports\Registry\Metric;
use App\Domain\Reports\Registry\MetricRegistry;
use App\Domain\Reports\Sources\EventTime;
use App\Domain\Reports\Sources\TicketTimeline;
use App\Domain\Reports\Store\Aggregator;
use App\Domain\Reports\Store\Touches;
use App\Jobs\Reports\ProjectReports;
use App\Jobs\Reports\ReportTouchConsumer;
use App\Support\Cache\TenantCache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ReportVolume;

/*
 | Doc 15 NFR-01, NFR-03, NFR-04: what a manager waits for, in a company with thirteen months behind it.
 |
 | Every number of a page is asked for through its door, one after another; a browser asks for several at once, so it is
 | never slower than this. What is played: the queue (its waiting time is added as the job's own delay) and the outbox relay,
 | whose lag has its own budget (Doc 01). NOT proven here: many readers at the same time, and the production machine (Doc 19, L2).
 |
 | REPORT_VOLUME=60 builds a company of 60 tickets a day (24,000 tickets, 710,000 counted things); the default keeps CI short.
 */

/** @param list<float> $times @return array{p50: float, p99: float, max: float} `p99` holds the percentile the requirement names */
function reportPercentile(array $times, float $share): array
{
    sort($times);
    $at = static fn (float $part): float => $times[max(0, (int) ceil(count($times) * $part) - 1)];

    return ['p50' => $at(0.5), 'p99' => $at($share), 'max' => $times[count($times) - 1]];
}

/** @param array<string, mixed> $ask @return array{float, mixed, list<string>} milliseconds, the answer, the statements */
function reportKnock(ReportVolume $volume, string $path, array $ask): array
{
    DB::enableQueryLog();
    DB::flushQueryLog();
    $began = hrtime(true);
    $answer = test()->actingAs($volume->boss, 'staff')->getJson('https://localhost/reports/'.$path.'?'.http_build_query($ask))->assertOk();
    $took = (hrtime(true) - $began) / 1e6;
    $log = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();

    return [$took, $answer->json(), $log];
}

test('NFR-01, NFR-04: a whole report page ≤ 1.5 s p75 and the first page of a list ≤ 800 ms p95, over thirteen months, with no number read from events or records', function (): void {
    ReportVolume::run((int) (getenv('REPORT_VOLUME') ?: 15), function (ReportVolume $volume): void {
        $month = now()->subMonthsNoOverflow(2)->startOfMonth();
        foreach (['ticket.first_reply', 'ticket.open', 'sla.met'] as $fact) { // the rows that are read here are the rows production writes
            expect($volume->sameAsProduction($fact, $month->format('Y-m-d 00:00:00P'), $month->addDays(20)->format('Y-m-d 00:00:00P')))->toBeTrue();
        }

        $thirteen = ['preset' => 'custom', 'from' => now()->subDays(394)->format('Y-m-d'), 'to' => now()->format('Y-m-d')];
        $pages = [];
        foreach (['30 days' => ['preset' => 'last_30_days'], '13 months' => $thirteen] as $name => $ask) {
            foreach (array_diff(ReportBook::families(), ['platform']) as $family) {
                foreach ([0, 1, 2] as $round) {
                    [$took, $answer, $log] = reportKnock($volume, $family.'/panels', $ask + ['compare' => 'previous']);
                    if ($round > 0) { // warm
                        $pages[$name][] = $pages['all'][] = $took;
                    }
                }
                expect(array_diff(array_unique(array_column($answer['panels'], 'state')), ['ok', 'empty']))->toBe([])
                    ->and(preg_grep('/\b(from|join)\s+"?(events|messages|tickets|conversations|report_facts|sms_messages|ai_decisions|surveys|sla_instances|sla_instance_stages)\b/i', $log))->toBe([]);
            }
            expect($answer['grain'])->toBe($name === '30 days' ? 'day' : 'month');
        }
        foreach ($pages as $name => $times) {
            $stats = reportPercentile($times, 0.75);
            reportBudget("report page, {$name}, p75 (NFR-01)", 1_500.0, $stats);
            assertBudget("report page, {$name}, p75 (NFR-01)", $stats, 1_500.0);
        }

        $lists = [];
        $facts = app(FactCatalog::class);
        foreach (app(MetricRegistry::class)->working() as $metric) {
            if ($metric->live() || $metric->family === 'platform' || $facts->listOf($metric->of->fact) === 'none') {
                continue;
            }
            foreach ($metric->per === null || in_array($metric->kind, Metric::ONE_LIST, true) ? ['value'] : ['of', 'per'] as $side) {
                foreach ([[], ['filters' => ['queue' => [$volume->busiest], 'agent' => [$volume->agents[3]]]]] as $filters) {
                    if ($filters !== [] && array_diff(['queue', 'agent'], $metric->dimensions) !== []) {
                        continue;
                    }
                    $lists[$metric->key.' '.$side.($filters === [] ? '' : ' filtered')] = reportKnock($volume, 'data/list', ['metric' => $metric->key, 'side' => $side] + $thirteen + $filters)[0];
                }
            }
        }
        $stats = reportPercentile(array_values($lists), 0.95);
        arsort($lists);
        fwrite(STDERR, '  [slowest lists] '.implode(' · ', array_map(static fn (string $name, float $ms): string => sprintf('%s %.0f ms', $name, $ms), array_keys(array_slice($lists, 0, 4)), array_slice($lists, 0, 4)))."\n");
        reportBudget('list behind a number, p95 (NFR-04)', 800.0, $stats);
        assertBudget('list behind a number, p95 (NFR-04)', $stats, 800.0);
    });
});

test('NFR-03: an event is in the numbers ≤ 60 s later (p95), on a busy evening and with thirteen months behind it', function (): void {
    ReportVolume::run((int) (getenv('REPORT_VOLUME') ?: 15), function (ReportVolume $volume): void {
        $world = $volume->world;
        $now = static fn (): float => hrtime(true) / 1e6;
        $local = static fn (int $minutes): string => (new DateTimeImmutable("-{$minutes} minutes", new DateTimeZone($world->zone)))->format('Y-m-d H:i:s');
        $ask = ReportAsk::from(['preset' => 'last_7_days']);
        $count = static fn (): int => (int) DB::scalar("SELECT count(DISTINCT source_id) FROM report_facts WHERE fact = 'ticket.resolved' AND row_hash <> 'volume'");
        bindTenant($volume->tenant);
        app(TenantCache::class)->forget('reports:projection-planned');

        /** @var list<float> $open when each event was heard that is in no number yet */
        $open = $lags = $runs = [];
        $events = $tickets = $jobs = 0;
        $end = $now() + 30_000;
        while ($now() < $end || $open !== []) {
            bindTenant($volume->tenant);
            if ($now() < $end) { // about ten thousand tickets an hour, each with its whole life
                $chat = $world->chat($world->customer('busy-'.$tickets));
                $ticket = $world->ticket($local(20), $chat, ['queue_id' => $volume->busiest]);
                $agent = $volume->agents[$tickets++ % ReportVolume::PEOPLE];
                $world->message($local(20), $chat, 'customer');
                $ticket->waits($local(20), $volume->busiest)->assigned($local(15), $agent)->reply($local(14), $agent)->resolved($local(5), $agent);
                $ticket->save();
                foreach (DB::connection('pgsql_platform')->select("SELECT id FROM events WHERE tenant_id = ? AND occurred_at > clock_timestamp() - interval '1 hour' AND (payload->>'ticket_id' = ? OR payload->>'conversation_id' = ?)", [$volume->tenant->identifier(), $ticket->id, $chat]) as $event) {
                    app()->call([new ReportTouchConsumer($event->id), 'handle']);
                    $open[] = $now();
                    $events++;
                }
            }
            if (($more = Queue::pushed(ProjectReports::class)->count()) > $jobs) {
                $runs[] = $now() + 5_000;
                $jobs = $more;
            }
            if ($runs !== [] && $now() >= $runs[0]) {
                array_shift($runs);
                $mine = count($open);
                app()->call([new ProjectReports, 'handle']);
                for ($i = 0; $i < $mine; $i++) {
                    $lags[] = $now() - array_shift($open);
                }
            }
            usleep(5_000);
        }
        expect(app(Touches::class)->ready())->toBe(0)->and($count())->toBe($tickets)->and($tickets)->toBeGreaterThan(20)
            ->and($ask->range->calendarDays())->toBe(7);

        // What keeps it so when the history grows is that neither step reads all of it. Plans say that, a clock in a small database does not.
        $plan = static function (string $of, Closure $work): string {
            DB::enableQueryLog();
            DB::flushQueryLog();
            DB::transaction(static fn () => $work());
            $log = DB::getQueryLog();
            DB::disableQueryLog();
            $one = array_values(array_filter($log, static fn (array $one): bool => str_contains($one['query'], $of)))[0];

            return implode("\n", array_column(DB::select('EXPLAIN '.(str_starts_with(ltrim($one['query']), 'SELECT') ? '(ANALYZE) ' : '').$one['query'], $one['bindings']), 'QUERY PLAN'));
        };
        $last = (string) DB::scalar("SELECT source_id FROM report_facts WHERE fact = 'ticket.resolved' AND row_hash <> 'volume' ORDER BY occurred_at DESC LIMIT 1");
        $timeline = $plan('FROM events', static fn () => TicketTimeline::load($last, app(EventTime::class)));
        preg_match_all('/Rows Removed by Filter: (\d+)/', $timeline, $removed);
        expect(array_sum(array_map(intval(...), $removed[1])))->toBeLessThan(DB::table('events')->count() / 10);
        $bucket = (string) DB::scalar("SELECT max(bucket)::text FROM report_facts WHERE fact = 'ticket.resolved'");
        expect($plan("'day', s.into_bucket", static fn () => app(Aggregator::class)->refresh([['fact' => 'ticket.resolved', 'bucket' => $bucket]])))->not->toContain('Seq Scan on reports_aggregates');

        $stats = reportPercentile($lags, 0.95);
        fwrite(STDERR, sprintf("  [projection] %d events of %d tickets in 30 s, %d runs\n", $events, $tickets, $jobs));
        reportBudget('event to number, p95 (NFR-03)', 60_000.0, $stats);
        assertBudget('event to number, p95 (NFR-03)', $stats, 60_000.0);
    });
});
