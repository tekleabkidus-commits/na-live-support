<?php

declare(strict_types=1);

use App\Support\Auth\Sessions\SessionLifetimePolicy;
use Carbon\CarbonImmutable;
use Inertia\Testing\AssertableInertia;

/*
 * Doc 07 SEC-03 (owner ruling 2026-12-29): a waiting reply that was written under an
 * EARLIER sign-in is not sent by itself. The browser cannot tell one sign-in from the
 * next on its own, so the inbox page is told: `sessionMark` is the same on every load
 * of one sign-in and different after a new one — for the same person too.
 */

/** The mark the inbox page gets for a sign-in that began at the given moment. */
function workspaceSessionMark(Tests\TestCase $test, App\Models\User $actor, CarbonImmutable $signedInAt): string
{
    $mark = '';
    $test->actingAs($actor, 'staff')
        ->withSession([
            SessionLifetimePolicy::ESTABLISHED_AT => $signedInAt->toIso8601String(),
            SessionLifetimePolicy::LAST_ACTIVITY_AT => CarbonImmutable::now()->toIso8601String(),
        ])
        ->get('https://localhost/inbox')
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page) use (&$mark): void {
            $page->component('Inbox/Workspace', false);
            $mark = (string) ($page->toArray()['props']['sessionMark'] ?? '');
        });

    return $mark;
}

it('SEC-03: the inbox page gets a sessionMark that is the same for one sign-in, different after a new sign-in, and gives away neither the session nor the person', function (): void {
    [$tenant, $tenantId, $conversation, $ticket, $actor] = composerSceneForMark();
    $first = CarbonImmutable::now()->subMinutes(30);
    $second = CarbonImmutable::now()->subMinutes(5);

    $markA = workspaceSessionMark($this, $actor, $first);
    $markAgain = workspaceSessionMark($this, $actor, $first);
    $markB = workspaceSessionMark($this, $actor, $second);

    expect($markA)->not->toBe('')
        ->and(strlen($markA))->toBeGreaterThanOrEqual(32)
        ->and($markAgain)->toBe($markA)
        ->and($markB)->not->toBe($markA)
        ->and($markA)->not->toContain($actor->identifier())
        ->and($markA)->not->toContain($first->toIso8601String())
        // Keyed: who knows the person and the sign-in time still cannot compute it.
        ->and($markA)->not->toBe(hash('sha256', 'inbox-session-mark|'.$actor->identifier().'|'.$first->toIso8601String()));
});

/** @return array{0: App\Models\Tenant, 1: string, 2: App\Models\Conversation, 3: App\Models\Ticket, 4: App\Models\User} */
function composerSceneForMark(): array
{
    [$tenant, $conversation, $ticket] = ticketFixture('open');
    activateTenant($tenant);
    $actor = inboxScopedActor('All', 'S31 Mark');
    grantPermissions($actor, ['tickets.view', 'conversations.view', 'views.manage', 'tickets.reply'], 'S31 Mark Role');

    return [$tenant, $tenant->identifier(), $conversation, $ticket, $actor];
}
