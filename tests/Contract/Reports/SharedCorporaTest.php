<?php

declare(strict_types=1);

use App\Domain\Reports\Query\MetricQuery;
use App\Domain\Reports\Query\MetricRow;
use App\Domain\Reports\Query\ReportFilters;
use App\Domain\Reports\Sources\EventTime;
use App\Domain\Sms\Reports\SmsFacts;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\GoldenScene;

/*
|--------------------------------------------------------------------------
| Doc 15 AC-01, §21 — the golden files of the other documents, counted by the reports
|--------------------------------------------------------------------------
|
| Doc 06 (ticket lifecycles), Doc 12 (SLA timelines) and Doc 10 (article use) wrote down what must come out before the
| reports existed. Their own code is tested against these files; here the same files go through the counting of Doc 15.
| Nothing is copied from them: every expected number is read from the file, so the two sides cannot drift apart.
|
*/

/** @return array<string, mixed> */
function corpus(string $path): array
{
    return json_decode((string) file_get_contents(base_path('fixtures/'.$path)), true, 64, JSON_THROW_ON_ERROR);
}

/** What the reports say about one department in the golden week. */
function toldOf(GoldenScene $scene, string $department, string $key): MetricRow
{
    return app(MetricQuery::class)->total($key, $scene->range(), ReportFilters::from(['department' => [$department]]), $scene->viewer());
}

/** @param array{timezone: string, weekdays: array<mixed>, holidays: list<array{date: string, recurring: bool}>} $calendar the opening hours of one department, as the file of Doc 12 writes them */
function opens(GoldenScene $scene, string $department, array $calendar): void
{
    $w = $scene->week->world;
    $id = $w->insert('business_calendars', ['name' => 'Corpus hours', 'timezone' => $calendar['timezone'], 'department_id' => $department, 'is_tenant_default' => false, 'weekdays' => $calendar['weekdays'], 'created_at' => '2026-01-01 00:00:00+00']); // before the first timeline: hours count from the day they were set
    foreach ($calendar['holidays'] as $holiday) {
        $w->insert('business_calendar_holidays', ['calendar_id' => $id, 'date' => $holiday['date'], 'name' => '[FIXTURE] holiday', 'recurring_yearly' => $holiday['recurring']]);
    }
}

/**
 * The first $steps steps of a lifecycle file, lived on a Tuesday two hours before noon, in a department of its own.
 *
 * @param  array<string, mixed>  $file
 * @return array{department: string, asked: int, resolvedAfter: int|null} seconds from the opening to the last resolution
 */
function lived(GoldenScene $scene, array $file, int $steps, string $elsewhere): array
{
    $w = $scene->week->world;
    [$department, $queue] = $w->department('Case '.$file['id'].' '.$steps);
    $start = new DateTimeImmutable($w->day(1, '10:00:00'));
    $at = static fn (int $seconds): string => $start->modify("+{$seconds} seconds")->format('Y-m-d H:i:s');
    $ticket = $w->ticket($at(0), $w->chat($w->customer($file['id'].$steps)), ['department_id' => $department, 'queue_id' => $queue]);
    $now = $file['start_status'];
    $seconds = 0;
    $resolvedAfter = null;
    foreach (array_slice($file['steps'], 0, $steps) as $step) {
        $seconds += $step['hold_seconds'];
        $to = $step['to'] ?? $step['op'];
        if ($to === 'resolved') {
            $resolvedAfter = $seconds;
        } elseif ($now === 'resolved' && $to === 'open') {
            $resolvedAfter = null;
        }
        match (true) {
            $to === 'merge_into_fresh_target' => $ticket->mergedInto($at($seconds), $w->ticket($at(0), $w->chat($w->customer('Target')), ['department_id' => $elsewhere])->save()),
            $to === 'resolved' => $ticket->resolved($at($seconds), $scene->week->abeba),
            $to === 'closed' => $ticket->closed($at($seconds)),
            $to === 'spam' => $ticket->spam($at($seconds)),
            $now === 'spam' => $ticket->status($at($seconds), $to)->tell($at($seconds), 'ticket.spam_unmarked', ['restored_status' => $to, 'actor_type' => 'staff', 'actor_id' => null]),
            $now === 'resolved' => $ticket->reopened($at($seconds)),
            default => $ticket->status($at($seconds), $to),
        };
        $now = $to;
    }
    $ticket->save();

    return ['department' => $department, 'asked' => $steps, 'resolvedAfter' => $resolvedAfter];
}

it('counts the ticket lives of Doc 06 as their files say, after every single step (AC-01, H-07, H-08, H-09)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        [$elsewhere] = $scene->week->world->department('Elsewhere');
        $cases = [];
        foreach (glob(base_path('fixtures/tickets/lifecycle/*.json')) ?: [] as $path) {
            $file = corpus('tickets/lifecycle/'.basename($path));
            foreach (range(1, count($file['steps'])) as $steps) {
                $cases[] = [$file, $file['steps'][$steps - 1], lived($scene, $file, $steps, $elsewhere)];
            }
        }
        expect(count($cases))->toBeGreaterThanOrEqual(13);
        $scene->fillAndCount();

        foreach ($cases as [$file, $step, $case]) {
            $name = $file['id'].' after step '.$case['asked'];
            $say = static fn (string $key): MetricRow => toldOf($scene, $case['department'], $key);
            $excluded = $step['expect_after']['metrics_excluded'] ?? false;

            // AC-06: spam is in no number, and everything is back after the unmark.
            expect($say('tickets.created')->value)->toBe($excluded ? 0.0 : 1.0, $name)
                ->and($say('tickets.backlog')->value ?? 0.0)->toBe(in_array($step['to'] ?? 'closed', ['spam', 'resolved', 'closed'], true) ? 0.0 : 1.0, $name);

            // FR-24: resolved_at is the last resolution, and there is none while the ticket is open again.
            $resolution = $say('tickets.resolution_time.median');
            expect($resolution->value)->toBe($case['resolvedAfter'] === null ? null : (float) $case['resolvedAfter'], $name);
            if (isset($step['expect_after']['resolved_at'])) {
                expect($resolution->value !== null)->toBe($step['expect_after']['resolved_at'] === 'set', $name);
            }
            if ($case['asked'] < count($file['steps'])) {
                continue;
            }

            // The end of the story, against the block `expect` of the file.
            $expect = $file['expect'];
            expect($say('tickets.closed')->value)->toBe((float) ($expect['events']['ticket.closed'] ?? ($expect['closed_at'] === 'set' ? 1 : 0)), $name.': closed')
                ->and($say('tickets.merge_rate')->of)->toBe((float) ($expect['events']['ticket.merged'] ?? 0), $name.': merged')
                ->and($resolution->value !== null)->toBe($expect['resolved_at'] === 'set', $name.': resolved_at');
            if ($expect['resolved_at'] === 'set' && $file['id'] === 'ss01-deposit-dispute') {
                // No pause between the two parties: what staff and customer held it adds up to the resolution time.
                expect($resolution->value)->toBe((float) ($expect['waiting_staff_seconds'] + $expect['waiting_customer_seconds']), $name);
            }
        }
    }, counted: false, lived: false);
});

it('says the same about the Doc 06 deposit dispute on the page, on a dashboard, in the file and in the API (AC-01, SS-01)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        Storage::fake('media');
        config(['media.disk' => 'media']);
        $file = corpus('tickets/lifecycle/ss01-deposit-dispute.json');
        $case = lived($scene, $file, count($file['steps']), '');
        $scene->fillAndCount();
        $w = $scene->week->world;
        $ask = ['preset' => 'custom', 'from' => $w->day(0, ''), 'to' => $w->day(6, ''), 'compare' => 'none', 'filters' => ['department' => [$case['department']]]];
        $right = ['tickets.created' => 1, 'tickets.resolved' => 1, 'tickets.closed' => 1, 'tickets.resolution_time.median' => $file['expect']['waiting_staff_seconds'] + $file['expect']['waiting_customer_seconds']];
        $key = $scene->apiKey();
        $total = static fn (array $panels, string $metric): mixed => collect($panels)->flatMap(static fn (array $panel): array => $panel['metrics'] ?? [])->firstWhere('key', $metric)['total']['value'] ?? null;

        $page = [];
        foreach (['agent', 'customer'] as $family) {
            $page = [...$page, ...array_values(test()->actingAs($scene->boss, 'staff')->getJson('https://localhost/reports/'.$family.'/panels?'.http_build_query($ask))->assertOk()->json('panels'))];
        }
        $board = test()->postJson('https://localhost/reports/dashboards', ['name' => 'Golden dispute', 'ask' => $ask, 'widgets' => [['id' => 'w', 'x' => 0, 'y' => 0, 'w' => 6, 'h' => 5, 'spec' => ['type' => 'kpi_card', 'metrics' => array_keys($right)]]]])->assertCreated()->json('id');
        $shown = test()->getJson('https://localhost/reports/dashboards/'.$board.'/panels?'.http_build_query($ask))->assertOk()->json('panels');
        $exported = $scene->fileOf(['kind' => 'dashboard', 'key' => $board], $ask);

        foreach ($right as $metric => $value) {
            // The pages draw the opening-hours form of a duration; this company has no opening hours, so both forms are equal.
            $drawn = str_replace('resolution_time.', 'resolution_time_bh.', $metric);
            if ($metric !== 'tickets.resolved') { // on no page by itself
                expect($total($page, $drawn))->toEqual($value, "page {$drawn}");
            }
            expect($total($shown, $metric))->toEqual($value, "dashboard {$metric}")
                ->and($exported[$metric] ?? null)->toBe((string) $value, "file {$metric}")
                ->and($total([$scene->api($key, $metric, $ask)->assertOk()->json()], $metric))->toEqual($value, "api {$metric}");
        }
    }, counted: false, lived: false);
});

it('measures business hours on the calendars of Doc 12 as its timelines say (AC-01, H-22)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $file = corpus('sla/golden-timelines.json');
        $w = $scene->week->world;
        $departments = [];
        foreach ($file['calendars'] as $name => $calendar) {
            [$departments[$name]] = $w->department($name);
            opens($scene, $departments[$name], $calendar);
        }
        $scene->fillAndCount(); // the reports keep their own copy of every calendar
        $time = app(EventTime::class);
        $us = static fn (string $instant): int => (int) (new DateTimeImmutable($instant))->format('Uu');
        $asked = 0;
        foreach ($file['timelines'] as $line) {
            if ($line['calendar'] === null) {
                continue; // the clock without hours has its own test below
            }
            foreach ($line['probes'] as $probe) {
                expect($time->businessSeconds($departments[$line['calendar']], $us($line['clock_start']), $us($probe['at']))['seconds'])->toBe($probe['expected_elapsed_s'], $line['name'].' at '.$probe['at']);
                $asked++;
            }
            if ($line['expected_breach_at'] !== null) { // the moment at which the whole time is used up
                expect($time->businessSeconds($departments[$line['calendar']], $us($line['clock_start']), $us($line['expected_breach_at']))['seconds'])->toBe($line['target_s'], $line['name']);
            }
        }
        expect($asked)->toBeGreaterThanOrEqual(6);
    }, counted: false, lived: false);
});

it('gives the SLA report the times of the Doc 12 timelines, and a clock held for two reasons stands still once (AC-01, EC-04, H-22)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $file = corpus('sla/golden-timelines.json');
        $lines = array_column($file['timelines'], null, 'name');
        $w = $scene->week->world;
        $policy = $w->insert('sla_policies', ['name' => 'Corpus', 'position' => 1, 'clock_mode' => 'calendar']);
        // The files name days in September; the same Tuesday of the golden week keeps the test inside the history for ever.
        $days = intdiv((new DateTimeImmutable($w->day(1, ''), new DateTimeZone('UTC')))->getTimestamp() - (new DateTimeImmutable('2026-09-01T00:00:00Z'))->getTimestamp(), 86_400);
        $moved = static fn (string $instant): string => (new DateTimeImmutable($instant))->modify("{$days} days")->setTimezone(new DateTimeZone($w->zone))->format('Y-m-d H:i:s');
        $seconds = static fn (string $from, string $to): float => (float) ((new DateTimeImmutable($to))->getTimestamp() - (new DateTimeImmutable($from))->getTimestamp());

        // Opened on Tuesday at closing time, answered on Wednesday after 20 minutes of opening hours.
        $night = $lines['us02-first-response-overnight'];
        [$weekdays] = $w->department('Weekdays');
        opens($scene, $weekdays, ['holidays' => []] + $file['calendars'][$night['calendar']]);
        $answered = $night['probes'][1];
        $w->ticket($moved($night['clock_start']), $w->chat($w->customer('Night')), ['department_id' => $weekdays])->reply($moved($answered['at']), $scene->week->abeba)->save();
        // The same promise, not kept.
        [$late] = $w->department('Late');
        $w->ticket($moved($night['clock_start']), $w->chat($w->customer('Late')), ['department_id' => $late])
            ->sla($policy, 'Corpus', 'first_response', $moved($night['clock_start']), $night['target_s'], breached: $moved($night['expected_breach_at']), warned: $moved($night['expected_warning_at']))->save();
        // Held for two reasons at once.
        $both = $lines['pause-union-ec04'];
        $probe = $both['probes'][0];
        [$held] = $w->department('Held');
        $w->ticket($moved($both['clock_start']), $w->chat($w->customer('Held')), ['department_id' => $held])
            ->sla($policy, 'Corpus', 'resolution', $moved($both['clock_start']), $both['target_s'], met: $moved($probe['at']),
                pauses: array_map(static fn (array $pause, string $why): array => [$moved($pause['from']), $moved($pause['until']), $why], $both['pauses'], ['pending_customer', 'channel_unreachable']))->save();
        $scene->fillAndCount();

        expect(toldOf($scene, $weekdays, 'tickets.frt_bh.median')->value)->toBe((float) $answered['expected_elapsed_s'])
            ->and(toldOf($scene, $weekdays, 'tickets.frt.median')->value)->toBe($seconds($night['clock_start'], $answered['at']))
            ->and(toldOf($scene, $late, 'sla.time_to_breach.median')->value)->toBe($seconds($night['clock_start'], $night['expected_breach_at']))
            ->and(toldOf($scene, $late, 'sla.save_rate')->value)->toBe(0.0);

        $whole = $seconds($both['clock_start'], $probe['at']);
        $stood = $whole - $probe['expected_elapsed_s']; // what Doc 12 does not count as running
        $share = toldOf($scene, $held, 'sla.pause_share');
        expect($share->of)->toBe($stood)->and($share->per)->toBe($whole)
            ->and(toldOf($scene, $held, 'sla.pause_time')->value)->toBe($stood, 'the reasons add up to the time the clock stood still');
    }, counted: false, lived: false);
});

it('counts article use as the shared file of Doc 10 says, and deflection as the formula over it (AC-01, H-17, Doc 10 AC-08)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $file = corpus('kb/analytics/doc15-stats.json');
        $w = $scene->week->world;
        $category = $w->insert('kb_categories', ['depth' => 1, 'name' => ['en' => 'Corpus'], 'slug' => 'corpus-'.Str::lower(Str::random(6))]);
        $article = $w->insert('kb_articles', ['category_id' => $category, 'source_language' => 'en', 'created_by' => $scene->week->abeba]);
        $variant = $w->insert('kb_article_variants', ['article_id' => $article, 'language' => 'en', 'title' => '[FIXTURE] Corpus', 'slug' => 'corpus-'.Str::lower(Str::random(6))]);
        $ids = ['article_id' => $article, 'variant_id' => $variant, 'version_id' => $variant];
        $judged = 0;
        foreach ($file['events'] as $event) {
            $chat = $event['conversation'] === null ? null : $w->chat($w->customer($event['conversation']), 'webchat', (string) Str::uuid7());
            $w->event($w->day(1, '10:00:00'), $event['name'], $ids + ['conversation_id' => $chat] + (isset($event['surface']) ? ['surface' => $event['surface'], 'language' => 'en'] : ['agent_id' => $scene->week->abeba]));
            if (($event['ticket_within_24h'] ?? false) === true) {
                $w->ticket($w->day(1, '20:00:00'), (string) $chat)->save();
            }
            $judged += $chat !== null && isset($event['ticket_within_24h']) ? 1 : 0;
        }
        $votes = [];
        foreach ($file['feedback'] as $vote) { // one row per visitor, the latest vote stands (EC-10)
            $votes[$vote['visitor']] = $vote['score'];
        }
        foreach ($votes as $visitor => $score) {
            $w->insert('kb_feedback', ['article_id' => $article, 'variant_id' => $variant, 'source' => 'widget', 'visitor_hash' => 'corpus-'.$visitor, 'score' => $score, 'created_at' => $w->at($w->day(1, '11:00:00')), 'updated_at' => $w->at($w->day(1, '11:00:00'))]);
        }
        $scene->fillAndCount();

        $query = app(MetricQuery::class);
        $of = ReportFilters::from(['article' => [$article]]);
        $say = static fn (string $key): MetricRow => $query->total($key, $scene->range(), $of, $scene->viewer());
        $surfaces = [];
        foreach ($query->breakdown('kb.views', $scene->range(), ['surface'], $of, $scene->viewer()) as $row) {
            $surfaces[(string) $row->group['surface']] = (int) $row->value;
        }
        $expected = $file['expected'];
        foreach ($expected['views'] as $surface => $views) {
            expect($surfaces[$surface] ?? 0)->toBe($views, $surface);
        }
        expect($say('kb.inserts')->value)->toBe((float) $expected['inserts'])
            ->and($say('kb.deflected')->value)->toBe((float) $expected['deflection_candidates'])
            ->and($say('kb.deflection_rate')->value)->toBe($expected['deflection_candidates'] / $judged * 100)
            ->and($say('kb.deflection_rate')->per)->toBe((float) $judged)
            ->and($say('kb.helpful_rate')->value)->toBe((float) $expected['feedback']['helpful_pct'])
            ->and($say('kb.helpful_rate')->of)->toBe((float) $expected['feedback']['up'])
            ->and($say('kb.helpful_rate')->per)->toBe((float) ($expected['feedback']['up'] + $expected['feedback']['down']));
    }, counted: false, lived: false);
});

it('calls a shown wait true only when it was true: in time for the short ones, really more than an hour for "over an hour" (B5-K10, H-21)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $w = $scene->week->world;
        $told = [['short', 7], ['short', 9], ['medium', 34], ['medium', 36], ['long', 45], ['long', 59], ['long', 61], ['long', 120]];
        $widget = (string) Str::uuid7();
        [$department, $queue] = $w->department('Promises');
        foreach ($told as $i => [$band, $minutes]) {
            $opened = new DateTimeImmutable($w->day(1, '08:00:00'));
            $ticket = $w->ticket($opened->format('Y-m-d H:i:s'), $w->chat($w->customer('Promise '.$i), 'webchat', $widget), ['department_id' => $department])
                ->waits($opened->format('Y-m-d H:i:s'), $queue)->assigned($opened->modify("+{$minutes} minutes")->format('Y-m-d H:i:s'), $scene->week->abeba)->save();
            $w->insert('report_wait_estimates', ['ticket_id' => $ticket->id, 'queue_id' => $queue, 'band' => $band, 'shown_at' => $w->when($ticket->id, 'ticket.waiting')]);
        }
        $scene->fillAndCount();

        $rows = [];
        foreach (app(MetricQuery::class)->breakdown('livechat.wait_kept', $scene->range(), ['band'], ReportFilters::none(), $scene->viewer()) as $row) {
            $rows[(string) $row->group['band']] = [$row->of, $row->per];
        }
        ksort($rows);
        expect($rows)->toBe(['long' => [2.0, 4.0], 'medium' => [1.0, 2.0], 'short' => [1.0, 2.0]]);
    }, counted: false, lived: false);
});

it('counts the SMS of a company as the feed of Doc 14 does (H-26)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $query = app(MetricQuery::class);
        $feed = app(SmsFacts::class)->summary();
        foreach (['sent', 'delivered', 'undelivered', 'expired', 'failed'] as $word) {
            expect($query->total('sms.'.$word, $scene->range(), ReportFilters::none(), $scene->viewer())->value)->toBe((float) $feed[$word], $word);
        }
        expect($feed['per_gateway'])->toHaveCount(1);
        foreach ($feed['per_gateway'] as $gateway) {
            $own = ReportFilters::from(['gateway' => [$gateway['gateway_id']]]);
            expect($query->total('sms.sent', $scene->range(), $own, $scene->viewer())->value)->toBe((float) $gateway['sent'])
                ->and($query->total('sms.cost', $scene->range(), $own, $scene->viewer())->value)->toEqualWithDelta((float) $gateway['spend'], 0.0001);
        }
    });
});
