<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Role;
use App\Models\User;
use App\Support\Rbac\CapabilityCacheInvalidator;
use App\Support\Settings\SettingsRepository;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * One fixture company for the browser journeys of Doc 02 FR-08, FR-14 and FR-15: an admin, a
 * colleague with two-factor on, and somebody whose password is older than the company allows.
 * Seeding again puts all three back.
 */
final class StaffSecurityBrowserSeeder extends Seeder
{
    public const TENANT = 'Fixture Staff Security';

    /** @var array<string, array{name: string, permissions: list<string>}> */
    public const PEOPLE = [
        'staffsec-admin@fixture.example' => ['name' => 'Fixture Security Admin', 'permissions' => ['admin.users.manage', 'admin.2fa.reset']],
        'staffsec-manager@fixture.example' => ['name' => 'Fixture Staff Manager', 'permissions' => ['admin.users.manage']],
        'staffsec-twofactor@fixture.example' => ['name' => 'Fixture Lost Phone', 'permissions' => []],
        'staffsec-expired@fixture.example' => ['name' => 'Fixture Old Password', 'permissions' => ['admin.users.manage']],
    ];

    public function run(): void
    {
        foreach (self::PEOPLE as $email => $who) {
            $person = app(BrowserFixtureSeeder::class)->authorizedScenarioAgent(self::TENANT, $email);
            $role = Role::query()->updateOrCreate(['name' => 'Fixture '.$email], [
                'color' => 'role-agent',
                'permissions' => $who['permissions'],
                'scopes' => ['tickets' => 'All', 'conversations' => 'All', 'customers' => 'All', 'reports' => 'All'],
            ]);
            $person->forceFill(['role_id' => $role->identifier(), 'name' => $who['name']])->save();
            app(CapabilityCacheInvalidator::class)->forgetUser($person);
        }

        app(SettingsRepository::class)->set('auth.password.max_age_days', 30);
        User::query()->where('email', 'staffsec-twofactor@fixture.example')->firstOrFail()
            ->forceFill(['two_factor_confirmed_at' => '2026-01-01T00:00:00Z'])->save();
        // Written past the model: its cast would hash a hash, and the age is the fixture.
        User::query()->where('email', 'staffsec-expired@fixture.example')->toBase()->update([
            'password' => Hash::make(BrowserFixtureSeeder::PASSWORD),
            'password_changed_at' => '2026-01-01T00:00:00Z',
        ]);
    }
}
