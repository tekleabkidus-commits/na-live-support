<?php

declare(strict_types=1);

use App\Domain\Reports\Exports\ExportMaker;
use App\Domain\Reports\Exports\ExportStore;
use App\Domain\Reports\Registry\Measure;
use App\Domain\Reports\Registry\Metric;
use App\Domain\Reports\Registry\MetricRegistry;
use App\Domain\Reports\Schedules\Cadence;
use App\Domain\Reports\Schedules\ScheduleRunner;
use App\Domain\Reports\Schedules\ScheduleStore;
use App\Mail\WrittenMail;
use App\Models\User;
use App\Support\Settings\SettingsRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ExportScene;

/*
 | Doc 15 FR-17, T-05, SEC-03, EC-06, FS-04, H-28, H-29; design B5-I07 … I11: a standing order runs on the wall clock of the
 | company, under the owner's frozen eyes, and stops rather than guesses. No due time disappears without a word.
 */

beforeEach(fn () => Mail::fake());

function scheduleDoor(ExportScene $scene, User $user, string $method, string $path, array $body = []): TestResponse
{
    $answer = test()->actingAs($user, 'staff')->json($method, 'https://localhost/reports/'.$path, $body);
    bindTenant($scene->tenant);

    return $answer;
}

/**
 * @param  array<string, mixed>  $more
 * @return array<string, mixed>
 */
function scheduleBody(array $more = []): array
{
    return $more + ['name' => 'Weekly Payments SLA', 'target' => ['kind' => 'report', 'key' => 'agent'], 'ask' => ['preset' => 'last_7_days'], 'format' => 'csv', 'cadence' => 'daily', 'time' => '08:00', 'recipients' => ['users' => [], 'roles' => []]];
}

/** @param array<string, mixed> $more */
function makeSchedule(ExportScene $scene, User $owner, array $more = []): string
{
    return scheduleDoor($scene, $owner, 'POST', 'schedules', scheduleBody($more + ['recipients' => ['users' => [$owner->identifier()], 'roles' => []]]))->assertCreated()->json('id');
}

/** As if the clock had moved on: the next due time lies so long ago. */
function fallsDue(string $id, string $ago = '1 minute'): string
{
    DB::table('report_schedules')->where('id', $id)->update(['next_run_at' => DB::raw("date_trunc('minute', clock_timestamp()) - interval '{$ago}'")]);

    return (string) DB::table('report_schedules')->where('id', $id)->value(DB::raw('next_run_at::text'));
}

/** @return list<array{0: string, 1: ?string}> outcome and reason, oldest first */
function deliveries(string $id): array
{
    return DB::table('report_deliveries')->where('schedule_id', $id)->orderBy('due_at')->get(['outcome', 'reason'])->map(static fn ($row): array => [$row->outcome, $row->reason])->all();
}

function runAndMake(string $scheduleId): void
{
    app(ScheduleRunner::class)->run();
    foreach (DB::table('report_exports')->where('schedule_id', $scheduleId)->where('state', 'queued')->pluck('id') as $export) {
        app(ExportMaker::class)->run($export);
    }
}

test('due times follow the wall clock: over both clock changes, on weekdays, and on the last day of a short month', function (string $zone, string $kind, string $time, ?int $day, string $after, array $due): void {
    $zone = new DateTimeZone($zone);
    $cadence = new Cadence($kind, $time, $day);
    $at = new DateTimeImmutable($after, $zone);
    $found = [];
    foreach ($due as $_) {
        $at = $cadence->after($at, $zone);
        $found[] = $at->format('Y-m-d H:i P');
    }
    expect($found)->toBe($due);
})->with([
    'Addis Ababa has no clock change' => ['Africa/Addis_Ababa', 'daily', '08:00', null, '2027-01-01 08:00', ['2027-01-02 08:00 +03:00', '2027-01-03 08:00 +03:00']],
    'the clock goes forward: 08:00 stays 08:00' => ['Europe/Berlin', 'daily', '08:00', null, '2027-03-27 09:00', ['2027-03-28 08:00 +02:00', '2027-03-29 08:00 +02:00']],
    '02:30 does not exist: an hour later, once' => ['Europe/Berlin', 'daily', '02:30', null, '2027-03-27 09:00', ['2027-03-28 03:30 +02:00', '2027-03-29 02:30 +02:00']],
    '02:30 comes twice: the first one, once' => ['Europe/Berlin', 'daily', '02:30', null, '2027-10-30 09:00', ['2027-10-31 02:30 +02:00', '2027-11-01 02:30 +01:00']],
    'every Monday' => ['Africa/Addis_Ababa', 'weekly', '08:00', 1, '2027-01-04 08:00', ['2027-01-11 08:00 +03:00', '2027-01-18 08:00 +03:00']],
    'the 31st' => ['Africa/Addis_Ababa', 'monthly', '08:00', 31, '2027-01-31 07:59', ['2027-01-31 08:00 +03:00', '2027-02-28 08:00 +03:00', '2027-03-31 08:00 +03:00', '2027-04-30 08:00 +03:00']],
    'the 30th in a leap year' => ['Africa/Addis_Ababa', 'monthly', '08:00', 30, '2028-02-01 00:00', ['2028-02-29 08:00 +03:00', '2028-03-30 08:00 +03:00']],
]);

test('nothing but a real cadence can be made', function (string $kind, string $time, ?int $day): void {
    expect(fn () => new Cadence($kind, $time, $day))->toThrow(InvalidArgumentException::class);
})->with([['hourly', '08:00', null], ['daily', '24:00', null], ['daily', '8:00', null], ['daily', '08:00', 1], ['weekly', '08:00', 8], ['weekly', '08:00', null], ['monthly', '08:00', 32], ['monthly', '08:00', 0]]);

test('a schedule is saved with the owner’s eyes of that moment, audited, and says when it runs next (B5-I07 … I09)', function (): void {
    ExportScene::run(function (ExportScene $scene): void {
        $lead = ExportScene::person('Solomon Tadesse', ['reports.view'], 'Own');
        $role = (string) DB::table('users')->where('id', $scene->boss->identifier())->value('role_id');
        $id = makeSchedule($scene, $scene->boss, ['cadence' => 'weekly', 'day' => 1, 'ask' => ['preset' => 'last_week', 'filters' => ['queue' => [$scene->paymentsQueue]]], 'recipients' => ['users' => [$lead->identifier(), '0198a000-0000-7000-8000-000000000000', 'x'], 'roles' => [$role]]]);

        [$audit] = ExportScene::audits('report.schedule.created');
        expect($audit)->toMatchArray(['name' => 'Weekly Payments SLA', 'target' => 'report:agent', 'format' => 'csv', 'cadence' => 'weekly', 'run_time' => '08:00', 'run_day' => 1, 'recipients' => ['users' => [$lead->identifier()], 'roles' => [$role]]])
            ->and($audit['scope']['scope'])->toBe('All')->and($audit['scope']['people'])->toBeTrue()->and($audit['filters']['ask'])->toEqual(['preset' => 'last_week', 'compare' => 'none', 'filters' => ['queue' => [$scene->paymentsQueue]]]);
        $next = app(ScheduleStore::class)->find($id)->next->setTimezone(new DateTimeZone('Africa/Addis_Ababa'));
        expect($next->format('N H:i'))->toBe('1 08:00')->and($next > new DateTimeImmutable)->toBeTrue();

        $shown = scheduleDoor($scene, $scene->boss, 'GET', 'schedules/list')->json('schedules.0');
        expect($shown['when'])->toBe('every Monday at 08:00 EAT')->and($shown['recipients_text'])->toBe('2 recipients')->and($shown['next_at'])->toEndWith('T08:00:00+03:00')->and($shown['mine'])->toBeTrue()->and($shown['scope'])->toBe('all departments, individual agent figures included')->and($shown['what'])->toBe('Agent report · Payments · Last week');

        // The editor says who normally sees less.
        $people = collect(scheduleDoor($scene, $scene->boss, 'GET', 'schedules/people?q=')->json('choices'));
        expect($people->firstWhere('id', $lead->identifier()))->toMatchArray(['may' => true, 'sees' => 'own work only'])->and($people->firstWhere('name', 'ሃና ግርማ')['may'])->toBeFalse()->and($people->firstWhere('id', $role)['kind'])->toBe('role');
    });
});

test('what cannot be a schedule is refused with the field it is about', function (array $change, string $field): void {
    ExportScene::run(function (ExportScene $scene) use ($change, $field): void {
        $body = scheduleBody($change + ['recipients' => ['users' => [$scene->boss->identifier()], 'roles' => []]]);
        $answer = scheduleDoor($scene, $scene->boss, 'POST', 'schedules', $body)->assertStatus(422);
        expect($answer->json('field'))->toBe($field)->and($answer->json('detail'))->not->toContain('reports_exports')->and(DB::table('report_schedules')->count())->toBe(0);
    });
})->with([
    [['name' => ' '], 'name'], [['target' => ['kind' => 'list', 'key' => 'agent.handled']], 'target'], [['target' => ['kind' => 'dashboard', 'key' => '0198a000-0000-7000-8000-000000000000']], 'target'],
    [['cadence' => 'hourly'], 'cadence'], [['time' => '25:00'], 'time'], [['cadence' => 'weekly', 'day' => 9], 'day'], [['format' => 'docx'], 'format'], [['ask' => ['preset' => 'ever']], 'ask'], [['recipients' => ['users' => ['somebody@else.example'], 'roles' => []]], 'recipients'],
]);

test('a due schedule becomes one export and one delivery: bell and email with a link, no number, and an audit entry (FR-17, H-28, H-29)', function (): void {
    ExportScene::run(function (ExportScene $scene): void {
        $reader = ExportScene::person('Solomon Tadesse', ['reports.view'], 'Own');
        $off = ExportScene::person('Left Yesterday', ['reports.view']);
        $off->forceFill(['disabled_at' => now()])->save();
        $id = makeSchedule($scene, $scene->boss, ['ask' => ['preset' => 'custom', 'from' => $scene->world->day(0, ''), 'to' => $scene->world->day(6, '')], 'recipients' => ['users' => [$reader->identifier(), $off->identifier(), $scene->hana->identifier()], 'roles' => []]]);
        $due = fallsDue($id);
        expect(app(ScheduleRunner::class)->run())->toBe(['started' => 1, 'paused' => 0, 'missed' => 0])->and(app(ScheduleRunner::class)->run()['started'])->toBe(0);

        $export = app(ExportStore::class)->find((string) DB::table('report_exports')->where('schedule_id', $id)->value('id'));
        expect(ExportScene::audits('report.export.requested')[0]['schedule_id'])->toBe($id)->and((new DateTimeImmutable($export->params['now']))->getTimestamp())->toBe((new DateTimeImmutable($due))->getTimestamp());
        $done = $scene->finish($export->id);
        expect($done->state)->toBe('done')->and($scene->bytes($done))->toContain('ሃና ግርማ'); // the owner's eyes, not the reader's

        $row = DB::table('report_deliveries')->where('schedule_id', $id)->sole();
        $to = json_decode($row->recipients, true);
        expect($row->outcome)->toBe('delivered')->and($row->export_id)->toBe($export->id)->and(array_map(static fn (array $one): array => [$one['name'], $one['state'], $one['reason'] ?? null], $to))
            ->toEqualCanonicalizing([['Solomon Tadesse', 'sent', null], ['Left Yesterday', 'left_out', 'off'], ['ሃና ግርማ', 'left_out', 'no_reports']]);
        expect(ExportScene::bells('notify.reports.delivered'))->toBe([$reader->identifier()]);
        [$audit] = ExportScene::audits('report.delivery.sent');
        expect($audit['recipients'])->toBe([$reader->identifier()])->and($audit['left_out'])->toHaveCount(2)->and($audit['params'])->toEqual($export->params);

        ExportScene::handsOver();
        Mail::assertQueued(WrittenMail::class, 1);
        Mail::assertQueued(WrittenMail::class, function (WrittenMail $mail) use ($reader, $export): bool {
            $html = $mail->render();
            expect($mail->hasTo($reader->getAttribute('email')))->toBeTrue()->and($html)->toContain('/reports/exports?file='.$export->id)->toContain('Weekly Payments SLA')->toContain('no numbers')->not->toContain('ሃና')->not->toContain('4,812');

            return true;
        });

        // The reader fetches it under their own sign-in, though they may not export; somebody who was left out does not.
        scheduleDoor($scene, $reader, 'GET', "exports/{$export->id}/file")->assertOk();
        scheduleDoor($scene, $scene->hana, 'GET', "exports/{$export->id}/file")->assertForbidden();
        scheduleDoor($scene, ExportScene::person('Colleague', ExportScene::RIGHTS), 'GET', "exports/{$export->id}/file")->assertNotFound();
        expect(scheduleDoor($scene, $reader, 'GET', 'exports/list')->json('exports.0'))->toMatchArray(['id' => $export->id, 'mine' => false, 'schedule' => 'Weekly Payments SLA', 'there' => true]);
        ExportScene::give($reader, ['tickets.view']);
        scheduleDoor($scene, $reader, 'GET', "exports/{$export->id}/file")->assertForbidden();
    });
});

test('after an outage the newest due time is made up for and the older ones are written down (FS-04)', function (): void {
    ExportScene::run(function (ExportScene $scene): void {
        $id = makeSchedule($scene, $scene->boss);
        $first = new DateTimeImmutable(fallsDue($id, '3 days 1 hour'));
        // Its own 08:00: four due times went by, or three, whatever the time of the day is now.
        $zone = new DateTimeZone('Africa/Addis_Ababa');
        $all = (new Cadence('daily', '08:00'))->between($first, new DateTimeImmutable, $zone);
        $done = app(ScheduleRunner::class)->run();
        expect($done)->toBe(['started' => 1, 'paused' => 0, 'missed' => count($all) - 1])->and(deliveries($id))->toBe(array_fill(0, count($all) - 1, ['missed', 'outage']))
            ->and(ExportScene::audits('report.delivery.missed'))->toHaveCount(count($all) - 1)->and(ExportScene::bells('notify.reports.schedule_stopped'))->toBe([$scene->boss->identifier()]);
        $export = app(ExportStore::class)->find((string) DB::table('report_exports')->where('schedule_id', $id)->value('id'));
        // "The last 7 days" of the newest due time end on that day, however late the run is.
        expect($export->ask('Africa/Addis_Ababa')->range->lastDay())->toBe(end($all)->setTimezone($zone)->format('Y-m-d'));
        $history = scheduleDoor($scene, $scene->boss, 'GET', "schedules/{$id}/history")->json('runs');
        expect(array_column($history, 'outcome'))->toBe(['running', ...array_fill(0, count($all) - 1, 'missed')])->and($history[1]['why'])->toContain('not running')->and($history[1]['may_send'])->toBeTrue();
    });
});

test('a run that fails stands in the history, the owner hears of it, and it can be sent now (B5-I11)', function (): void {
    ExportScene::run(function (ExportScene $scene): void {
        $id = makeSchedule($scene, $scene->boss);
        fallsDue($id);
        app(ScheduleRunner::class)->run();
        config(['media.disk' => 'nowhere']);
        $export = (string) DB::table('report_exports')->where('schedule_id', $id)->value('id');
        foreach ([1, 2, 3] as $_) {
            app(ExportMaker::class)->run($export);
        }
        config(['media.disk' => 'media']);
        expect(deliveries($id))->toBe([['failed', 'not_made']])->and(ExportScene::bells('notify.reports.schedule_stopped'))->toBe([$scene->boss->identifier()])->and(ExportScene::audits('report.delivery.failed'))->toHaveCount(1);

        $gap = scheduleDoor($scene, $scene->boss, 'GET', "schedules/{$id}/history")->json('runs.0');
        expect($gap)->toMatchArray(['outcome' => 'failed', 'may_send' => true]);
        scheduleDoor($scene, $scene->boss, 'POST', "schedules/{$id}/send", ['delivery' => $gap['id']])->assertStatus(202)->assertJsonPath('runs.0.outcome', 'running');
        $scene->finish((string) DB::table('report_exports')->where('schedule_id', $id)->where('state', 'queued')->value('id'));
        expect(array_column(deliveries($id), 0))->toBe(['failed', 'delivered'])->and(ExportScene::audits('report.schedule.sent_now'))->toHaveCount(1);
    });
});

test('a file that was made but could not be handed over is handed over at the next try, and never lies there unsaid (FS-04, FR-17)', function (): void {
    ExportScene::run(function (ExportScene $scene): void {
        $id = makeSchedule($scene, $scene->boss);
        fallsDue($id);
        $breaks = true;
        DB::listen(static function ($query) use (&$breaks): void {
            if ($breaks && str_contains($query->sql, 'report_deliveries')) {
                $breaks = false;
                throw new RuntimeException('the connection is gone');
            }
        });
        runAndMake($id);
        expect($breaks)->toBeFalse()->and(deliveries($id))->toBe([]);

        $export = (string) DB::table('report_exports')->where('schedule_id', $id)->value('id');
        app(ExportMaker::class)->run($export); // the queue's second try
        expect(deliveries($id))->toBe([['delivered', null]])->and(DB::table('report_exports')->where('id', $export)->value('state'))->toBe('done');
        ExportScene::handsOver();
        Mail::assertQueued(WrittenMail::class, 1);
    });
});

test('when the owner is switched off the schedule pauses, those who can repair it hear of it, and one of them takes it over (B5-I10)', function (): void {
    ExportScene::run(function (ExportScene $scene): void {
        $owner = ExportScene::person('Bereket Haile', ExportScene::RIGHTS);
        $id = makeSchedule($scene, $owner);
        $owner->forceFill(['disabled_at' => '2026-07-18 10:00:00+03'])->save();
        fallsDue($id);
        expect(app(ScheduleRunner::class)->run())->toBe(['started' => 0, 'paused' => 1, 'missed' => 0])->and(DB::table('report_exports')->count())->toBe(0)
            ->and(deliveries($id))->toBe([['missed', 'stopped_owner_off']])->and(ExportScene::bells('notify.reports.schedule_stopped'))->toBe([$scene->boss->identifier()])
            ->and(ExportScene::audits('report.schedule.paused')[0])->toMatchArray(['reason' => 'owner_off', 'owner_id' => $owner->identifier()]);
        $shown = scheduleDoor($scene, $scene->boss, 'GET', 'schedules/list')->json('schedules.0');
        expect($shown['state'])->toBe('paused')->and($shown['next'])->toBeNull()->and($shown['paused']['fixes'])->toBe(['take'])->and($shown['paused']['text'])->toContain('Bereket Haile, left on 18 July')->toContain('stopped rather than guessed');

        // Resuming under a person who is gone is not possible.
        expect(scheduleDoor($scene, $scene->boss, 'POST', "schedules/{$id}/resume")->assertStatus(422)->json('reason'))->toBe('still_owner_off')->and(DB::table('report_schedules')->where('id', $id)->value('state'))->toBe('paused');
        fallsDue($id, '2 days');
        $taken = scheduleDoor($scene, $scene->boss, 'POST', "schedules/{$id}/resume", ['take' => true])->assertOk()->json('schedules.0');
        expect($taken['state'])->toBe('active')->and($taken['mine'])->toBeTrue()->and($taken['next'])->toBeString()->and(json_decode((string) DB::table('report_schedules')->where('id', $id)->value('owner_scope'), true)['user_id'])->toBe($scene->boss->identifier())
            ->and(array_unique(array_column(array_slice(deliveries($id), 0, -1), 1)))->toBe(['paused']) // the days while it stood still
            ->and(ExportScene::audits('report.schedule.resumed')[0])->toMatchArray(['was' => 'owner_off', 'taken' => true, 'owner_before' => $owner->identifier()]);
    });
});

test('an owner who may do or see less than at the save pauses it too (T-05, SEC-03)', function (Closure $change, string $reason): void {
    ExportScene::run(function (ExportScene $scene) use ($change, $reason): void {
        $owner = ExportScene::person('Owner', ExportScene::RIGHTS);
        $id = makeSchedule($scene, $owner);
        $change($owner);
        fallsDue($id);
        app(ScheduleRunner::class)->run();
        expect(DB::table('report_schedules')->where('id', $id)->value('paused_reason'))->toBe($reason)->and(DB::table('report_exports')->count())->toBe(0)->and(ExportScene::bells('notify.reports.schedule_stopped'))->toContain($owner->identifier());
    });
})->with([
    'no more exports' => [fn (User $user) => ExportScene::give($user, ['reports.view', 'reports.schedule', 'reports.agents.individual']), 'owner_rights'],
    'no more schedules' => [fn (User $user) => ExportScene::give($user, ['reports.view', 'reports.export', 'reports.agents.individual']), 'owner_rights'],
    'no more names' => [fn (User $user) => ExportScene::give($user, ['reports.view', 'reports.export', 'reports.schedule']), 'owner_scope'],
    'own work only' => [fn (User $user) => ExportScene::give($user, ExportScene::RIGHTS, 'Own'), 'owner_scope'],
]);

test('the owner loses the right after the start: the file is refused, the gap is written and the schedule pauses (EC-10)', function (): void {
    ExportScene::run(function (ExportScene $scene): void {
        $owner = ExportScene::person('Owner', ExportScene::RIGHTS);
        $id = makeSchedule($scene, $owner);
        fallsDue($id);
        app(ScheduleRunner::class)->run();
        ExportScene::give($owner, ['reports.view', 'reports.schedule', 'reports.export']);
        $scene->finish((string) DB::table('report_exports')->where('schedule_id', $id)->value('id'));
        expect(deliveries($id))->toBe([['failed', 'people']])->and(DB::table('report_schedules')->where('id', $id)->value('paused_reason'))->toBe('owner_scope');
        ExportScene::handsOver();
        Mail::assertNothingQueued();
    });
});

test('a retired number pauses the schedule; the replacement goes in only when somebody says so (EC-06)', function (): void {
    ExportScene::run(function (ExportScene $scene): void {
        $board = (string) Str::uuid7();
        DB::table('report_dashboards')->insert(['id' => $board, 'tenant_id' => $scene->tenant->identifier(), 'owner_id' => $scene->boss->identifier(), 'name' => 'Handling time', 'widgets' => json_encode([['id' => 'a', 'x' => 0, 'y' => 0, 'w' => 6, 'h' => 4, 'spec' => ['type' => 'table', 'metrics' => ['fixture.handling'], 'by' => ['queue'], 'title' => 'By queue']]])]);
        $retired = function (?string $by): void {
            $registry = new MetricRegistry;
            $registry->add('fixture.handling', fn () => new Metric('fixture.handling', 'fixture.handling', 'team', 'value', 'count', new Measure('ticket.created'), dimensions: ['queue'], replacedBy: $by));
            app()->instance(MetricRegistry::class, $registry);
        };
        $retired(null);
        $id = makeSchedule($scene, $scene->boss, ['target' => ['kind' => 'dashboard', 'key' => $board], 'ask' => ['preset' => 'custom', 'from' => $scene->world->day(0, ''), 'to' => $scene->world->day(6, '')]]);
        $retired('agent.handled');
        fallsDue($id);
        app(ScheduleRunner::class)->run();
        $paused = scheduleDoor($scene, $scene->boss, 'GET', 'schedules/list')->json('schedules.0.paused');
        expect($paused['reason'])->toBe('metric_retired')->and($paused['fixes'])->toBe(['swap'])->and(DB::table('report_exports')->count())->toBe(0);
        expect(scheduleDoor($scene, $scene->boss, 'POST', "schedules/{$id}/resume")->assertStatus(422)->json('reason'))->toBe('still_metric_retired');

        scheduleDoor($scene, $scene->boss, 'POST', "schedules/{$id}/resume", ['swap' => true])->assertOk()->assertJsonPath('schedules.0.state', 'active');
        expect(ExportScene::audits('report.schedule.resumed')[0]['swapped'])->toMatchArray(['metric' => 'fixture.handling', 'instead' => 'agent.handled']);
        fallsDue($id);
        runAndMake($id);
        $export = app(ExportStore::class)->find((string) DB::table('report_exports')->where('schedule_id', $id)->value('id'));
        expect($export->state)->toBe('done')->and($scene->csv($export)[0])->toBe(['queue', 'agent.handled'])->and($scene->csv($export))->toContain(['Payments', '3']);
        // The dashboard itself is not touched by it.
        expect(DB::table('report_dashboards')->where('id', $board)->value('widgets'))->toContain('fixture.handling');
    });
});

test('a deleted dashboard pauses its schedule', function (): void {
    ExportScene::run(function (ExportScene $scene): void {
        $board = (string) Str::uuid7();
        DB::table('report_dashboards')->insert(['id' => $board, 'tenant_id' => $scene->tenant->identifier(), 'owner_id' => $scene->boss->identifier(), 'name' => 'Short life', 'widgets' => '[]']);
        $id = makeSchedule($scene, $scene->boss, ['target' => ['kind' => 'dashboard', 'key' => $board]]);
        DB::table('report_dashboards')->where('id', $board)->update(['deleted_at' => DB::raw('clock_timestamp()')]);
        fallsDue($id);
        app(ScheduleRunner::class)->run();
        expect(DB::table('report_schedules')->where('id', $id)->value('paused_reason'))->toBe('dashboard_gone')->and(scheduleDoor($scene, $scene->boss, 'GET', 'schedules/list')->json('schedules.0.paused.fixes'))->toBe(['edit']);
    });
});

test('whoever saves it becomes its owner, with their own eyes: nobody adds a reader to more than they see (FR-17)', function (): void {
    ExportScene::run(function (ExportScene $scene): void {
        $id = makeSchedule($scene, $scene->boss);
        $small = ExportScene::person('Small', ['reports.view', 'reports.export', 'reports.schedule'], 'Own');
        scheduleDoor($scene, $small, 'PUT', "schedules/{$id}", scheduleBody(['recipients' => ['users' => [$small->identifier()], 'roles' => []]]))->assertOk();
        $row = app(ScheduleStore::class)->find($id);
        expect($row->ownerId)->toBe($small->identifier())->and($row->viewer->scope)->toBe('Own')->and($row->viewer->seesPeople)->toBeFalse()->and(ExportScene::audits('report.schedule.updated')[0]['owner_before'])->toBe($scene->boss->identifier());

        // Without the right to export nobody makes one, and without the right to schedule nobody comes near it.
        $noExport = ExportScene::person('No export', ['reports.view', 'reports.schedule']);
        expect(scheduleDoor($scene, $noExport, 'PUT', "schedules/{$id}", scheduleBody(['recipients' => ['users' => [$small->identifier()], 'roles' => []]]))->assertStatus(422)->json('reason'))->toBe('no_export');
        $clerk = ExportScene::person('Clerk', ['reports.view', 'reports.export']);
        foreach ([['GET', 'schedules'], ['GET', 'schedules/list'], ['GET', 'schedules/people'], ['GET', "schedules/{$id}/history"], ['POST', 'schedules'], ['PUT', "schedules/{$id}"], ['POST', "schedules/{$id}/resume"], ['POST', "schedules/{$id}/send"], ['DELETE', "schedules/{$id}"]] as [$method, $path]) {
            scheduleDoor($scene, $clerk, $method, $path)->assertForbidden();
        }
    });
});

test('it can be paused by hand and deleted; a deleted one sends nothing any more', function (): void {
    ExportScene::run(function (ExportScene $scene): void {
        $id = makeSchedule($scene, $scene->boss);
        expect(scheduleDoor($scene, $scene->boss, 'POST', "schedules/{$id}/pause")->assertOk()->json('schedules.0.paused'))->toMatchArray(['reason' => 'by_hand', 'text' => 'Marta Gebre paused it.', 'fixes' => ['resume']]);
        scheduleDoor($scene, $scene->boss, 'POST', "schedules/{$id}/pause")->assertStatus(422);
        fallsDue($id);
        expect(app(ScheduleRunner::class)->run()['started'])->toBe(0);
        scheduleDoor($scene, $scene->boss, 'POST', "schedules/{$id}/resume")->assertOk();
        expect(deliveries($id))->toBe([['missed', 'paused']]);

        fallsDue($id);
        app(ScheduleRunner::class)->run();
        scheduleDoor($scene, $scene->boss, 'DELETE', "schedules/{$id}")->assertOk();
        $scene->finish((string) DB::table('report_exports')->where('schedule_id', $id)->value('id'));
        ExportScene::handsOver();
        Mail::assertNothingQueued();
        fallsDue($id);
        expect(app(ScheduleRunner::class)->run()['started'])->toBe(0)->and(scheduleDoor($scene, $scene->boss, 'GET', 'schedules/list')->json('schedules'))->toBe([])->and(ExportScene::audits('report.schedule.deleted'))->toHaveCount(1);
        scheduleDoor($scene, $scene->boss, 'GET', "schedules/{$id}/history")->assertNotFound();
    });
});

test('when the company changes its time zone, 08:00 means the new 08:00', function (): void {
    ExportScene::run(function (ExportScene $scene): void {
        $id = makeSchedule($scene, $scene->boss);
        app(SettingsRepository::class)->set('tenant.display_timezone', 'Asia/Dubai');
        app(ScheduleRunner::class)->run();
        expect(app(ScheduleStore::class)->find($id)->next->setTimezone(new DateTimeZone('Asia/Dubai'))->format('H:i'))->toBe('08:00');
    });
});

test('the command visits every company that has something due, and one company never sees the schedules of another', function (): void {
    ExportScene::run(function (ExportScene $scene): void {
        $id = makeSchedule($scene, $scene->boss);
        fallsDue($id);
        expect(runScheduledCommand('reports:run-schedules'))->toBe(0);
        bindTenant($scene->tenant);
        expect(DB::table('report_exports')->where('schedule_id', $id)->count())->toBe(1);

        $other = createTenant();
        activateTenant($other);
        commitFixtures();
        $stranger = asTenant($other, fn (): User => ExportScene::person('Stranger', ExportScene::RIGHTS));
        try {
            test()->actingAs($stranger, 'staff')->getJson("https://localhost/reports/schedules/{$id}/history")->assertNotFound();
            test()->actingAs($stranger, 'staff')->getJson('https://localhost/reports/schedules/list')->assertOk()->assertJsonPath('schedules', []);
        } finally {
            cleanupTenants([$other->identifier()]);
        }
        bindTenant($scene->tenant);
    });
});
