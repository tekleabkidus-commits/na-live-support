<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Conversations\Adapters\InboundSender;
use App\Domain\Customers\Identity\IdentityResolution;
use App\Domain\Customers\Rg\RgFlagService;
use App\Models\Role;
use App\Support\Rbac\CapabilityCacheInvalidator;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Doc 03 FR-03, Doc 09 FR-20: one fixture company, one flagged customer who has no ticket, and two people with the same
 * rights: one with scope All, one with scope Own.
 */
final class SupervisorScopeBrowserSeeder extends Seeder
{
    public const TENANT = 'Fixture Supervisor Scope';

    /** @var array<string, string> e-mail → scope */
    public const PEOPLE = ['supervisor-all@fixture.example' => 'All', 'supervisor-own@fixture.example' => 'Own'];

    public function run(): void
    {
        foreach (self::PEOPLE as $email => $level) {
            $person = app(BrowserFixtureSeeder::class)->authorizedScenarioAgent(self::TENANT, $email);
            $role = Role::query()->updateOrCreate(['name' => 'Fixture '.$email], [
                'color' => 'role-agent',
                'permissions' => ['ai.decisions.view', 'customers.view', 'customers.rg_flag.view', 'tickets.view'],
                'scopes' => ['tickets' => $level, 'conversations' => $level, 'customers' => $level, 'reports' => $level],
            ]);
            $person->forceFill(['role_id' => $role->identifier()])->save();
            app(CapabilityCacheInvalidator::class)->forgetUser($person);
        }

        $customer = app(IdentityResolution::class)->resolveInbound('telegram', new InboundSender('supervisor-scope-1', 'Flagged Fixture', '@fixture_supervisor_scope'))->customerId;
        if (! DB::table('rg_flag_history')->where('customer_id', $customer)->exists()) {
            app(RgFlagService::class)->set($customer, '[FIXTURE] flagged by the assistant', 'ai', null, ['decision_id' => null]);
        }
    }
}
