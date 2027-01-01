<?php

declare(strict_types=1);

use App\Domain\Auth\Widget\WidgetVisitor;
use App\Models\User;
use App\Support\Tenancy\ChannelTenantBinding;
use Illuminate\Support\Facades\Broadcast;

/*
|------------------------------------------------------------------------------
| Channel authorization (Doc 01 T-05 — the socket binding)
|------------------------------------------------------------------------------
|
| Foundation owns the NAMESPACE ROOT and the binding; Doc 07 registers the
| concrete channels underneath it. Every tenant-addressed channel authorizes
| through ChannelTenantBinding: tenant from the authenticated user, never from
| the channel name, context + RLS bound on success (see the class docblock).
|
| The scaffolded App.Models.User.{id} channel is gone rather than fixed: it
| strict-compared a UUIDv7 auth identifier with (int) $id, which can never be
| true for this schema, and no frontend subscribes to it. Doc 07 re-registers
| per-user notification channels under the tenant namespace when it builds the
| agent workspace that listens to them.
|
*/

// `guards => ['staff']` became LOAD-BEARING with Doc 02 step 10, not
// decorative. Found by WidgetPartitionTest's staff-channel case: while the
// widget surface used Laravel's auth:widget, Authenticate::shouldUse made
// `widget` the request's DEFAULT guard, and an unpinned channel handed this
// callback a WidgetVisitor — which blew up on the User type declaration with
// a 500 where a refusal owes 403. The surface now authenticates without
// touching the default guard (AuthenticateWidgetVisitor), but the pin stays:
// it makes this channel's principal source EXPLICIT instead of inherited
// from whatever middleware ran first, which is the only shape under which
// BR-06's "regardless of any misconfiguration" holds at the socket layer.
Broadcast::channel('tenant.{tenantId}', function (User $user, string $tenantId): bool {
    return app(ChannelTenantBinding::class)->authorize($user, $tenantId);
}, ['guards' => ['staff']]);

/*
|------------------------------------------------------------------------------
| Visitor channels (Doc 02 FR-21 — "that visitor's own Reverb channels")
|------------------------------------------------------------------------------
|
| The namespace a visitor may enter, and the ONLY one: their own id under
| their own tenant. Doc 04/13 hang concrete conversation channels beneath
| this prefix; what Doc 02 pins is the authorization boundary.
|
| `guards => ['widget']` is BR-06 at the socket layer, both directions at
| once: this channel authenticates via the widget guard alone, so a staff
| session or bearer token presenting here retrieves no principal and is
| refused before the callback runs — and the staff channel above, which
| authenticates via the default staff guard, is equally unreachable with a
| visitor token. The callback's own checks make the visitor id and tenant in
| the channel NAME agree with the authenticated principal, so visitor A
| subscribing to visitor B's channel dies on comparison, not convention.
|
| The suffix wildcard exists so Doc 04/13's concrete channels (e.g.
| ….visitor.{id}.conversation) inherit this boundary automatically instead of
| re-deriving it per channel.
*/
Broadcast::channel('tenant.{tenantId}.visitor.{visitorId}.{suffix}', function (
    $principal,
    string $tenantId,
    string $visitorId,
): bool {
    return $principal instanceof WidgetVisitor
        && hash_equals($principal->tenantId, $tenantId)
        && hash_equals($principal->visitorId, $visitorId);
}, ['guards' => ['widget']]);

Broadcast::channel('tenant.{tenantId}.visitor.{visitorId}', function (
    $principal,
    string $tenantId,
    string $visitorId,
): bool {
    return $principal instanceof WidgetVisitor
        && hash_equals($principal->tenantId, $tenantId)
        && hash_equals($principal->visitorId, $visitorId);
}, ['guards' => ['widget']]);

/*
|------------------------------------------------------------------------------
| Conversation channels (Doc 04 FR-19/FR-25, T-06 — Doc 03 scope ON SUBSCRIBE)
|------------------------------------------------------------------------------
|
| The presence channel powering "who is viewing conversation X" (Doc 07's
| collision UX). Auth = Doc 02's tenant binding, then Doc 03's permission +
| scope through ConversationChannelGate — the export re-check's sibling,
| closing Doc 03 FR-06's Reverb half (Doc 04 inherited row 2). Every refusal
| is the same false: the socket layer explains nothing (C-10).
*/
Broadcast::channel('tenant.{tenantId}.conversation.{conversationId}', function (
    User $user,
    string $tenantId,
    string $conversationId,
): array|false {
    if (! app(ChannelTenantBinding::class)->authorize($user, $tenantId)) {
        return false;
    }

    return app(App\Domain\Conversations\Realtime\ConversationChannelGate::class)
        ->authorize($user, $conversationId);
}, ['guards' => ['staff']]);

// FR-25's user.{id} channel: mentions and assignments land here — a user may
// subscribe to exactly their own.
Broadcast::channel('tenant.{tenantId}.user.{userId}', function (
    User $user,
    string $tenantId,
    string $userId,
): bool {
    return app(ChannelTenantBinding::class)->authorize($user, $tenantId)
        && hash_equals($user->identifier(), $userId);
}, ['guards' => ['staff']]);

/*
|------------------------------------------------------------------------------
| Inbox view channels (Doc 07 T-02/SEC-01 — S07 step 3)
|------------------------------------------------------------------------------
|
| The view hash EMBEDS scope context server-side (ViewHash), so subscribing
| RE-AUTHORIZES by re-derivation: the gate recomputes what this viewer's hash
| would be NOW and compares — a scope change (Doc 03 FR-07) breaks the match
| and forces the resubscribe with pruned membership (the new hash's variant).
| Refusals are the same silent false as everywhere (C-10).
*/
Broadcast::channel('tenant.{tenantId}.view.{viewHash}', function (
    User $user,
    string $tenantId,
    string $viewHash,
): bool {
    return app(ChannelTenantBinding::class)->authorize($user, $tenantId)
        && app(App\Domain\Inbox\Realtime\ViewChannelGate::class)->authorize($user, $viewHash);
}, ['guards' => ['staff']]);

// The workspace topbar channel (FR-03 health indicator, FR-26 bell signals):
// any tickets.view holder of the tenant — the workspace's entry permission.
Broadcast::channel('tenant.{tenantId}.inbox', function (
    User $user,
    string $tenantId,
): bool {
    return app(ChannelTenantBinding::class)->authorize($user, $tenantId)
        && app(App\Domain\Inbox\Realtime\ViewChannelGate::class)->authorizeInbox($user);
}, ['guards' => ['staff']]);

/*
|------------------------------------------------------------------------------
| The supervisor channel (Doc 15 T-03, SEC-05)
|------------------------------------------------------------------------------
|
| "The live floor changed, version N": a number and nothing else, so nothing on it needs hiding.
| What a supervisor may see is decided at the door each screen then asks. The right is asked
| again at every subscription; a role change closes the connection (Doc 07 SEC-01).
*/
Broadcast::channel('tenant.{tenantId}.supervisor', function (User $user, string $tenantId): bool {
    return app(ChannelTenantBinding::class)->authorize($user, $tenantId)
        && app(App\Support\Rbac\CapabilityMapProvider::class)->verdictFor($user, 'reports.supervisor.live')->allowed;
}, ['guards' => ['staff']]);
