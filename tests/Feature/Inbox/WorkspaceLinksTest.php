<?php

declare(strict_types=1);

use App\Support\Rbac\PagePermission;
use App\Support\Rbac\WorkspaceLinks;

/*
|--------------------------------------------------------------------------
| Doc 07 FR-03 / FR-23 — the ways from the inbox to the other staff pages
|--------------------------------------------------------------------------
*/

it('every listed page opens for the person who sees its link, and a person without the permission sees none', function (): void {
    [$tenant] = ticketFixture('open');
    activateTenant($tenant);
    $links = app(WorkspaceLinks::class);
    $all = grantAllPermissions(ticketActor([], 'Links All'));
    $agent = ticketActor(['tickets.view', 'conversations.view', 'customers.view', 'macros.personal.manage'], 'Links Agent');

    expect(array_column($links->for($all), 'key'))->toBe(array_keys(WorkspaceLinks::ROWS))
        ->and(array_column($links->for($agent), 'key'))->toBe(['customers', 'kb', 'macros']);

    foreach ($links->for($agent) as $link) {
        $this->actingAs($agent, 'staff')->get('https://localhost'.$link['href'])->assertOk();
    }
});

it('a row leads to the first page of its area the person may open: each key alone opens what it promises', function (): void {
    [$tenant] = ticketFixture('open');
    activateTenant($tenant);
    foreach (WorkspaceLinks::ROWS as $key => $names) {
        foreach ($names as $name) {
            $person = ticketActor([app(PagePermission::class)->of($name)], 'Links '.$name);
            $row = collect(app(WorkspaceLinks::class)->for($person))->firstWhere('key', $key);
            expect($row['href'] ?? null)->toBe(route($name, absolute: false), $name)
                ->and($row['label'])->not->toContain('inbox.links');
        }
    }
});

it('the inbox page carries them', function (): void {
    [$tenant] = ticketFixture('open');
    activateTenant($tenant);
    $agent = ticketActor(['tickets.view', 'conversations.view', 'views.manage', 'customers.view'], 'Links Page');

    $this->actingAs($agent, 'staff')->get('https://localhost/inbox')->assertOk()
        ->assertInertia(fn ($page) => $page->where('links.0.href', '/customers')->has('links', 2)->where('can.tickets_create', false));
});
