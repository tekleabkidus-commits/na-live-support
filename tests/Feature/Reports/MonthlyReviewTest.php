<?php

declare(strict_types=1);

use App\Domain\Reports\Exports\ExportMaker;
use App\Domain\Reports\Exports\ExportStore;
use App\Domain\Reports\Schedules\ScheduleRunner;
use App\Mail\WrittenMail;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\Support\GoldenWeek;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ExportScene;
use Tests\Support\GoldenScene;

/*
|--------------------------------------------------------------------------
| Doc 15 SS-04 — the monthly review, from two shared dashboards and one scheduled file, without a spreadsheet
|--------------------------------------------------------------------------
*/

it('runs the review: two dashboards are shared, a file comes by itself, and all of them say the same (SS-04, US-01, US-06)', function (string $format): void {
    Mail::fake();
    Storage::fake('media');
    GoldenScene::run(function (GoldenScene $scene) use ($format): void {
        $ask = ['preset' => 'custom', 'from' => $scene->week->world->day(0, ''), 'to' => $scene->week->world->day(6, '')];
        $numbers = [
            'Service' => ['tickets.created', 'tickets.resolved', 'sla.attainment', 'csat.avg'],
            'Money' => ['ai.cost', 'sms.cost', 'ai.cost_per_resolution', 'tickets.merge_rate'],
        ];

        // The operator makes both boards and shares them with the company.
        $boards = [];
        foreach ($numbers as $name => $keys) {
            $widgets = array_map(static fn (string $key, int $i): array => ['id' => 'w'.$i, 'x' => $i * 3, 'y' => 0, 'w' => 3, 'h' => 2, 'spec' => ['type' => 'kpi_card', 'metrics' => [$key]]], $keys, array_keys($keys));
            $boards[$name] = test()->actingAs($scene->boss, 'staff')->postJson('https://localhost/reports/dashboards', ['name' => $name, 'ask' => $ask, 'widgets' => $widgets])->assertCreated()->json('id');
            test()->putJson("https://localhost/reports/dashboards/{$boards[$name]}/sharing", ['version' => 1, 'sharing' => 'tenant'])->assertOk();
        }

        // The partner opens them, and may neither build nor export.
        bindTenant($scene->tenant);
        $role = Role::query()->create(['name' => 'Partner', 'color' => 'role-agent', 'permissions' => ['reports.view'], 'scopes' => ['reports' => 'All']]);
        $partner = User::factory()->create(['name' => 'Partner Golden']);
        $partner->forceFill(['role_id' => $role->getKey()])->save();
        commitFixtures();
        $seen = [];
        foreach ($boards as $name => $id) {
            foreach (test()->actingAs($partner, 'staff')->getJson("https://localhost/reports/dashboards/{$id}/panels?".http_build_query($ask))->assertOk()->json('panels') as $panel) {
                $seen[$panel['metrics'][0]['key']] = $panel['metrics'][0]['total']['value'];
            }
        }
        $paper = array_intersect_key(GoldenWeek::expected(), $seen);
        expect(count($seen))->toBe(8);
        foreach ($paper as $key => $value) {
            expect($seen[$key])->toEqualWithDelta($value, 0.00001, $key);
        }

        // On the first of the month the file is made and reaches the partner, who did nothing for it.
        $schedule = test()->actingAs($scene->boss, 'staff')->postJson('https://localhost/reports/schedules', [
            'name' => 'Monthly review', 'target' => ['kind' => 'dashboard', 'key' => $boards['Service']], 'ask' => $ask, 'format' => $format,
            'cadence' => 'monthly', 'day' => 1, 'time' => '08:00', 'recipients' => ['users' => [$partner->identifier()], 'roles' => []],
        ])->assertCreated()->json('id');
        bindTenant($scene->tenant);
        DB::table('report_schedules')->where('id', $schedule)->update(['next_run_at' => DB::raw("date_trunc('minute', clock_timestamp()) - interval '1 minute'")]);
        expect(app(ScheduleRunner::class)->run()['started'])->toBe(1);
        $file = (string) DB::table('report_exports')->where('schedule_id', $schedule)->value('id');
        app(ExportMaker::class)->run($file);

        expect(app(ExportStore::class)->find($file)?->state)->toBe('done')->and(DB::table('report_deliveries')->where('schedule_id', $schedule)->value('outcome'))->toBe('delivered');
        ExportScene::handsOver();
        Mail::assertQueued(WrittenMail::class, static fn (WrittenMail $mail): bool => $mail->hasTo((string) $partner->getAttribute('email')));
        $body = test()->actingAs($partner, 'staff')->get("https://localhost/reports/exports/{$file}/file")->assertOk();
        if ($format === 'pdf') {
            expect(substr((string) $body->streamedContent(), 0, 5))->toBe('%PDF-');

            return;
        }
        bindTenant($scene->tenant);
        $written = $scene->numbersIn($file);
        foreach ($numbers['Service'] as $key) {
            expect((float) $written[$key])->toEqualWithDelta($seen[$key], 0.01, $key.' in the file');
        }
    });
})->with(['as a file of numbers' => 'csv', 'on paper' => 'pdf']);
