<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Reports\Dashboards\BoardStarters;
use App\Domain\Reports\Dashboards\BoardWidget;
use App\Models\Role;
use App\Models\User;
use App\Support\Tenancy\ResolutionSource;
use App\Support\Tenancy\RlsSession;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Doc 15, the browser proof of dashboards, the builder and the wall (reports-dashboards.spec.ts). The company and its
 * past are those of ReportPagesBrowserSeeder; here come a team, a colleague without the right to reports, and three
 * boards that are written anew on every run: one with every state a widget can have, one shared with the team, one empty.
 */
final class ReportDashboardsBrowserSeeder extends Seeder
{
    public const NO_REPORTS = 'reports-none@fixture.example';

    public function run(): void
    {
        (new ReportPagesBrowserSeeder)->run();
        $accounts = new BrowserFixtureSeeder;
        $boss = $accounts->authorizedScenarioAgent(ReportPagesBrowserSeeder::TENANT, ReportPagesBrowserSeeder::BOSS);
        $reader = $accounts->authorizedScenarioAgent(ReportPagesBrowserSeeder::TENANT, ReportPagesBrowserSeeder::READER);
        $reader->forceFill(['role_id' => Role::query()->where('name', 'Fixture report reader')->value('id'), 'name' => 'Fixture Reader'])->save();
        $none = $accounts->authorizedScenarioAgent(ReportPagesBrowserSeeder::TENANT, self::NO_REPORTS);
        $role = Role::query()->firstOrCreate(['name' => 'Fixture no reports'], ['color' => 'role-agent', 'permissions' => ['tickets.view'], 'scopes' => ['tickets' => 'Dept', 'conversations' => 'Dept', 'customers' => 'Dept', 'reports' => 'None']]);
        $none->forceFill(['role_id' => $role->getKey(), 'name' => 'Fixture Newcomer'])->save();

        app(TenantContext::class)->clear();
        app(TenantContext::class)->bind($boss->tenantId(), ResolutionSource::Console);
        app(RlsSession::class)->set($boss->tenantId());
        try {
            DB::connection('pgsql_platform')->transaction(fn () => $this->boards($boss, [$reader, $none]));
        } finally {
            app(RlsSession::class)->clear();
            app(TenantContext::class)->clear();
        }
    }

    /** @param list<User> $others */
    private function boards(User $boss, array $others): void
    {
        $tenant = $boss->tenantId();
        $db = DB::connection('pgsql_platform');
        $db->table('report_tv_screens')->where('tenant_id', $tenant)->delete();
        $db->table('report_dashboards')->where('tenant_id', $tenant)->delete();

        $team = $db->table('teams')->where('tenant_id', $tenant)->where('name', 'Fixture supervisors')->value('id');
        if (! is_string($team)) {
            $team = (string) Str::uuid7();
            $db->table('teams')->insert(['id' => $team, 'tenant_id' => $tenant, 'name' => 'Fixture supervisors']);
            foreach ($others as $person) {
                $db->table('team_members')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $tenant, 'team_id' => $team, 'user_id' => $person->identifier()]);
            }
        }
        $gone = $db->table('queues')->where('tenant_id', $tenant)->where('name', 'Fixture Promotions')->value('id');
        if (! is_string($gone)) {
            $gone = (string) Str::uuid7();
            $department = $db->table('departments')->where('tenant_id', $tenant)->where('slug', 'like', 'fixture-payments-%')->value('id');
            $db->table('queues')->insert(['id' => $gone, 'tenant_id' => $tenant, 'department_id' => $department, 'name' => 'Fixture Promotions', 'deleted_at' => DB::raw('clock_timestamp()')]);
        }

        $this->board($boss, 'Night shift board', 'team', [$team], [
            [0, 0, 3, 2, ['type' => 'kpi_card', 'metrics' => ['live.waiting']]],
            [3, 0, 3, 2, ['type' => 'kpi_card', 'metrics' => ['tickets.resolved'], 'compare' => 'previous']],
            [6, 0, 3, 2, ['type' => 'kpi_card', 'metrics' => ['tickets.frt.median'], 'compare' => 'previous', 'options' => ['targets' => [['upto' => 600, 'tone' => 'good', 'text' => 'Target ≤ 10m'], ['upto' => null, 'tone' => 'bad', 'text' => 'Above target']]]]],
            [9, 0, 3, 6, ['type' => 'leaderboard', 'metrics' => ['agent.handled'], 'by' => ['agent'], 'title' => 'Agent leaderboard']],
            [0, 2, 9, 5, ['type' => 'line', 'metrics' => ['queue.volume_in', 'queue.volume_out'], 'compare' => 'previous']],
            [0, 7, 4, 4, ['type' => 'kpi_card', 'metrics' => ['tickets.created'], 'filters' => ['queue' => [$gone]], 'title' => 'Promotions backlog']],
            [4, 7, 8, 6, ['type' => 'table', 'metrics' => ['queue.volume_in', 'queue.volume_out', 'sla.attainment'], 'by' => ['queue']]],
        ], ['preset' => 'last_30_days']);
        $review = BoardStarters::get('customer_review');
        $this->board($boss, 'Monthly review', 'tenant', [], array_map(static fn (BoardWidget $one): array => [$one->x, $one->y, $one->w, $one->h, $one->spec], $review['widgets'] ?? []), ['preset' => 'last_30_days']);
        $this->board($boss, 'Empty board', 'private', [], [], ['preset' => 'last_7_days']);
    }

    /**
     * @param  list<string>  $teams
     * @param  list<array{0: int, 1: int, 2: int, 3: int, 4: array<string, mixed>}>  $widgets  x, y, w, h, spec
     * @param  array<string, string>  $ask
     */
    private function board(User $owner, string $name, string $sharing, array $teams, array $widgets, array $ask): void
    {
        $rows = [];
        foreach ($widgets as $i => [$x, $y, $w, $h, $spec]) {
            $rows[] = ['id' => 'w'.($i + 1), 'x' => $x, 'y' => $y, 'w' => $w, 'h' => $h, 'spec' => $spec];
        }
        DB::connection('pgsql_platform')->table('report_dashboards')->insert([
            'id' => (string) Str::uuid7(), 'tenant_id' => $owner->tenantId(), 'owner_id' => $owner->identifier(), 'name' => $name, 'widgets' => json_encode($rows, JSON_THROW_ON_ERROR),
            'sharing' => $sharing, 'team_ids' => '{'.implode(',', $teams).'}', 'tv' => json_encode(['ask' => $ask], JSON_THROW_ON_ERROR),
        ]);
    }
}
