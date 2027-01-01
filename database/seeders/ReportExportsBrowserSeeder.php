<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Reports\Exports\ExportMaker;
use App\Domain\Reports\Exports\ExportStore;
use App\Domain\Reports\Exports\ExportTarget;
use App\Domain\Reports\Query\ReportAsk;
use App\Domain\Reports\Query\ReportViewer;
use App\Domain\Reports\Schedules\ScheduleGuard;
use App\Domain\Reports\Schedules\ScheduleWriter;
use App\Models\User;
use App\Support\Tenancy\ResolutionSource;
use App\Support\Tenancy\RlsSession;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/**
 * Doc 15, the browser proof of files and schedules (reports-exports.spec.ts): the company of ReportPagesBrowserSeeder with
 * one file in each state, four schedules (two of them stopped) and a history with gaps. Written anew on every run, because
 * the spec changes it. Synthetic; refuses to run outside local/testing/ci (the base seeder).
 */
final class ReportExportsBrowserSeeder extends Seeder
{
    public function run(): void
    {
        (new ReportPagesBrowserSeeder)->run();
        $boss = (new BrowserFixtureSeeder)->authorizedScenarioAgent(ReportPagesBrowserSeeder::TENANT, ReportPagesBrowserSeeder::BOSS);
        $boss->forceFill(['name' => 'Marta Gebre'])->save();
        $tenant = $boss->tenantId();
        $reader = User::query()->where('email', ReportPagesBrowserSeeder::READER)->sole();
        $left = User::query()->firstOrCreate(['email' => 'reports-left@fixture.example'], ['tenant_id' => $tenant, 'name' => 'Bereket Haile', 'password' => 'not-a-login', 'password_set_at' => null]);
        $left->forceFill(['role_id' => $boss->getAttribute('role_id'), 'disabled_at' => null])->save();

        app(TenantContext::class)->clear();
        app(TenantContext::class)->bind($tenant, ResolutionSource::Console);
        app(RlsSession::class)->set($tenant);
        $platform = DB::connection('pgsql_platform');
        foreach (['report_deliveries', 'report_exports', 'report_schedules'] as $table) {
            $platform->table($table)->where('tenant_id', $tenant)->delete();
        }
        Queue::fake(); // made here, one after the other

        $this->files($boss, $platform);
        $this->schedules($boss, $left, $reader, $platform);
        app(RlsSession::class)->clear();
        app(TenantContext::class)->clear();
    }

    private function files(User $boss, \Illuminate\Database\Connection $platform): void
    {
        $ask = ReportAsk::from(['preset' => 'last_30_days', 'compare' => 'previous']);
        $make = function (string $family, string $format, bool $now = true) use ($boss, $ask): string {
            $id = app(ExportStore::class)->request($boss, ExportTarget::from(['kind' => 'report', 'key' => $family]), $format, $ask, ReportViewer::of($boss), 'en');
            if ($now) {
                app(ExportMaker::class)->run($id);
            }

            return $id;
        };
        $make('sms', 'xlsx');
        $make('agent', 'csv');
        $failed = $make('agent', 'pdf', false);
        $platform->table('report_exports')->where('id', $failed)->update(['state' => 'failed', 'failure' => 'not_made', 'attempts' => 3, 'reference' => 'EXP-7741AX', 'finished_at' => DB::raw('clock_timestamp()')]);
        $refused = $make('agent', 'pdf', false);
        $platform->table('report_exports')->where('id', $refused)->update(['state' => 'refused', 'failure' => 'people', 'attempts' => 1, 'finished_at' => DB::raw('clock_timestamp()')]);
        $running = $make('team', 'pdf', false);
        // It looks as if it had just been taken up: nobody makes it, so it stands still at 68% for the pictures.
        $platform->table('report_exports')->where('id', $running)->update(['state' => 'running', 'progress' => 68, 'attempts' => 1, 'started_at' => DB::raw("clock_timestamp() - interval '40 seconds'")]);
    }

    private function schedules(User $boss, User $left, User $reader, \Illuminate\Database\Connection $platform): void
    {
        $writer = app(ScheduleWriter::class);
        $input = static fn (string $name, string $family, string $cadence, ?int $day, string $time, array $users): array => [
            'name' => $name, 'target' => ['kind' => 'report', 'key' => $family], 'ask' => ['preset' => 'last_7_days'], 'format' => 'pdf', 'cadence' => $cadence, 'day' => $day, 'time' => $time, 'recipients' => ['users' => $users, 'roles' => []],
        ];
        $weekly = $writer->create($boss, $input('Weekly Payments SLA', 'sla', 'weekly', 1, '08:00', [$boss->identifier(), $reader->identifier()]));
        $writer->create($boss, $input('Daily AI digest', 'ai', 'daily', null, '07:00', [$boss->identifier()]));
        $board = $writer->create($left, $input('Monthly board pack', 'team', 'monthly', 31, '08:00', [$boss->identifier()]));
        $left->forceFill(['disabled_at' => '2026-07-18 10:00:00+03'])->save();
        $stop = static fn (string $id, string $reason, array $detail) => $platform->table('report_schedules')->where('id', $id)->update(['state' => 'paused', 'paused_reason' => $reason, 'paused_detail' => json_encode($detail)]);
        $stop($board, ScheduleGuard::OWNER_OFF, ['name' => 'Bereket Haile', 'since' => '2026-07-18T10:00:00+03:00']);
        $retired = $writer->create($boss, $input('Handling time weekly', 'agent', 'weekly', 5, '16:00', [$boss->identifier()]));
        $stop($retired, ScheduleGuard::RETIRED, ['metric' => 'fixture.handling', 'label' => 'Avg handling time', 'instead' => 'tickets.resolution_time_bh.median', 'instead_label' => 'Resolution time', 'panel' => 'By queue']);

        foreach ([1 => 'delivered', 2 => 'failed', 3 => 'delivered', 4 => 'missed', 5 => 'delivered'] as $weeks => $outcome) {
            $platform->table('report_deliveries')->insert([
                'id' => (string) Str::uuid7(), 'tenant_id' => $boss->tenantId(), 'schedule_id' => $weekly, 'outcome' => $outcome, 'reason' => ['failed' => 'not_made', 'missed' => 'outage'][$outcome] ?? null,
                'due_at' => DB::raw("(date_trunc('week', now() AT TIME ZONE 'Africa/Addis_Ababa') - interval '{$weeks} weeks' + interval '8 hours') AT TIME ZONE 'Africa/Addis_Ababa'"),
                'recipients' => $outcome === 'delivered' ? json_encode([['id' => $boss->identifier(), 'name' => 'Marta Gebre', 'state' => 'sent', 'email' => true], ['id' => $reader->identifier(), 'name' => 'Reports reader', 'state' => $weeks === 5 ? 'left_out' : 'sent', 'reason' => 'no_reports']]) : '[]',
            ]);
        }
    }
}
