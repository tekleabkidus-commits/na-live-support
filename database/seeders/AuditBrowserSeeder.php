<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Audit\Chain\AuditChain;
use App\Domain\Audit\Chain\ChainVerifier;
use App\Domain\Audit\Holds\HoldService;
use App\Domain\Conversations\Adapters\InboundSender;
use App\Domain\Customers\Identity\IdentityResolution;
use App\Models\Role;
use App\Models\User;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Tenancy\ResolutionSource;
use App\Support\Tenancy\RlsSession;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Doc 17's own browser company: two weeks of a made-up support team at work, linked and sealed.
 * Everybody in it is invented (CLAUDE.md section 8). Run it again and nothing doubles.
 */
final class AuditBrowserSeeder extends Seeder
{
    public const COMPANY = 'Fixture Audit Company';

    public const OFFICER = 'officer-fixture@fixture.example';

    public const SECOND = 'second-fixture@fixture.example';

    public const AGENT = 'floor-fixture@fixture.example';

    public function run(): void
    {
        $base = $this->container->make(BrowserFixtureSeeder::class);
        $officer = $this->person($base, self::OFFICER, 'Hana Fixture', 'Super Admin');
        $second = $this->person($base, self::SECOND, 'Dawit Fixture', 'Super Admin');
        $agent = $this->person($base, self::AGENT, 'Sara Fixture', 'Agent');
        /** @var string $tenantId */
        $tenantId = $officer->getAttribute('tenant_id');
        $this->bind($tenantId);

        $abebe = app(IdentityResolution::class)->resolveInbound('telegram', new InboundSender('audit-fixture-1', 'Abebe Fixture', '@fixture_abebe'))->customerId;
        if (! DB::table('audit_holds')->exists()) {
            $this->history($tenantId, $officer, $second, $agent, $abebe);
            app(HoldService::class)->create($officer, ['scope' => 'object', 'object_type' => 'customer', 'object_id' => $abebe], '[FIXTURE] A payment dispute is open; the lawyer asked us to keep everything.');
        }

        $this->callWith(PrivacyBrowserSeeder::class, ['officer' => $officer, 'second' => $second]);
        app(TenantContext::class)->clear();
        app(RlsSession::class)->clear();
        app(AuditChain::class)->advance($tenantId);
        $today = CarbonImmutable::now('UTC');
        app(ChainVerifier::class)->verify($tenantId, $today->subDays(7)->toDateString(), $today->subDay()->toDateString(), 'nightly');
        $this->command->info('Audit fixtures ready: '.$tenantId);
    }

    private function person(BrowserFixtureSeeder $base, string $email, string $name, string $role): User
    {
        $user = $base->authorizedScenarioAgent(self::COMPANY, $email);
        $user->setAttribute('name', $name);
        $user->setAttribute('role_id', Role::query()->where('name', $role)->firstOrFail()->identifier());
        $user->save();

        return $user;
    }

    /** Two weeks of entries. Only the owner of the tables may choose a time, so it moves what the logger wrote. */
    private function history(string $tenantId, User $officer, User $second, User $agent, string $customerId): void
    {
        $role = Role::query()->where('name', 'Agent')->firstOrFail()->identifier();
        $ticket = static fn (int $n): string => sprintf('01900000-0000-7000-8000-%012d', $n);
        $hana = ['actorId' => $officer->identifier()];
        $sara = ['actorId' => $agent->identifier()];
        $dawit = ['actorId' => $second->identifier()];
        /** @var list<array{0: float, 1: string, 2: string, 3: string|null, 4: AuditActor, 5: array<string, mixed>, 6: array<string, string>}> $entries days ago, key, kind, id, actor, payload, by */
        $entries = [
            [13.2, 'rbac.role.created', 'role', $role, AuditActor::Staff, ['new' => ['name' => 'Night shift', 'permissions' => ['tickets.view', 'tickets.reply']]], $hana],
            [12.4, 'tenant.setting_changed', 'tenant_setting', null, AuditActor::Staff, ['key' => 'sms.quiet_hours', 'old' => ['start' => '21:00', 'end' => '07:00'], 'new' => ['start' => '22:00', 'end' => '06:00']], $dawit],
            [11.1, 'ticket.assigned', 'ticket', $ticket(1), AuditActor::System, ['ticket_id' => $ticket(1), 'old_assignee_id' => null, 'new_assignee_id' => $agent->identifier(), 'reason' => 'routing'], []],
            [9.6, 'customer.blocked', 'customer', $customerId, AuditActor::Staff, ['reason' => '[FIXTURE] Insulted two agents in a row', 'old' => ['blocked' => false], 'new' => ['blocked' => true]], $sara],
            [8.5, 'customer.unblocked', 'customer', $customerId, AuditActor::Staff, ['reason' => '[FIXTURE] Apologised by phone', 'old' => ['blocked' => true], 'new' => ['blocked' => false]], $hana],
            [6.3, 'rbac.role.updated', 'role', $role, AuditActor::Staff, ['old' => ['permissions' => ['tickets.view', 'tickets.reply']], 'new' => ['permissions' => ['tickets.view', 'tickets.reply', 'tickets.close']]], $hana],
            [6.299, 'rbac.user.role_changed', 'user', $agent->identifier(), AuditActor::Staff, ['old_role_id' => null, 'new_role_id' => $role], $hana],
            [4.7, 'ticket.priority_changed', 'ticket', $ticket(2), AuditActor::Staff, ['ticket_id' => $ticket(2), 'old_priority' => 'normal', 'new_priority' => 'urgent', 'customer_id' => $customerId], $sara],
            [3.2, 'customer.updated', 'customer', $customerId, AuditActor::Staff, ['old' => ['phone' => '+251900001111', 'language' => 'am'], 'new' => ['phone' => '+251900002222', 'language' => 'en'], 'fields' => ['phone', 'language']], $sara],
            [2.1, 'customer.rg_flag.set', 'customer', $customerId, AuditActor::Staff, ['reason' => '[FIXTURE] Asked for a pause', 'source' => 'staff'], $hana],
            [1.4, 'auth.2fa.reset_by_admin', 'user', $agent->identifier(), AuditActor::Staff, [], $hana],
            [0.3, 'tenant.setting_changed', 'tenant_setting', null, AuditActor::Staff, ['key' => 'sms.quiet_hours', 'old' => ['start' => '22:00', 'end' => '06:00'], 'new' => ['start' => '23:00', 'end' => '05:00']], $hana],
            [0.02, 'ticket.priority_changed', 'ticket', $ticket(3), AuditActor::Staff, ['ticket_id' => $ticket(3), 'old_priority' => 'low', 'new_priority' => 'high'], $sara],
        ];
        /** @var array<string, array{required_fields?: list<string>}> $coverage */
        $coverage = array_column((array) require base_path('registries/audit-coverage.php'), null, 'action_key');
        $times = [];
        foreach ($entries as [$daysAgo, $key, $kind, $id, $actor, $payload, $by]) {
            $payload += array_fill_keys($coverage[$key]['required_fields'] ?? [], '[FIXTURE]');
            $label = $kind === 'ticket' && $id !== null ? '#'.(1000 + (int) substr($id, -4)) : null;
            $times[app(AuditLogger::class)->record($key, $kind, $id, $actor, $payload, ...$by, objectLabel: $label)] = $daysAgo;
        }

        $now = CarbonImmutable::now('UTC');
        $owner = DB::connection('pgsql_migrator');
        $owner->transaction(function () use ($owner, $tenantId, $times, $now): void {
            $owner->statement("SELECT set_config('app.tenant_id', ?, true)", [$tenantId]);
            foreach ($times as $id => $daysAgo) {
                $at = $now->subSeconds((int) ($daysAgo * 86400))->toIso8601ZuluString('microsecond');
                $owner->table('audit_log')->where('id', $id)->update(['occurred_at' => $at]);
                $owner->table('audit_chain_pending')->where('audit_id', $id)->update(['occurred_at' => $at]);
            }
            $owner->table('audit_log')->whereNotNull('id')->update([
                'ip' => '192.0.2.44', 'user_agent' => 'Mozilla/5.0 (fixture) Firefox/140.0',
                'correlation_id' => DB::raw("md5(date_trunc('minute', occurred_at)::text)::uuid"),
            ]);
        });
        DB::connection('pgsql_platform')->table('tenants')->where('id', $tenantId)->update(['created_at' => $now->subDays(14)]);
    }

    private function bind(string $tenantId): void
    {
        app(TenantContext::class)->clear();
        app(TenantContext::class)->bind($tenantId, ResolutionSource::Console);
        app(RlsSession::class)->set($tenantId);
    }
}
