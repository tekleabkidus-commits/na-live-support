<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/*
| Organization → Teams → "Remove from team" posted to an address that did not
| exist, and the screen swallowed the 404. The first test pins the cause.
*/

it('every address the Organization screen posts to is a real one', function (): void {
    $screen = (string) file_get_contents(resource_path('js/Pages/Admin/Org/Organization.vue'));
    preg_match_all('~[`\'"](/admin/organization/[^`\'"]+)[`\'"]~', $screen, $found);
    $posts = array_filter(array_unique($found[1]), fn (string $url): bool => ! str_ends_with($url, '/')); // a trailing slash is the start of a link to the delete page
    expect(count($posts))->toBeGreaterThan(5);

    foreach ($posts as $url) {
        $path = preg_replace('/\$\{[^}]+\}/', (string) Str::uuid7(), $url);
        try {
            $name = Route::getRoutes()->match(Request::create('https://localhost'.$path, 'POST'))->getName();
        } catch (Symfony\Component\HttpKernel\Exception\HttpException) {
            $name = null;
        }
        expect($name)->not->toBeNull("the screen posts to {$url}, which no route serves");
    }
});

it('removing takes that one person out of that one team, and records who did it', function (): void {
    $tenant = createTenant();
    [$actor, $gone, $stays] = asTenant($tenant, fn (): array => [
        grantPermissions(User::factory()->create(), ['org.queues.manage', 'org.teams.manage'], 'Teams Role'),
        User::factory()->create(), User::factory()->create(),
    ]);
    activateTenant($tenant);
    $teamId = (string) Str::uuid7();
    asTenant($tenant, function () use ($tenant, $teamId, $gone, $stays): void {
        DB::table('teams')->insert(['id' => $teamId, 'tenant_id' => $tenant->identifier(), 'name' => 'Fixture team']);
        foreach ([$gone, $stays] as $member) {
            DB::table('team_members')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $tenant->identifier(), 'team_id' => $teamId, 'user_id' => $member->identifier(), 'is_lead' => false]);
        }
    });

    $this->actingAs($actor, 'staff')
        ->postJson("https://localhost/admin/organization/teams/{$teamId}/members/remove", ['user_id' => $gone->identifier()])
        ->assertOk();

    asTenant($tenant, function () use ($teamId, $gone, $stays, $actor): void {
        expect(DB::table('team_members')->where('team_id', $teamId)->pluck('user_id')->all())->toBe([$stays->identifier()]);
        /** @var object{actor_id: string, payload: string} $entry */
        $entry = DB::table('audit_log')->where('action_key', 'org.team.member_removed')->first();
        expect($entry->actor_id)->toBe($actor->identifier())->and(json_encode($entry))->toContain($gone->identifier());
    });
});
