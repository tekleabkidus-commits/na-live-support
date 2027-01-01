<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Inbox\ReadModels\ListProjector;
use App\Domain\Inbox\Status\AgentStatus;
use App\Domain\Reports\Live\FloorPoke;
use App\Domain\Reports\Support\Cast;
use App\Models\Role;
use App\Models\User;
use App\Support\Rbac\CapabilityCacheInvalidator;
use App\Support\Tenancy\ResolutionSource;
use App\Support\Tenancy\RlsSession;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\Support\LiveScene;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Doc 15, the browser proof of the live floor (reports-live.spec.ts): the scene that LiveFloorTest counts by hand, a
 * supervisor who may do everything, and a leader of one department without the right to people's figures.
 *
 * The scene is written once and is about now: the run that finds it older than twenty-five minutes puts the company aside
 * and writes a new one, because an hour later its missed target would have left the feed. Every further run signs the two agents in again, because presence ends after 90 seconds
 * without a browser, and nobody has a browser open for them, and puts back the tickets that the tests moved. Refuses to run outside local/testing/ci (the base seeder).
 */
final class LiveFloorBrowserSeeder extends Seeder
{
    public const TENANT = 'Fixture Live Floor';

    public const BOSS = 'live-boss@fixture.example';

    public const LEADER = 'live-leader@fixture.example';

    public function run(): void
    {
        $accounts = new BrowserFixtureSeeder;
        $boss = $accounts->authorizedScenarioAgent(self::TENANT, self::BOSS);
        if ($this->putAsideWhenOld($boss->tenantId())) {
            $boss = $accounts->authorizedScenarioAgent(self::TENANT, self::BOSS);
        }
        $leader = $accounts->authorizedScenarioAgent(self::TENANT, self::LEADER);
        $tenant = $boss->tenantId();
        $people = [];
        foreach (['sara' => 'Sara Bekele', 'hana' => 'ሃና ግርማ', 'abel' => 'አቤል ጸጋዬ'] as $key => $name) {
            $people[$key] = User::query()->firstOrCreate(['email' => "live-{$key}@fixture.example"], ['tenant_id' => $tenant, 'role_id' => $boss->getAttribute('role_id'), 'name' => $name, 'password' => 'not-a-login', 'password_set_at' => null]);
        }
        $role = Role::query()->firstOrCreate(['name' => 'Fixture floor leader'], ['color' => 'role-agent', 'permissions' => ['reports.view', 'reports.supervisor.live', 'tickets.view', 'conversations.view'], 'scopes' => ['tickets' => 'Dept', 'conversations' => 'Dept', 'customers' => 'Dept', 'reports' => 'Dept']]);
        $boss->forceFill(['name' => 'Marta Gebre'])->save();
        $leader->forceFill(['name' => 'Yonas Tesfaye', 'role_id' => $role->getKey()])->save();

        app(TenantContext::class)->clear();
        app(TenantContext::class)->bind($tenant, ResolutionSource::Console);
        app(RlsSession::class)->set($tenant);
        $platform = DB::connection('pgsql_platform');
        if (! DB::table('queues')->where('name', 'Deposits')->exists()) {
            // All of the scene or none of it: half a floor would be taken for a finished one on the next run.
            $scene = $platform->transaction(fn (): LiveScene => new LiveScene($tenant, $people));
            $scene->world->insert('user_departments', ['user_id' => $leader->identifier(), 'department_id' => $scene->payments, 'kind' => 'direct']);
            app(CapabilityCacheInvalidator::class)->forgetUser($leader);
        }
        // The router is awake in this stack and gives tickets away as soon as a test makes room: put them back.
        $platform->table('tickets')->where('tenant_id', $tenant)->whereBetween('number', [1001, 1004])->whereNotNull('assignee_id')->update(['assignee_id' => null, 'status' => 'new']); // A, B, C and D of the scene
        // Nobody was pulled in this week yet: the third time asks another question (Doc 11 BR-07). Abel's visit belongs to the scene.
        $platform->table('queue_members')->where('tenant_id', $tenant)->where('kind', 'temporary')->where('user_id', '!=', $people['abel']->identifier())->delete();
        // A visit made permanent by an earlier run (B5-C05) is taken back too: Sara belongs to Deposits alone.
        $platform->table('queue_members')->where('tenant_id', $tenant)->where('kind', 'direct')->where('user_id', $people['sara']->identifier())
            ->whereNotIn('queue_id', $platform->table('queues')->where('tenant_id', $tenant)->where('name', 'Deposits')->select('id'))->delete();
        foreach (Cast::strings(DB::table('tickets')->pluck('id')->all()) as $ticket) {
            app(ListProjector::class)->recomputeTicket($ticket); // the inbox opens a ticket from its list row
        }
        $status = app(AgentStatus::class);
        $status->set($people['sara'], 'online');
        $status->set($people['hana'], 'online');
        // Abel's browser fell silent eleven minutes ago.
        $status->set($people['abel'], 'away', 'heartbeat_lost');
        $platform->table('agent_statuses')->where('user_id', $people['abel']->identifier())->update(['since' => DB::raw("clock_timestamp() - interval '11 minutes'")]);
        FloorPoke::changed();
        app(RlsSession::class)->clear();
        app(TenantContext::class)->clear();
    }

    private function putAsideWhenOld(string $tenant): bool
    {
        $platform = DB::connection('pgsql_platform');
        // 1004 is ticket D, which waited three minutes when the scene was written
        if (! $platform->table('tickets')->where('tenant_id', $tenant)->where('number', 1004)->whereRaw("created_at < clock_timestamp() - interval '28 minutes'")->exists()) {
            return false;
        }
        $aside = substr(str_replace('-', '', $tenant), -8);
        $platform->transaction(static function () use ($platform, $tenant, $aside): void {
            $platform->update("UPDATE users SET email = ? || '-' || email WHERE tenant_id = ?", [$aside, $tenant]);
            $platform->table('tenants')->where('id', $tenant)->update(['name' => self::TENANT.' '.$aside, 'slug' => 'live-aside-'.$aside]);
        });

        return true;
    }
}
