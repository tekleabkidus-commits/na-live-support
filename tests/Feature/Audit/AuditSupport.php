<?php

declare(strict_types=1);

use App\Domain\Audit\Chain\AuditChain;
use App\Domain\Audit\Chain\ChainVerifier;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** The day the audit tests live in. Entries get their time from the owner of the tables. */
const AUDIT_TODAY = '2026-11-20';

/** What the coverage registry says of a key: who may write it and what its entry must carry. */
function auditCoverage(string $key): array
{
    static $entries = null;
    $entries ??= array_column(require base_path('registries/audit-coverage.php'), null, 'action_key');

    return $entries[$key];
}

/** Write one ordinary entry as the bound company and return its row. */
function auditEntry(string $key = 'ticket.priority_changed', array $payload = [], ?User $by = null, ?string $entityId = null, string $entity = 'ticket', mixed ...$more): object
{
    if ($by === null && ! in_array('system', auditCoverage($key)['actor_types'], true)) {
        $by = User::factory()->create(['name' => 'Staff Fixture']);
    }
    $id = app(AuditLogger::class)->record($key, $entity, $entityId ?? (string) Str::uuid7(), $by === null ? AuditActor::System : AuditActor::Staff,
        $payload + ($key === 'ticket.priority_changed' ? ['ticket_id' => (string) Str::uuid7(), 'old_priority' => 'low', 'new_priority' => 'high'] : []) + array_fill_keys(auditCoverage($key)['required_fields'] ?? [], 'fixture'), ...['actorId' => $by?->identifier()] + $more);

    return DB::table('audit_log')->where('id', $id)->sole();
}

/**
 * Committed entries of one company at chosen times, not linked yet: written by the owner of the
 * tables, the only role that may name a time.
 *
 * @param  array<string, int>  $perDay  day => how many
 */
function auditDays(Tenant $tenant, array $perDay, string $key = 'ticket.priority_changed', string $visibility = 'standard'): void
{
    $owner = DB::connection('pgsql_migrator');
    $owner->transaction(function () use ($owner, $tenant, $perDay, $key, $visibility): void {
        $owner->statement("SELECT set_config('app.tenant_id', ?, true)", [$tenant->identifier()]);
        foreach ($perDay as $day => $count) {
            for ($i = 0; $i < $count; $i++) {
                $owner->table('audit_log')->insert([
                    'id' => (string) Str::uuid7(), 'tenant_id' => $tenant->identifier(), 'action_key' => $key, 'module' => strtok($key, '.'), 'visibility' => $visibility,
                    'entity' => 'ticket', 'entity_id' => (string) Str::uuid7(), 'actor_type' => 'system',
                    'payload' => json_encode(['number' => $i, 'text' => 'ጥሩ — "quoted"', 'nested' => ['b' => 1.5, 'a' => [3, 1]]]),
                    'occurred_at' => sprintf('%s %02d:%02d:%02d.123456+00', $day, intdiv($i, 3600) % 24, intdiv($i, 60) % 60, $i % 60),
                ]);
            }
        }
    });
}

/** A committed company that began on this day. */
function auditCompany(string $since): Tenant
{
    $tenant = createTenant();
    commitFixtures();
    DB::connection('pgsql_platform')->table('tenants')->where('id', $tenant->identifier())->update(['created_at' => $since.' 08:00:00+00']);

    return $tenant;
}

function advanceChain(Tenant $tenant, string $today = AUDIT_TODAY): array
{
    return asPlatformWorker(static fn (): array => app(AuditChain::class)->advance($tenant->identifier(), CarbonImmutable::parse($today.' 00:03:00', 'UTC')));
}

function verifyChain(Tenant $tenant, string $from, ?string $to = null): array
{
    return asPlatformWorker(static fn (): array => app(ChainVerifier::class)->verify($tenant->identifier(), $from, $to ?? $from, 'command'));
}

/** Change data the way only somebody with full power over the database could. */
function tamper(Tenant $tenant, string $sql, array $bindings = []): int
{
    $owner = DB::connection('pgsql_migrator');

    return $owner->transaction(function () use ($owner, $tenant, $sql, $bindings): int {
        $owner->statement("SELECT set_config('app.tenant_id', ?, true)", [$tenant->identifier()]);

        return $owner->affectingStatement($sql, $bindings);
    });
}

function auditTable(Tenant $tenant, string $table): Illuminate\Database\Query\Builder
{
    return DB::connection('pgsql_platform')->table($table)->where('tenant_id', $tenant->identifier());
}

/** One request to a door of the audit log; the company is bound again afterwards for the assertions. */
function auditDoor(Tenant $tenant, User $user, string $method, string $path, array $body = []): Illuminate\Testing\TestResponse
{
    $response = test()->actingAs($user, 'staff')->json($method, 'https://localhost/admin/'.$path, $body);
    bindTenant($tenant);

    return $response;
}

/** The props of one Inertia page. */
function auditPage(Tenant $tenant, User $user, string $path): array
{
    $props = test()->actingAs($user, 'staff')->get('https://localhost/admin/'.$path)->assertOk()->viewData('page')['props'];
    bindTenant($tenant);

    return $props;
}

/** An active company with a person who holds these permissions. */
function auditReader(array $permissions = ['audit.view'], string $name = 'Reader Fixture', ?Tenant $tenant = null): array
{
    if ($tenant === null) {
        $tenant = createTenant();
        activateTenant($tenant);
        bindTenant($tenant);
    }

    return [$tenant, grantPermissions(User::factory()->create(['name' => $name]), $permissions, 'Role of '.$name)];
}
