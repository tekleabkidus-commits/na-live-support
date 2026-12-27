<?php

declare(strict_types=1);

use App\Models\User;
use App\Support\Rbac\LandingPage;
use Illuminate\Support\Facades\Route;

/*
| Owner ruling 2026-12-27: after login a person lands on the inbox when they may
| open it, otherwise on the first page they may open. The Session 0 page is gone.
*/

/** @param list<string> $permissions */
function landingUser(array $permissions): User
{
    $tenant = createTenant();
    $user = asTenant($tenant, fn (): User => grantPermissions(User::factory()->create(), $permissions, 'Landing Role'));
    activateTenant($tenant);

    return $user;
}

/** @return list<array{uri: string, name: string, permission: string}> every staff GET door without a parameter */
function landingDoors(): array
{
    $doors = [];
    foreach (Route::getRoutes() as $route) {
        $keys = array_values(array_filter($route->gatherMiddleware(), fn ($m): bool => is_string($m) && str_starts_with($m, 'permission:')));
        if ($keys !== [] && in_array('GET', $route->methods(), true) && ! str_contains($route->uri(), '{') && in_array('auth:staff', $route->gatherMiddleware(), true)) {
            $doors[] = ['uri' => $route->uri(), 'name' => (string) $route->getName(), 'permission' => substr($keys[0], strlen('permission:'))];
        }
    }

    return $doors;
}

it('sends a guest to the login card, never to a page of its own', function (): void {
    $this->get('https://localhost/')->assertRedirect('https://localhost/login');
});

it('sends anyone who may open the inbox to the inbox, whatever else they may open', function (): void {
    $user = landingUser(['admin.users.manage', 'org.queues.manage', 'tickets.view', 'customers.view']);

    $this->actingAs($user, 'staff')->get('https://localhost/')->assertRedirect('https://localhost/inbox');
});

it('sends a person without the inbox to the first page they may open, and that page opens', function (string $page): void {
    $permission = collect(landingDoors())->firstWhere('name', $page)['permission'];
    $user = landingUser([$permission]);

    $landed = $this->actingAs($user, 'staff')->get('https://localhost/');
    $landed->assertRedirect();
    $this->actingAs($user, 'staff')->get((string) $landed->headers->get('Location'))->assertOk();
    expect($landed->headers->get('Location'))->not->toBe(route(LandingPage::FALLBACK));
})->with(LandingPage::PAGES);

it('sends a person with no page at all to their own Security page, and it opens', function (): void {
    $user = landingUser([]);

    $this->actingAs($user, 'staff')->get('https://localhost/')->assertRedirect('https://localhost/security');
    $this->actingAs($user, 'staff')->get('https://localhost/security')->assertOk();
});

it('leaves no staff page out: whoever may open a page never lands on the fallback', function (): void {
    $covered = array_map(fn (string $name): string => collect(landingDoors())->firstWhere('name', $name)['permission'], LandingPage::PAGES);
    $every = landingUser(array_values(array_unique(array_column(landingDoors(), 'permission'))));

    $pages = 0;
    foreach (landingDoors() as $door) {
        $answer = $this->actingAs($every, 'staff')->get('https://localhost/'.$door['uri']);
        if (! str_contains((string) $answer->headers->get('Content-Type'), 'text/html') || $answer->status() !== 200) {
            continue; // a data door or a redirect, not a page
        }
        $pages++;
        expect(in_array($door['permission'], $covered, true))->toBeTrue("/{$door['uri']} is a page, but LandingPage covers no page for {$door['permission']}");
    }
    expect($pages)->toBeGreaterThan(20);
});

it('finishes both kinds of sign-in at the front door', function (): void {
    $user = landingUser(['tickets.view']);
    $signIn = ['email' => $user->email, 'password' => 'password'];

    $this->get('https://localhost/login')->assertInertia(fn ($page) => $page->where('returnTo', '/'));
    $this->post('https://localhost/login', $signIn)->assertRedirect('https://localhost');
    $this->get('https://localhost/')->assertRedirect('https://localhost/inbox');
});
