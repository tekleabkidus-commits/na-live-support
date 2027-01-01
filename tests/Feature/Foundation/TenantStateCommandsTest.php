<?php

declare(strict_types=1);

use App\Models\Tenant;
use App\Support\Tenancy\RlsSession;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| Doc 01 FR-05/US-02/§8 — the platform owner suspends, reactivates and archives a company.
|--------------------------------------------------------------------------
*/

/** An active company that the platform connection can see, as in production. */
function stateCommandCompany(bool $active = true): Tenant
{
    $tenant = createTenant(['name' => 'Fixture Bets '.Str::random(6)]);
    if ($active) {
        activateTenant($tenant);
    }
    commitFixtures();

    return $tenant;
}

/** @param array<string, mixed> $options @return array{int, string} */
function runStateCommand(string $command, Tenant $tenant, array $options = []): array
{
    app(TenantContext::class)->clear();
    app(RlsSession::class)->clear();
    $exit = Artisan::call($command, ['company' => $tenant->getAttribute('slug'), '--no-interaction' => true, ...$options]);

    return [$exit, Artisan::output()];
}

function stateOf(Tenant $tenant): string
{
    return asTenant($tenant, fn (): string => (string) DB::table('tenants')->where('id', $tenant->identifier())->value('state'));
}

it('suspends on the typed name and a reason, writes both down, and reactivates', function (): void {
    $tenant = stateCommandCompany();
    $name = (string) $tenant->getAttribute('name');

    try {
        [$exit, $output] = runStateCommand('tenant:suspend', $tenant, ['--reason' => 'Invoice 7 unpaid', '--confirm-name' => $name, '--by' => 'Fixture Owner']);
        expect($exit)->toBe(0, $output)->and(stateOf($tenant))->toBe('suspended')->and($output)->toContain('30 days');

        $audit = asTenant($tenant, fn () => DB::table('audit_log')->where('action_key', 'tenant.state_changed')->where('actor_type', 'platform_admin')->orderByDesc('created_at')->first());
        expect($audit->actor_label)->toBe('Fixture Owner')
            ->and(json_decode($audit->payload, true))->toMatchArray(['old_state' => 'active', 'new_state' => 'suspended', 'reason' => 'Invoice 7 unpaid']);

        // Twice is once.
        [$exit, $output] = runStateCommand('tenant:suspend', $tenant, ['--reason' => 'again', '--confirm-name' => $name]);
        expect($exit)->toBe(0)->and($output)->toContain('already suspended');

        [$exit, $output] = runStateCommand('tenant:reactivate', $tenant, ['--reason' => 'Paid']);
        expect($exit)->toBe(0, $output)->and(stateOf($tenant))->toBe('active');
    } finally {
        cleanupTenants([$tenant->identifier()]);
    }
});

it('changes nothing without the exact name, without a reason, for an unknown company, or while the setup is not finished', function (): void {
    $tenant = stateCommandCompany();
    $unfinished = stateCommandCompany(active: false);
    $name = (string) $tenant->getAttribute('name');

    try {
        foreach (['tenant:suspend', 'tenant:archive'] as $command) {
            expect(runStateCommand($command, $tenant, ['--reason' => 'x'])[0])->toBe(1)
                ->and(runStateCommand($command, $tenant, ['--reason' => 'x', '--confirm-name' => Str::lower($name)])[0])->toBe(1)
                ->and(runStateCommand($command, $tenant, ['--confirm-name' => $name])[0])->toBe(1);
        }
        expect(stateOf($tenant))->toBe('active');

        expect(Artisan::call('tenant:suspend', ['company' => 'no-such-company', '--reason' => 'x', '--no-interaction' => true]))->toBe(1);

        $half = (string) $unfinished->getAttribute('name');
        expect(runStateCommand('tenant:suspend', $unfinished, ['--reason' => 'x', '--confirm-name' => $half])[0])->toBe(1)
            ->and(runStateCommand('tenant:reactivate', $unfinished, ['--reason' => 'x'])[0])->toBe(1)
            ->and(stateOf($unfinished))->toBe('provisioning');
    } finally {
        cleanupTenants([$tenant->identifier(), $unfinished->identifier()]);
    }
});

it('archives for good', function (): void {
    $tenant = stateCommandCompany();

    try {
        [$exit, $output] = runStateCommand('tenant:archive', $tenant, ['--reason' => 'Contract ended', '--confirm-name' => $tenant->getAttribute('name')]);
        expect($exit)->toBe(0, $output)->and(stateOf($tenant))->toBe('archived');
        expect(runStateCommand('tenant:reactivate', $tenant, ['--reason' => 'x'])[0])->toBe(1)->and(stateOf($tenant))->toBe('archived');
    } finally {
        cleanupTenants([$tenant->identifier()]);
    }
});
