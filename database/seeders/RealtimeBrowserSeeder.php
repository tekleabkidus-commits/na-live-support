<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Org\Seeding\OrganizationSeeder;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * Doc 07 FR-04/FR-29 — the people of tests/Browser/inbox-realtime.spec.ts, in two companies
 * of their own, so no other spec's tickets move their counts. Every run repairs what the
 * spec takes away (the role, the disabled account). Synthetic only (CLAUDE.md §8).
 */
final class RealtimeBrowserSeeder extends Seeder
{
    public const COMPANY = 'Fixture Live A';

    public const OTHER_COMPANY = 'Fixture Live B';

    public function run(): void
    {
        $fixtures = new BrowserFixtureSeeder; // refuses to run outside local/testing/ci
        foreach (['one', 'two', 'limited', 'leaver'] as $name) {
            $user = $fixtures->authorizedScenarioAgent(self::COMPANY, "live-{$name}-fixture@fixture.example");
            User::query()->whereKey($user->getKey())->update(['name' => 'Live '.ucfirst($name), 'disabled_at' => null]);
        }
        app(OrganizationSeeder::class)->seed();

        // `limited` may see everything until the spec takes it away through the real door.
        $role = Role::query()->firstOrNew(['name' => 'Fixture Live Limited']);
        $role->fill([
            'color' => 'role-agent',
            'permissions' => ['tickets.view', 'conversations.view', 'tickets.reply'],
            'scopes' => ['tickets' => 'All', 'conversations' => 'All', 'customers' => 'All', 'reports' => 'All'],
        ])->save();
        User::query()->where('email', 'live-limited-fixture@fixture.example')->update(['role_id' => $role->getKey()]);

        $fixtures->authorizedScenarioAgent(self::OTHER_COMPANY, 'live-other-fixture@fixture.example');
        app(OrganizationSeeder::class)->seed();
    }
}
