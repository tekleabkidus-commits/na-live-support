<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Role;
use App\Support\Rbac\CapabilityCacheInvalidator;
use Illuminate\Database\Seeder;

/** Three people of one fixture company who must each start on a different page after login. */
final class LandingBrowserSeeder extends Seeder
{
    public const TENANT = 'Fixture Landing';

    /** @var array<string, list<string>> e-mail → everything that person may do */
    public const PEOPLE = [
        'landing-inbox@fixture.example' => ['tickets.view', 'conversations.view', 'admin.users.manage'],
        'landing-staff@fixture.example' => ['admin.users.manage'],
        'landing-nothing@fixture.example' => [],
    ];

    public function run(): void
    {
        foreach (self::PEOPLE as $email => $permissions) {
            $person = app(BrowserFixtureSeeder::class)->authorizedScenarioAgent(self::TENANT, $email);
            $role = Role::query()->updateOrCreate(['name' => 'Fixture '.$email], [
                'color' => 'role-agent',
                'permissions' => $permissions,
                'scopes' => ['tickets' => 'All', 'conversations' => 'All', 'customers' => 'All', 'reports' => 'All'],
            ]);
            $person->forceFill(['role_id' => $role->identifier()])->save();
            app(CapabilityCacheInvalidator::class)->forgetUser($person);
        }
    }
}
