<?php

declare(strict_types=1);

use App\Domain\Conversations\Adapters\AdapterRegistry;
use App\Domain\Conversations\Adapters\Capabilities;
use App\Domain\Conversations\Adapters\ReplyWindow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Support\Adapters\FakeChannelAdapter;

/*
|--------------------------------------------------------------------------
| S07 step 11 — the composer's doors: STRUCTURAL mode safety (FR-17/BR-02 —
| the Doc 04 AC-04 integration re-proof, sabotage #14's target), FR-21's
| reply-then-transition order with reply-stays-sent, Doc 06 EC-08's prompt
| (the closing row), FR-22 drafts (EC-06 conflict + clear-on-send).
|--------------------------------------------------------------------------
*/

function composerScene(string $status = 'open'): array
{
    [$tenant, $conversation, $ticket] = ticketFixture($status);
    $tenantId = $tenant->identifier();
    runListProjector(inboxSeedEvent('ticket.created', [
        'tenant_id' => $tenantId, 'ticket_id' => $ticket->identifier(),
        'conversation_id' => $conversation->identifier(), 'customer_id' => $ticket->customer_id,
        'source' => 'agent', 'actor_type' => 'agent', 'actor_id' => null,
    ]));
    // The compose path resolves the channel adapter (Doc 04's registry) —
    // register fakechan exactly as the outbound-pipeline suite does.
    $registry = app(AdapterRegistry::class);
    if (! in_array('fakechan', $registry->channels(), true)) {
        $registry->register('fakechan', new FakeChannelAdapter(new Capabilities(
            maxText: 4096, mediaTypes: ['photo'], supportsTyping: false,
            supportsEdit: false, supportsDelete: false, supportsButtons: false,
            replyWindow: ReplyWindow::none(),
        )), 'webchat-in', 'webchat-out');
    }
    activateTenant($tenant);
    $actor = inboxScopedActor('All', 'S11 Composer');
    grantPermissions($actor, ['tickets.view', 'conversations.view', 'views.manage', 'tickets.reply', 'tickets.note', 'tickets.status.change', 'tickets.reopen'], 'S11 Composer Role');

    return [$tenant, $tenantId, $conversation, $ticket, $actor];
}

it('MODE SAFETY IS STRUCTURAL (AC-05\'s integration half, the Doc 04 AC-04 re-proof): the note door writes kind=note/is_internal with NO delivery lifecycle and NO outbound event; the reply door CANNOT carry a note (sabotage #14 red here)', function (): void {
    [$tenant, $tenantId, $conversation, $ticket, $actor] = composerScene();

    $note = $this->actingAs($actor, 'staff')->postJson(
        'https://localhost/inbox/thread/'.$conversation->identifier().'/note',
        ['body' => 'internal only — @colleague check the batch'],
    );
    $note->assertStatus(201);

    asTenant($tenant, function () use ($note): void {
        /** @var object{kind: string, is_internal: bool, delivery_state: string|null, direction: string} $row */
        $row = DB::table('messages')->where('id', $note->json('message_id'))->first(['kind', 'is_internal', 'delivery_state', 'direction']);
        expect($row->kind)->toBe('note')
            ->and((bool) $row->is_internal)->toBeTrue()
            ->and($row->delivery_state)->toBeNull('a NOTE grew a delivery lifecycle — the adapter path is reachable (N-04 violated)');

        // ZERO outbound events for the note: nothing queued toward any
        // adapter (the AC-04 bar, asserted at the outbox).
        expect(DB::table('outbox')->where('name', 'message.queued')->where('payload->message_id', $note->json('message_id'))->count())
            ->toBe(0, 'a note reached the outbound event path');
    });
});

it('FR-21: send-and-set-status executes reply THEN transition in order; a REJECTED transition leaves the reply SENT and reports transition_rejected (B12-A01 AC-05\'s rollback + one-tap retry)', function (): void {
    [$tenant, $tenantId, $conversation, $ticket, $actor] = composerScene();

    // Happy half: send & pending-customer (open→pending_customer, legal).
    $sent = $this->actingAs($actor, 'staff')->postJson(
        'https://localhost/inbox/thread/'.$conversation->identifier().'/reply',
        ['body' => 'Need your account number.', 'then' => 'pending_customer'],
    );
    $sent->assertStatus(201);
    expect($sent->json('transition.ok'))->toBeTrue();
    asTenant($tenant, function () use ($ticket): void {
        expect(DB::table('tickets')->where('id', $ticket->identifier())->value('status'))->toBe('pending_customer');
    });

    // Rejection half: pending_customer → resolved is NOT an edge of the
    // frozen matrix — the reply must STAY SENT, the refusal reported.
    $second = $this->actingAs($actor, 'staff')->postJson(
        'https://localhost/inbox/thread/'.$conversation->identifier().'/reply',
        ['body' => 'One more thing…', 'then' => 'resolve'],
    );
    $second->assertStatus(201);
    expect($second->json('transition.ok'))->toBeFalse()
        ->and($second->json('transition.code'))->toBe('transition_rejected');
    asTenant($tenant, function () use ($second, $ticket): void {
        expect(DB::table('messages')->where('id', $second->json('message_id'))->exists())->toBeTrue('the reply was rolled back with the transition — FR-21 forbids that');
        expect(DB::table('tickets')->where('id', $ticket->identifier())->value('status'))->toBe('pending_customer', 'the rejected transition still moved the ticket');
    });

    // B12-A01 AC-05's one-tap retry door: a LEGAL edge lands
    // (pending_customer → open, the matrix's own row), and the refusal
    // path answers 422 transition_rejected for the illegal one.
    $illegalRetry = $this->actingAs($actor, 'staff')->postJson(
        'https://localhost/inbox/thread/'.$conversation->identifier().'/transition',
        ['to' => 'resolve'],
    );
    $illegalRetry->assertStatus(422);
    expect($illegalRetry->json('code'))->toBe('transition_rejected');

    $retry = $this->actingAs($actor, 'staff')->postJson(
        'https://localhost/inbox/thread/'.$conversation->identifier().'/transition',
        ['to' => 'open'],
    );
    $retry->assertOk();
});

it('"Open" on a resolved ticket while the chat has a NEW open ticket: the same clear sentence as at the other doors, and nothing changes', function (): void {
    [$tenant, $tenantId, $conversation, $ticket, $actor] = composerScene('resolved');
    asTenant($tenant, fn () => inboxTicketRow($tenantId, $conversation->refresh(), 'open'));

    foreach (['en', 'am'] as $language) {
        asTenant($tenant, fn () => $actor->forceFill(['locale' => $language])->save());
        $answer = $this->actingAs($actor, 'staff')->withHeader('Accept-Language', $language)
            ->postJson('https://localhost/inbox/thread/'.$conversation->identifier().'/transition', ['to' => 'open', 'ticket_id' => $ticket->identifier()])
            ->assertStatus(422)->assertJsonPath('refusal_code', 'open_ticket_exists');
        expect($answer->json('detail'))->toBe(trans('tickets.fail.open_ticket_exists', [], $language));
    }
    asTenant($tenant, fn () => expect(DB::table('tickets')->where('id', $ticket->identifier())->value('status'))->toBe('resolved'));
});

it('Doc 06 EC-08 (the closing row\'s prompt): replying on a RESOLVED ticket answers 409 reopen_confirmation_required; confirmed → reopens through the SOLE writer, then sends', function (): void {
    [$tenant, $tenantId, $conversation, $ticket, $actor] = composerScene('resolved');

    $unconfirmed = $this->actingAs($actor, 'staff')->postJson(
        'https://localhost/inbox/thread/'.$conversation->identifier().'/reply',
        ['body' => 'Following up'],
    );
    $unconfirmed->assertStatus(409);
    expect($unconfirmed->json('code'))->toBe('reopen_confirmation_required');
    asTenant($tenant, function () use ($ticket): void {
        expect(DB::table('tickets')->where('id', $ticket->identifier())->value('status'))->toBe('resolved', 'the unconfirmed prompt still moved the ticket');
    });

    $confirmed = $this->actingAs($actor, 'staff')->postJson(
        'https://localhost/inbox/thread/'.$conversation->identifier().'/reply',
        ['body' => 'Following up', 'confirm_reopen' => true],
    );
    $confirmed->assertStatus(201);
    asTenant($tenant, function () use ($ticket): void {
        expect(DB::table('tickets')->where('id', $ticket->identifier())->value('status'))->toBe('open', 'the confirmed reopen did not land through the sole writer');
    });
});

it('FR-22 drafts: save round-trips; the send CLEARS the draft (tombstone); EC-12\'s key is the CONVERSATION (survives ticket merges by construction)', function (): void {
    [$tenant, $tenantId, $conversation, $ticket, $actor] = composerScene();

    $saved = $this->actingAs($actor, 'staff')->patchJson(
        'https://localhost/inbox/thread/'.$conversation->identifier().'/draft',
        ['body' => 'half-typed thought'],
    );
    $saved->assertOk();

    asTenant($tenant, function () use ($actor, $conversation): void {
        expect(DB::table('message_drafts')->where('user_id', $actor->identifier())->where('conversation_id', $conversation->identifier())->whereNull('cleared_at')->exists())->toBeTrue();
    });

    // The READ half (step 14): the composer's hydration door hands the row
    // back — DraftStore's restore contract made visible.
    $restored = $this->actingAs($actor, 'staff')->getJson(
        'https://localhost/inbox/thread/'.$conversation->identifier().'/draft',
    );
    $restored->assertOk();
    expect($restored->json('body'))->toBe('half-typed thought');
    expect($restored->json('updated_at'))->not->toBeNull();

    $this->actingAs($actor, 'staff')->postJson(
        'https://localhost/inbox/thread/'.$conversation->identifier().'/reply',
        ['body' => 'the real reply'],
    )->assertStatus(201);

    asTenant($tenant, function () use ($actor, $conversation): void {
        expect(DB::table('message_drafts')->where('user_id', $actor->identifier())->where('conversation_id', $conversation->identifier())->whereNull('cleared_at')->exists())
            ->toBeFalse('the send did not tombstone the draft (FR-22)');
    });

    // After the tombstone the read door hands back NOTHING — a cleared
    // draft never resurrects into the composer.
    $cleared = $this->actingAs($actor, 'staff')->getJson(
        'https://localhost/inbox/thread/'.$conversation->identifier().'/draft',
    );
    $cleared->assertOk();
    expect($cleared->json('body'))->toBeNull();

    // RE-DRAFT AFTER SEND (the merge journey's discovery): typing again in
    // the SAME conversation must UN-tombstone the reused row — DraftStore
    // writes cleared_at=null, and the read door must hand the body back.
    $again = $this->actingAs($actor, 'staff')->patchJson(
        'https://localhost/inbox/thread/'.$conversation->identifier().'/draft',
        ['body' => 'second thought after sending'],
    );
    $again->assertOk();
    $restoredAgain = $this->actingAs($actor, 'staff')->getJson(
        'https://localhost/inbox/thread/'.$conversation->identifier().'/draft',
    );
    expect($restoredAgain->json('body'))->toBe(
        'second thought after sending',
        'the reused row stayed tombstoned — save() never cleared cleared_at (the model drops it from fill)',
    );
});

it('FR-05/BR-03 (ruling (c), step 14): a staff reply through the door IMPLICITLY CLAIMS the unassigned ticket via the owning service — visible in the payload, inert on an already-held ticket, inert without tickets.assign_self, and OFF with the tenant toggle (the reply standing every time)', function (): void {
    // Actors are created up front — ambient tenant context does not survive
    // the HTTP request cycles below (the file's standing pattern).
    [$tenant, $tenantId, $conversation, $ticket] = composerScene();
    $claimer = inboxScopedActor('All', 'S14 Claimer');
    grantPermissions($claimer, ['tickets.view', 'conversations.view', 'tickets.reply', 'tickets.assign_self'], 'S14 Claimer Role');
    $second = inboxScopedActor('All', 'S14 Second');
    grantPermissions($second, ['tickets.view', 'conversations.view', 'tickets.reply', 'tickets.assign_self'], 'S14 Second Role');

    // (1) The first public reply claims — through AssignTicket's own write,
    // so the ticket.assigned event rides the outbox like any assignment.
    $reply = $this->actingAs($claimer, 'staff')->postJson(
        'https://localhost/inbox/thread/'.$conversation->identifier().'/reply',
        ['body' => 'On it — the first reply claims.'],
    );
    $reply->assertStatus(201);
    expect($reply->json('implicit_claim'))->toBeTrue();
    asTenant($tenant, function () use ($ticket, $claimer): void {
        expect(DB::table('tickets')->where('id', $ticket->identifier())->value('assignee_id'))
            ->toBe($claimer->identifier(), 'the reply did not claim (FR-05/BR-03)');
        expect(DB::table('outbox')->where('name', 'ticket.assigned')
            ->where('payload->ticket_id', $ticket->identifier())->count())
            ->toBeGreaterThan(0, 'the implicit claim bypassed the owning service (no ticket.assigned event)');
    });

    // (2) A second replier's reply leaves the held ticket exactly as held.
    $again = $this->actingAs($second, 'staff')->postJson(
        'https://localhost/inbox/thread/'.$conversation->identifier().'/reply',
        ['body' => 'Adding context — not stealing it.'],
    );
    $again->assertStatus(201);
    expect($again->json('implicit_claim'))->toBeFalse();
    asTenant($tenant, function () use ($ticket, $claimer): void {
        expect(DB::table('tickets')->where('id', $ticket->identifier())->value('assignee_id'))
            ->toBe($claimer->identifier(), 'a later reply moved an existing assignment');
    });

    // (3) Without tickets.assign_self the reply stands and no claim happens
    // (the scene actor's grant set deliberately lacks it).
    [$tenant2, , $conversation2, $ticket2, $plainActor] = composerScene();
    $claimer2 = inboxScopedActor('All', 'S14 Toggled Claimer');
    grantPermissions($claimer2, ['tickets.view', 'conversations.view', 'tickets.reply', 'tickets.assign_self'], 'S14 Toggled Role');
    $noPerm = $this->actingAs($plainActor, 'staff')->postJson(
        'https://localhost/inbox/thread/'.$conversation2->identifier().'/reply',
        ['body' => 'Reply without the claim capability.'],
    );
    $noPerm->assertStatus(201);
    expect($noPerm->json('implicit_claim'))->toBeFalse();
    asTenant($tenant2, function () use ($ticket2): void {
        expect(DB::table('tickets')->where('id', $ticket2->identifier())->value('assignee_id'))->toBeNull();
    });

    // (4) R-04's per-tenant toggle: off → the reply still sends, the claim
    // does not (the service's own gate, exercised through the door).
    asTenant($tenant2, function (): void {
        app(App\Support\Settings\SettingsRepository::class)->set('tickets.implicit_claim', false);
    });
    $toggled = $this->actingAs($claimer2, 'staff')->postJson(
        'https://localhost/inbox/thread/'.$conversation2->identifier().'/reply',
        ['body' => 'Strict dispatch — replies never claim here.'],
    );
    $toggled->assertStatus(201);
    expect($toggled->json('implicit_claim'))->toBeFalse();
    asTenant($tenant2, function () use ($ticket2): void {
        expect(DB::table('tickets')->where('id', $ticket2->identifier())->value('assignee_id'))->toBeNull();
    });
});

it('A-37 (the D8 guard ruling), BOTH DIRECTIONS EXECUTED: a same-state transition through the REAL declared route is EC-07\'s success-noop — 200, noop:true, no audit row, and the verifier PASSES on the causal declaration; an UNDECLARED missing audit still THROWS (the teeth, tested not asserted)', function (): void {
    [$tenant, $tenantId, $conversation, $ticket, $actor] = composerScene('open');

    // Direction 1: the declared noop passes the guarded route. The ticket is
    // already open; asking for open again is EC-07's documented success.
    $before = 0;
    asTenant($tenant, function () use (&$before): void {
        $before = (int) DB::table('audit_log')->where('action_key', 'ticket.status_changed')->count();
    });
    $response = $this->actingAs($actor, 'staff')->postJson(
        'https://localhost/inbox/thread/'.$conversation->identifier().'/transition',
        ['to' => 'open'],
    );
    $response->assertOk();
    expect($response->json('noop'))->toBeTrue()
        ->and($response->json('ok'))->toBeTrue();
    asTenant($tenant, function () use ($before): void {
        expect((int) DB::table('audit_log')->where('action_key', 'ticket.status_changed')->count())
            ->toBe($before, 'EC-07: a noop wrote an audit row — "no error, no event, no audit entry" broken');
    });

    // Direction 2 — THE TEETH: a route that declares the audit action,
    // writes nothing, and does NOT declare a noop still throws. A bespoke
    // test route through the real middleware, nothing mocked.
    Illuminate\Support\Facades\Route::post('_test/a37-undeclared', fn () => response()->json(['ok' => true]))
        ->middleware(['web', 'auth:staff', App\Http\Middleware\DeclareAuditAction::class.':ticket.status_changed']);

    $this->expectException(LogicException::class);
    $this->withoutExceptionHandling()->actingAs($actor, 'staff')
        ->postJson('https://localhost/_test/a37-undeclared');
});

/*
|--------------------------------------------------------------------------
| TWO LIVE TICKETS IN ONE CHAT (Doc 06 FR-21's split; ADR 0045): the status belongs to the
| ticket the page names. Without a name: the newest live one of the chat, as before.
|--------------------------------------------------------------------------
*/

/** A second live ticket of the same chat, newer than the first. */
function secondLiveTicket(string $tenantId, App\Models\Conversation $conversation, bool $listed = true): App\Models\Ticket
{
    $id = (string) Str::uuid7();
    DB::table('tickets')->insert([
        'id' => $id, 'tenant_id' => $tenantId, 'conversation_id' => $conversation->identifier(), 'customer_id' => $conversation->customer_id,
        'number' => random_int(1, 2_000_000_000), 'status' => 'open', 'priority' => 'normal', 'source' => 'agent', 'linked_work' => true,
    ]);
    if ($listed) {
        app(App\Domain\Inbox\ReadModels\ListProjector::class)->recomputeTicket($id);
    }

    return App\Models\Ticket::query()->findOrFail($id);
}

it('the status door changes the ticket it is told, and without one the newest live ticket', function (): void {
    [$tenant, $tenantId, $conversation, $older, $actor] = composerScene();
    $newer = secondLiveTicket($tenantId, $conversation);
    activateTenant($tenant);
    $states = fn (): array => asTenant($tenant, fn (): array => [$older->refresh()->status, $newer->refresh()->status]);

    composerDoorPost($this, $actor, $conversation, 'transition', ['to' => 'pending_customer', 'ticket_id' => $older->identifier()])->assertOk();
    expect($states())->toBe(['pending_customer', 'open']);

    composerDoorPost($this, $actor, $conversation, 'transition', ['to' => 'pending_customer'])->assertOk();
    expect($states())->toBe(['pending_customer', 'pending_customer']);
});

it('the status door: a ticket that is closed meanwhile is refused, and the other one of the chat is left alone', function (): void {
    [$tenant, $tenantId, $conversation, $older, $actor] = composerScene('closed');
    $newer = secondLiveTicket($tenantId, $conversation);
    activateTenant($tenant);

    composerDoorPost($this, $actor, $conversation, 'transition', ['to' => 'pending_customer', 'ticket_id' => $older->identifier()])->assertStatus(422);
    composerDoorPost($this, $actor, $conversation, 'transition', ['to' => 'open', 'ticket_id' => $older->identifier()])
        ->assertStatus(422)->assertJsonPath('refusal_code', 'reopen_reason_required');
    expect(asTenant($tenant, fn (): array => [$older->refresh()->status, $newer->refresh()->status]))->toBe(['closed', 'open']);
});

it('C-10: the status door answers a ticket of another chat, outside the scope, of another company or that never was in one and the same way, with one line each', function (): void {
    [$foreign, , , $foreignTicket] = composerScene();
    [$tenant, $tenantId, $conversation, $own, $actor] = composerScene();
    $outside = secondLiveTicket($tenantId, $conversation); // nobody's
    $own->forceFill(['assignee_id' => $actor->identifier()])->save();
    app(App\Domain\Inbox\ReadModels\ListProjector::class)->recomputeTicket($own->identifier());
    $chat = anchoredConversation($tenantId, $conversation->customer_id, 'other-chat');
    $elsewhere = secondLiveTicket($tenantId, App\Models\Conversation::query()->findOrFail($chat));
    $actor->role()->first()?->forceFill(['scopes' => ['tickets' => 'Own', 'conversations' => 'All', 'customers' => 'All', 'reports' => 'All']])->save();
    app(App\Support\Rbac\CapabilityCacheInvalidator::class)->forgetUser($actor);
    activateTenant($tenant);
    composerDoorPost($this, $actor, $conversation, 'transition', ['to' => 'open', 'ticket_id' => $own->identifier()])->assertOk(); // the scene: this one is theirs

    // Not named: their own one, although the other is the newest live one of the chat.
    composerDoorPost($this, $actor, $conversation, 'transition', ['to' => 'pending_customer'])->assertOk();
    expect(asTenant($tenant, fn (): array => [$own->refresh()->status, $outside->refresh()->status]))->toBe(['pending_customer', 'open']);
    composerDoorPost($this, $actor, $conversation, 'transition', ['to' => 'open'])->assertOk();
    composerDoorPost($this, $actor, $conversation, 'reply', ['body' => 'Done.', 'then' => 'resolve'])->assertStatus(201)->assertJsonPath('transition.ok', true);
    expect(asTenant($tenant, fn (): array => [$own->refresh()->status, $outside->refresh()->status]))->toBe(['resolved', 'open']);

    $answers = [];
    foreach ([$elsewhere->identifier(), $outside->identifier(), $foreignTicket->identifier(), (string) Str::uuid7()] as $id) {
        $lines = 0;
        Log::listen(function (Illuminate\Log\Events\MessageLogged $line) use (&$lines): void {
            $lines += ($line->context['metric'] ?? null) === 'security.cross_tenant_probe' ? 1 : 0;
        });
        $answer = composerDoorPost($this, $actor, $conversation, 'transition', ['to' => 'pending_customer', 'ticket_id' => $id])->assertStatus(404);
        $answers[] = [collect($answer->json())->except('trace_id')->all(), $lines];
        Event::forget(Illuminate\Log\Events\MessageLogged::class);
    }
    expect(array_unique($answers, SORT_REGULAR))->toHaveCount(1)->and($answers[0][1])->toBe(1);
    expect(asTenant($tenant, fn (): array => [$outside->refresh()->status, $elsewhere->refresh()->status]))->toBe(['open', 'open']);
});

it('send-and-set-status changes the ticket it is told; one that cannot be found leaves the reply sent and says so', function (): void {
    [$tenant, $tenantId, $conversation, $older, $actor] = composerScene();
    $newer = secondLiveTicket($tenantId, $conversation);
    activateTenant($tenant);
    $states = fn (): array => asTenant($tenant, fn (): array => [$older->refresh()->status, $newer->refresh()->status]);

    $send = ['body' => 'Done for the first one.', 'then' => 'resolve', 'ticket_id' => $older->identifier(), 'idempotency_key' => 'two-tickets-1'];
    composerDoorPost($this, $actor, $conversation, 'reply', $send)->assertStatus(201)->assertJsonPath('transition.ok', true);
    expect($states())->toBe(['resolved', 'open']);
    // The same send again: the truth about THAT ticket.
    composerDoorPost($this, $actor, $conversation, 'reply', $send)->assertStatus(201)
        ->assertJsonPath('replayed', true)->assertJsonPath('transition', ['ok' => true, 'to' => 'resolved']);

    // Not found: said on the first answer and on its repeat, each with the one line of C-10.
    $lines = 0;
    Log::listen(function (Illuminate\Log\Events\MessageLogged $line) use (&$lines): void {
        $lines += ($line->context['metric'] ?? null) === 'security.cross_tenant_probe' ? 1 : 0;
    });
    $send = ['body' => 'And this.', 'then' => 'resolve', 'ticket_id' => (string) Str::uuid7(), 'idempotency_key' => 'two-tickets-2'];
    foreach ([false, true] as $repeat => $replayed) {
        $answer = composerDoorPost($this, $actor, $conversation, 'reply', $send)->assertStatus(201)->assertJsonPath('replayed', $replayed)
            ->assertJsonPath('transition.ok', false)->assertJsonPath('transition.code', 'transition_rejected');
        expect($answer->json('message_id'))->toBeString()->and($lines)->toBe($repeat + 1);
    }
    Event::forget(Illuminate\Log\Events\MessageLogged::class);
    expect($states())->toBe(['resolved', 'open']);
});

it('Doc 06 EC-08 with "and resolve": the ticket that is opened again is the one that is resolved after the reply', function (): void {
    [$tenant, $tenantId, $conversation, $older, $actor] = composerScene();
    $newer = secondLiveTicket($tenantId, $conversation);
    activateTenant($tenant);
    foreach ([$older, $newer] as $ticket) {
        composerDoorPost($this, $actor, $conversation, 'transition', ['to' => 'resolve', 'ticket_id' => $ticket->identifier()])->assertOk();
    }
    $seen = fn (): array => asTenant($tenant, fn (): array => collect([$older, $newer])->map(fn ($ticket): array => [$ticket->refresh()->status, $ticket->reopened_count])->all());

    $send = ['body' => 'One more thing.', 'then' => 'resolve', 'ticket_id' => $older->identifier()];
    composerDoorPost($this, $actor, $conversation, 'reply', $send)->assertStatus(409);
    composerDoorPost($this, $actor, $conversation, 'reply', [...$send, 'confirm_reopen' => true])->assertStatus(201)->assertJsonPath('transition.ok', true);
    expect($seen())->toBe([['resolved', 1], ['resolved', 0]]);
});

/** One chat: $own is the agent's, $outside is nobody's and newer; the agent sees their own tickets only. */
function chatWithATicketOutsideTheScope(string $own, string $outside): array
{
    [$tenant, $tenantId, $conversation, $mine, $actor] = composerScene();
    $actor = inboxScopedActor('All', 'S11 Own Scope');
    grantPermissions($actor, ['tickets.view', 'conversations.view', 'tickets.reply', 'tickets.status.change', 'tickets.reopen', 'tickets.assign_self'], 'S11 Own Scope Role');
    $other = secondLiveTicket($tenantId, $conversation);
    $mine->forceFill(['assignee_id' => $actor->identifier(), 'status' => $own])->save();
    $other->forceFill(['status' => $outside])->save();
    $live = collect([$mine, $other])->first(fn (App\Models\Ticket $ticket): bool => $ticket->status === 'open');
    $conversation->forceFill(['open_ticket_id' => $live?->identifier()])->save();
    foreach ([$mine, $other] as $ticket) {
        app(App\Domain\Inbox\ReadModels\ListProjector::class)->recomputeTicket($ticket->identifier());
    }
    $actor->role()->first()?->forceFill(['scopes' => ['tickets' => 'Own', 'conversations' => 'All', 'customers' => 'All', 'reports' => 'All']])->save();
    app(App\Support\Rbac\CapabilityCacheInvalidator::class)->forgetUser($actor);
    activateTenant($tenant);

    return [$tenant, $conversation, $mine, $other, $actor];
}

/** What a reply did to a ticket, and whether anything about it was written. */
function ticketTraces(App\Models\Tenant $tenant, App\Models\Ticket $ticket): array
{
    return asTenant($tenant, fn (): array => [
        $ticket->refresh()->status, $ticket->assignee_id, $ticket->reopened_count,
        DB::table('outbox')->where('payload->ticket_id', $ticket->identifier())->count(),
        DB::table('audit_log')->where('entity_id', $ticket->identifier())->count(),
    ]);
}

it('C-10: a plain reply touches and names no ticket outside the scope, whatever the own one is — the reply is sent', function (string $own): void {
    [$tenant, $conversation, , $other, $actor] = chatWithATicketOutsideTheScope($own, 'open');
    $before = ticketTraces($tenant, $other);

    $lines = 0;
    Log::listen(function (Illuminate\Log\Events\MessageLogged $line) use (&$lines): void {
        $lines += ($line->context['metric'] ?? null) === 'security.cross_tenant_probe' ? 1 : 0;
    });
    foreach ([[], ['ticket_id' => $other->identifier()]] as $named) {
        $answer = composerDoorPost($this, $actor, $conversation, 'reply', ['body' => 'A plain reply.', ...$named])
            ->assertStatus(201)->assertJsonPath('implicit_claim', false)->assertJsonPath('transition', null);
        expect((string) $answer->getContent())->not->toContain($other->identifier())->not->toContain((string) $other->number);
        activateTenant($tenant);
    }
    Event::forget(Illuminate\Log\Events\MessageLogged::class);
    // A ticket that is named and cannot be found is counted, as in the other doors.
    expect($lines)->toBe(1)
        ->and(ticketTraces($tenant, $other))->toBe($before);
})->with(['open', 'resolved', 'closed']);

it('Doc 06 EC-08: when no ticket of the chat is live, the question and the reopening are about the ticket inside the scope', function (): void {
    [$tenant, $conversation, $mine, $other, $actor] = chatWithATicketOutsideTheScope('resolved', 'resolved');
    $before = ticketTraces($tenant, $other);

    composerDoorPost($this, $actor, $conversation, 'reply', ['body' => 'One more thing.'])->assertStatus(409);
    activateTenant($tenant);
    composerDoorPost($this, $actor, $conversation, 'reply', ['body' => 'One more thing.', 'confirm_reopen' => true])->assertStatus(201);

    expect(ticketTraces($tenant, $other))->toBe($before)
        ->and(ticketTraces($tenant, $mine)[0])->toBe('open');
});

it('Doc 06 EC-08: a ticket that comes alive while the agent answers the question - the reply is sent, and nothing is said about that ticket', function (): void {
    [$tenant, $conversation, $mine, $other, $actor] = chatWithATicketOutsideTheScope('resolved', 'resolved');
    $moved = false;
    DB::listen(function ($query) use ($conversation, $other, &$moved): void {
        // Between the look at the chat's tickets and the reopening.
        if (! $moved && str_contains($query->sql, 'select exists') && str_contains($query->sql, '"tickets"')) {
            $moved = true;
            $conversation->forceFill(['open_ticket_id' => $other->identifier()])->save();
        }
    });

    $answer = composerDoorPost($this, $actor, $conversation, 'reply', ['body' => 'One more thing.', 'confirm_reopen' => true])->assertStatus(201);

    expect($moved)->toBeTrue()
        ->and((string) $answer->getContent())->not->toContain($other->identifier())
        ->and(ticketTraces($tenant, $mine)[0])->toBe('resolved')
        ->and(ticketTraces($tenant, $other)[0])->toBe('resolved');
});

it('Doc 06 EC-08: a resolved ticket outside the scope asks nothing when the own one is closed', function (): void {
    [$tenant, $conversation, , $other, $actor] = chatWithATicketOutsideTheScope('closed', 'resolved');
    $before = ticketTraces($tenant, $other);

    composerDoorPost($this, $actor, $conversation, 'reply', ['body' => 'A plain reply.'])->assertStatus(201);

    expect(ticketTraces($tenant, $other))->toBe($before);
});

it('ADR 0045: with a ticket on the page that is not live, a plain reply claims nothing, also not the live one without an owner', function (string $status): void {
    [$tenant, $tenantId, $conversation, $shown] = composerScene($status);
    $actor = inboxScopedActor('All', 'S11 Page Claimer');
    grantPermissions($actor, ['tickets.view', 'conversations.view', 'tickets.reply', 'tickets.assign_self'], 'S11 Page Claimer Role');
    $live = secondLiveTicket($tenantId, $conversation);
    activateTenant($tenant);

    composerDoorPost($this, $actor, $conversation, 'reply', ['body' => 'One word more.', 'ticket_id' => $shown->identifier()])
        ->assertStatus(201)->assertJsonPath('implicit_claim', false);

    expect(asTenant($tenant, fn (): array => [$shown->refresh()->status, $shown->assignee_id, $live->refresh()->assignee_id]))->toBe([$status, null, null]);
})->with(['resolved', 'closed']);

it('Doc 06 FR-05: a plain reply claims the ticket on the page, not the newer one of the same chat', function (): void {
    [$tenant, $tenantId, $conversation, $older] = composerScene();
    $actor = inboxScopedActor('All', 'S11 Page Claimer');
    grantPermissions($actor, ['tickets.view', 'conversations.view', 'tickets.reply', 'tickets.assign_self'], 'S11 Page Claimer Role');
    $newer = secondLiveTicket($tenantId, $conversation);
    activateTenant($tenant);

    composerDoorPost($this, $actor, $conversation, 'reply', ['body' => 'On it.', 'ticket_id' => $older->identifier()])
        ->assertStatus(201)->assertJsonPath('implicit_claim', true);

    expect(asTenant($tenant, fn (): array => [$older->refresh()->assignee_id, $newer->refresh()->assignee_id]))->toBe([$actor->identifier(), null]);
});

it('the status door knows a ticket whose list row is not written yet, as the panel does', function (bool $named): void {
    [$tenant, $tenantId, $conversation, $older, $actor] = composerScene('closed');
    $newer = secondLiveTicket($tenantId, $conversation, listed: false);
    activateTenant($tenant);

    composerDoorPost($this, $actor, $conversation, 'transition', ['to' => 'pending_customer', ...($named ? ['ticket_id' => $newer->identifier()] : [])])->assertOk();
    expect(asTenant($tenant, fn (): array => [$older->refresh()->status, $newer->refresh()->status]))->toBe(['closed', 'pending_customer']);
})->with(['named' => true, 'not named' => false]);

/*
|--------------------------------------------------------------------------
| A REPEATED send (Doc 07 FR-29, Doc 04 T-03; owner rulings 2026-12-29).
| The page sends again under the SAME key when it never got the answer.
| The message did arrive: the repeat is answered with it and changes nothing.
|--------------------------------------------------------------------------
*/

/** Posts to a composer door as the given staff user. */
function composerDoorPost(Tests\TestCase $test, App\Models\User $actor, App\Models\Conversation $conversation, string $door, array $payload): Illuminate\Testing\TestResponse
{
    return $test->actingAs($actor, 'staff')->postJson('https://localhost/inbox/thread/'.$conversation->identifier().'/'.$door, $payload);
}

/** @return array{messages: int, outbox: int, audit: int} */
function composerWrites(App\Models\Tenant $tenant, string $auditAction = 'ticket.status_changed'): array
{
    $counts = ['messages' => 0, 'outbox' => 0, 'audit' => 0];
    asTenant($tenant, function () use (&$counts, $auditAction): void {
        $counts = [
            'messages' => (int) DB::table('messages')->count(),
            'outbox' => (int) DB::table('outbox')->count(),
            'audit' => (int) DB::table('audit_log')->where('action_key', $auditAction)->count(),
        ];
    });

    return $counts;
}

it('FR-29: a repeated Send & Resolve under the same key is answered 201 with the FIRST message and changes nothing — no reopen question, no second row, no second event, the ticket stays resolved', function (): void {
    [$tenant, $tenantId, $conversation, $ticket, $actor] = composerScene();
    $payload = ['body' => 'Done.', 'idempotency_key' => 'fixture-key-r1', 'then' => 'resolve'];

    $first = composerDoorPost($this, $actor, $conversation, 'reply', $payload);
    $first->assertStatus(201);
    expect($first->json('replayed'))->toBeFalse();
    $before = composerWrites($tenant);

    $again = composerDoorPost($this, $actor, $conversation, 'reply', $payload);

    $again->assertStatus(201);
    expect($again->json('message_id'))->toBe($first->json('message_id'))
        ->and($again->json('replayed'))->toBeTrue()
        ->and($again->json('transition'))->toBe(['ok' => true, 'to' => 'resolved'])
        ->and($again->json('implicit_claim'))->toBeFalse()
        ->and(composerWrites($tenant))->toBe($before, 'the repeat wrote something');
    asTenant($tenant, function () use ($ticket, $first): void {
        $row = DB::table('tickets')->where('id', $ticket->identifier())->first(['status', 'reopened_count']);
        expect($row?->status)->toBe('resolved')
            ->and((int) $row?->reopened_count)->toBe(0)
            ->and(DB::table('messages')->where('client_idempotency_key', 'fixture-key-r1')->count())->toBe(1)
            ->and(DB::table('outbox')->where('name', 'message.queued')->where('payload->message_id', $first->json('message_id'))->count())->toBe(1)
            ->and(DB::table('outbox')->where('name', 'ticket.reopened')->count())->toBe(0);
    });
});

it('FR-29: a repeated reply that carries confirm_reopen does NOT reopen the ticket its first attempt resolved', function (): void {
    [$tenant, $tenantId, $conversation, $ticket, $actor] = composerScene();
    $payload = ['body' => 'Done.', 'idempotency_key' => 'fixture-key-r2', 'then' => 'resolve'];

    $first = composerDoorPost($this, $actor, $conversation, 'reply', $payload);
    $first->assertStatus(201);
    $before = composerWrites($tenant);

    // What a page does after it was (wrongly) asked "reopen and send?" for its own reply.
    $again = composerDoorPost($this, $actor, $conversation, 'reply', $payload + ['confirm_reopen' => true]);

    $again->assertStatus(201);
    expect($again->json('message_id'))->toBe($first->json('message_id'))
        ->and($again->json('replayed'))->toBeTrue()
        ->and(composerWrites($tenant))->toBe($before, 'the repeat reopened or resolved the ticket again');
    asTenant($tenant, function () use ($ticket): void {
        $row = DB::table('tickets')->where('id', $ticket->identifier())->first(['status', 'reopened_count']);
        expect($row?->status)->toBe('resolved')
            ->and((int) $row?->reopened_count)->toBe(0)
            ->and(DB::table('outbox')->where('name', 'ticket.reopened')->count())->toBe(0);
    });
});

it('FR-21: a repeated reply never runs the status change again — it says, translated, that the ticket is not in the requested status', function (): void {
    [$tenant, $tenantId, $conversation, $ticket, $actor] = composerScene();
    $payload = ['body' => 'Need your account number.', 'idempotency_key' => 'fixture-key-r3', 'then' => 'pending_customer'];

    composerDoorPost($this, $actor, $conversation, 'reply', $payload)->assertStatus(201);
    // The ticket moves on: back to open (the customer wrote, or a colleague changed it).
    composerDoorPost($this, $actor, $conversation, 'transition', ['to' => 'open'])->assertOk();
    $before = composerWrites($tenant);

    $again = composerDoorPost($this, $actor, $conversation, 'reply', $payload);

    $again->assertStatus(201);
    expect($again->json('replayed'))->toBeTrue()
        ->and($again->json('transition.ok'))->toBeFalse()
        ->and($again->json('transition.to'))->toBe('pending_customer')
        ->and($again->json('transition.code'))->toBe('transition_not_applied')
        ->and($again->json('transition.current'))->toBe('open')
        ->and($again->json('transition.detail'))->toBe(__('inbox.composer.transition_not_applied', ['state' => __('tickets.status.open')]))
        ->and(composerWrites($tenant))->toBe($before, 'the repeat changed the ticket');
    asTenant($tenant, function () use ($ticket): void {
        expect(DB::table('tickets')->where('id', $ticket->identifier())->value('status'))->toBe('open');
    });
});

it('FR-22: a repeated reply writes no message and no event — a newer draft survives it', function (): void {
    [$tenant, $tenantId, $conversation, $ticket, $actor] = composerScene();
    $payload = ['body' => 'First answer.', 'idempotency_key' => 'fixture-key-r4'];

    composerDoorPost($this, $actor, $conversation, 'reply', $payload)->assertStatus(201);
    $this->actingAs($actor, 'staff')->patchJson(
        'https://localhost/inbox/thread/'.$conversation->identifier().'/draft',
        ['body' => 'the next thought, half typed'],
    )->assertOk();
    $outbox = composerWrites($tenant)['outbox'];

    $again = composerDoorPost($this, $actor, $conversation, 'reply', $payload);

    $again->assertStatus(201);
    expect($again->json('replayed'))->toBeTrue()
        ->and(composerWrites($tenant)['outbox'])->toBe($outbox);
    asTenant($tenant, function () use ($actor, $conversation): void {
        $draft = DB::table('message_drafts')->where('user_id', $actor->identifier())->where('conversation_id', $conversation->identifier())->first(['body', 'cleared_at']);
        expect($draft?->cleared_at)->toBeNull('the repeat cleared a draft that was written after the send')
            ->and($draft?->body)->toBe('the next thought, half typed');
    });
});

it('BR-02: a repeated reply is answered even after the conversation was blocked; a NEW reply there is still refused', function (): void {
    [$tenant, $tenantId, $conversation, $ticket, $actor] = composerScene();
    $payload = ['body' => 'Sent before the block.', 'idempotency_key' => 'fixture-key-r5'];

    $first = composerDoorPost($this, $actor, $conversation, 'reply', $payload);
    $first->assertStatus(201);
    asTenant($tenant, fn () => app(App\Domain\Conversations\Storage\ConversationRepository::class)->block($conversation->refresh()));
    $before = composerWrites($tenant)['messages'];

    $again = composerDoorPost($this, $actor, $conversation, 'reply', $payload);
    $new = composerDoorPost($this, $actor, $conversation, 'reply', ['body' => 'A new one.', 'idempotency_key' => 'fixture-key-r5b']);

    $again->assertStatus(201);
    expect($again->json('message_id'))->toBe($first->json('message_id'))
        ->and($again->json('replayed'))->toBeTrue();
    $new->assertStatus(422);
    expect($new->json('code'))->toBe('conversation_blocked')
        ->and(composerWrites($tenant)['messages'])->toBe($before);
});

it('T-03: a known key with a DIFFERENT text is refused 422 idempotency_key_reused — never answered with the old message, never a second row', function (): void {
    [$tenant, $tenantId, $conversation, $ticket, $actor] = composerScene();

    composerDoorPost($this, $actor, $conversation, 'reply', ['body' => 'First text', 'idempotency_key' => 'fixture-key-r6'])->assertStatus(201);
    $before = composerWrites($tenant);

    $changed = composerDoorPost($this, $actor, $conversation, 'reply', ['body' => 'Changed text', 'idempotency_key' => 'fixture-key-r6']);

    $changed->assertStatus(422);
    expect($changed->json('code'))->toBe('idempotency_key_reused')
        ->and(composerWrites($tenant))->toBe($before);
    asTenant($tenant, function () use ($conversation): void {
        expect(DB::table('messages')->where('conversation_id', $conversation->identifier())->where('direction', 'out')->pluck('body')->all())->toBe(['First text']);
    });
});

it('T-03: a key that belongs to a colleague\'s message is refused 422 idempotency_key_reused — nothing is written under the second name', function (): void {
    [$tenant, $tenantId, $conversation, $ticket, $actor] = composerScene();
    $other = inboxScopedActor('All', 'S31 Other');
    grantPermissions($other, ['tickets.view', 'conversations.view', 'tickets.reply', 'tickets.note'], 'S31 Other Role');
    $payload = ['body' => 'Same text', 'idempotency_key' => 'fixture-key-r7'];

    composerDoorPost($this, $actor, $conversation, 'reply', $payload)->assertStatus(201);
    $before = composerWrites($tenant);

    $theirs = composerDoorPost($this, $other, $conversation, 'reply', $payload);

    $theirs->assertStatus(422);
    expect($theirs->json('code'))->toBe('idempotency_key_reused')
        ->and(composerWrites($tenant))->toBe($before);
    asTenant($tenant, function () use ($conversation, $actor): void {
        expect(DB::table('messages')->where('conversation_id', $conversation->identifier())->where('direction', 'out')->pluck('author_id')->all())->toBe([$actor->identifier()]);
    });
});

it('Doc 06 EC-08 is unchanged for a NEW send: a new key on a resolved ticket still gets the question', function (): void {
    [$tenant, $tenantId, $conversation, $ticket, $actor] = composerScene();

    composerDoorPost($this, $actor, $conversation, 'reply', ['body' => 'Done.', 'idempotency_key' => 'fixture-key-r8', 'then' => 'resolve'])->assertStatus(201);
    $before = composerWrites($tenant)['messages'];

    $new = composerDoorPost($this, $actor, $conversation, 'reply', ['body' => 'One more thing', 'idempotency_key' => 'fixture-key-r8b']);

    $new->assertStatus(409);
    expect($new->json('code'))->toBe('reopen_confirmation_required')
        ->and(composerWrites($tenant)['messages'])->toBe($before);
});

/*
|--------------------------------------------------------------------------
| NOTES carry the key too (owner ruling C: "a note is a send"), the door
| refuses a waiting send of ANOTHER person (ruling I-4), and a changed
| text under a new key is told whether the earlier text arrived (ruling D).
|--------------------------------------------------------------------------
*/

/** @return array{0: App\Models\Tenant, 1: App\Models\Conversation, 2: App\Models\User, 3: App\Models\User} */
function composerPair(): array
{
    [$tenant, $tenantId, $conversation, $ticket, $actor] = composerScene();
    $other = inboxScopedActor('All', 'S31 Other');
    grantPermissions($other, ['tickets.view', 'conversations.view', 'tickets.reply', 'tickets.note'], 'S31 Other Role');

    return [$tenant, $conversation, $actor, $other];
}

it('FR-29 for notes: a note posted twice under one key is ONE note — same id, one note.added, one audit row, one mention, no outbound event; the repeat passes the audit declaration as a documented no-op', function (): void {
    [$tenant, $tenantId, $conversation, $ticket, $actor] = composerScene();
    asTenant($tenant, fn () => App\Models\User::factory()->create(['tenant_id' => $tenantId, 'name' => 'fixture.lead']));
    $payload = ['body' => 'Please look, @fixture.lead', 'idempotency_key' => 'fixture-note-key-1'];

    $first = composerDoorPost($this, $actor, $conversation, 'note', $payload);
    $first->assertStatus(201);
    // In the testing environment a 2xx on this route WITHOUT its audit row and without
    // the no-op declaration is a 500 (DeclareAuditAction): the 201 is the proof.
    $again = composerDoorPost($this, $actor, $conversation, 'note', $payload);
    $again->assertStatus(201);

    expect($again->json('message_id'))->toBe($first->json('message_id'))
        ->and($first->json('replayed'))->toBeFalse()
        ->and($again->json('replayed'))->toBeTrue();
    asTenant($tenant, function () use ($conversation, $first): void {
        $rows = DB::table('messages')->where('conversation_id', $conversation->identifier())->where('kind', 'note')->get(['id', 'client_idempotency_key', 'direction', 'is_internal', 'delivery_state']);
        expect($rows)->toHaveCount(1)
            ->and($rows[0]->client_idempotency_key)->toBe('fixture-note-key-1')
            ->and($rows[0]->direction)->toBe('in')
            ->and((bool) $rows[0]->is_internal)->toBeTrue()
            ->and($rows[0]->delivery_state)->toBeNull()
            ->and(DB::table('outbox')->where('name', 'note.added')->count())->toBe(1)
            ->and(DB::table('outbox')->where('name', 'note.mentioned')->count())->toBe(1)
            ->and(DB::table('audit_log')->where('action_key', 'conversation.note_added')->count())->toBe(1)
            ->and(DB::table('outbox')->where('name', 'message.queued')->where('payload->message_id', $first->json('message_id'))->count())->toBe(0);
    });
});

it('T-03 for notes: a note key with a different text or a different author is refused 422 idempotency_key_reused; a note key never answers the reply door', function (): void {
    [$tenant, $conversation, $actor, $other] = composerPair();

    $note = composerDoorPost($this, $actor, $conversation, 'note', ['body' => 'internal one', 'idempotency_key' => 'fixture-note-key-2']);
    $note->assertStatus(201);

    $changed = composerDoorPost($this, $actor, $conversation, 'note', ['body' => 'internal changed', 'idempotency_key' => 'fixture-note-key-2']);
    $theirs = composerDoorPost($this, $other, $conversation, 'note', ['body' => 'internal one', 'idempotency_key' => 'fixture-note-key-2']);

    $changed->assertStatus(422);
    $theirs->assertStatus(422);
    expect($changed->json('code'))->toBe('idempotency_key_reused')
        ->and($theirs->json('code'))->toBe('idempotency_key_reused');
    asTenant($tenant, function () use ($conversation): void {
        expect(DB::table('messages')->where('conversation_id', $conversation->identifier())->where('kind', 'note')->count())->toBe(1);
    });

    // The same key at the REPLY door is a new public message — a note is never its answer.
    $reply = composerDoorPost($this, $actor, $conversation, 'reply', ['body' => 'internal one', 'idempotency_key' => 'fixture-note-key-2']);
    $reply->assertStatus(201);
    expect($reply->json('replayed'))->toBeFalse()
        ->and($reply->json('message_id'))->not->toBe($note->json('message_id'));
    asTenant($tenant, function () use ($reply): void {
        $row = DB::table('messages')->where('id', $reply->json('message_id'))->first(['direction', 'kind']);
        expect($row?->direction)->toBe('out')->and($row?->kind)->toBe('text');
    });
});

it('a note without a key behaves as before — two posts are two notes, each audited', function (): void {
    [$tenant, $tenantId, $conversation, $ticket, $actor] = composerScene();

    $one = composerDoorPost($this, $actor, $conversation, 'note', ['body' => 'the same words']);
    $two = composerDoorPost($this, $actor, $conversation, 'note', ['body' => 'the same words']);

    $one->assertStatus(201);
    $two->assertStatus(201);
    expect($two->json('message_id'))->not->toBe($one->json('message_id'));
    asTenant($tenant, function (): void {
        expect(DB::table('audit_log')->where('action_key', 'conversation.note_added')->count())->toBe(2);
    });
});

it('SEC-03: the reply door refuses a waiting send that ANOTHER person queued — 409 queued_send_owner_mismatch, nothing written, and the same answer for a conversation that does not exist', function (): void {
    [$tenant, $conversation, $actor, $other] = composerPair();
    $before = composerWrites($tenant);
    $payload = ['body' => 'Queued earlier', 'idempotency_key' => 'fixture-key-o1', 'queued_by' => $other->identifier(), 'then' => 'resolve'];

    $refused = composerDoorPost($this, $actor, $conversation, 'reply', $payload);
    $unknown = $this->actingAs($actor, 'staff')->postJson('https://localhost/inbox/thread/'.Str::uuid7().'/reply', $payload);

    $refused->assertStatus(409);
    $unknown->assertStatus(409);
    expect($refused->json('code'))->toBe('queued_send_owner_mismatch')
        ->and($unknown->json('code'))->toBe('queued_send_owner_mismatch')
        ->and(composerWrites($tenant))->toBe($before);
});

it('SEC-03: the note door refuses a waiting note that ANOTHER person queued — 409 queued_send_owner_mismatch, nothing written', function (): void {
    [$tenant, $conversation, $actor, $other] = composerPair();
    $before = composerWrites($tenant, 'conversation.note_added');

    $refused = composerDoorPost($this, $actor, $conversation, 'note', ['body' => 'Queued note', 'idempotency_key' => 'fixture-key-o2', 'queued_by' => $other->identifier()]);

    $refused->assertStatus(409);
    expect($refused->json('code'))->toBe('queued_send_owner_mismatch')
        ->and(composerWrites($tenant, 'conversation.note_added'))->toBe($before);
});

it('SEC-03: the refusal comes BEFORE the permission check — a second person without the right to reply or to note is answered queued_send_owner_mismatch, not forbidden', function (): void {
    [$tenant, $tenantId, $conversation, $ticket, $actor] = composerScene();
    $viewer = inboxScopedActor('All', 'S31 Viewer');
    grantPermissions($viewer, ['tickets.view', 'conversations.view'], 'S31 Viewer Role');
    $before = composerWrites($tenant);
    $payload = ['body' => 'Queued by the first person', 'idempotency_key' => 'fixture-key-o4', 'queued_by' => $actor->identifier()];

    $reply = composerDoorPost($this, $viewer, $conversation, 'reply', $payload);
    $note = composerDoorPost($this, $viewer, $conversation, 'note', $payload);
    // The same person's OWN send without the right is still simply forbidden.
    $own = composerDoorPost($this, $viewer, $conversation, 'reply', ['body' => 'mine', 'queued_by' => $viewer->identifier()]);

    $reply->assertStatus(409);
    $note->assertStatus(409);
    $own->assertStatus(403);
    expect($reply->json('code'))->toBe('queued_send_owner_mismatch')
        ->and($note->json('code'))->toBe('queued_send_owner_mismatch')
        ->and(composerWrites($tenant))->toBe($before);
});

it('SEC-03: a reply draft that ANOTHER person wrote does not become the draft of the signed-in person — 409, nothing written; and the answer to "which reply is saved?" says whose it is', function (): void {
    [$tenant, $conversation, $actor, $other] = composerPair();
    $door = 'https://localhost/inbox/thread/'.$conversation->identifier().'/draft';
    $save = fn (string $text, string $by) => $this->actingAs($actor, 'staff')->patchJson($door, ['body' => $text, 'queued_by' => $by]);

    $save('my own half', $actor->identifier())->assertOk();
    $refused = $save('half of an old tab', $other->identifier());

    $refused->assertStatus(409);
    expect($refused->json('code'))->toBe('queued_send_owner_mismatch');
    $this->actingAs($actor, 'staff')->getJson($door)->assertOk()
        ->assertJsonPath('body', 'my own half')->assertJsonPath('user_id', $actor->identifier());
    $this->actingAs($other, 'staff')->getJson($door)->assertOk()
        ->assertJsonPath('body', null)->assertJsonPath('user_id', $other->identifier());
});

it('SEC-03 and N-02: queued_by equal to the signed-in person, or absent, sends as before; a tenant id in the body is never read', function (): void {
    $foreign = createTenant()->identifier();
    [$tenant, $tenantId, $conversation, $ticket, $actor] = composerScene();

    $mine = composerDoorPost($this, $actor, $conversation, 'reply', ['body' => 'one', 'queued_by' => $actor->identifier()]);
    $plain = composerDoorPost($this, $actor, $conversation, 'reply', ['body' => 'two']);
    $smuggled = composerDoorPost($this, $actor, $conversation, 'reply', ['body' => 'three', 'tenant_id' => $foreign]);

    $mine->assertStatus(201);
    $plain->assertStatus(201);
    $smuggled->assertStatus(201);
    $ids = [$mine->json('message_id'), $plain->json('message_id'), $smuggled->json('message_id')];
    asTenant($tenant, function () use ($ids, $tenantId): void {
        expect(DB::table('messages')->whereIn('id', $ids)->pluck('tenant_id')->all())->toBe([$tenantId, $tenantId, $tenantId]);
    });
});

it('FR-29: a changed text under a NEW key is a new message, and the answer says whether the earlier text arrived', function (): void {
    [$tenant, $conversation, $actor, $other] = composerPair();

    $first = composerDoorPost($this, $actor, $conversation, 'reply', ['body' => 'First text', 'idempotency_key' => 'fixture-key-s1']);
    $first->assertStatus(201);
    // It has left for the customer (a reply still in the queue is reported as waiting — see below).
    asTenant($tenant, fn () => DB::table('messages')->where('id', $first->json('message_id'))->update(['delivery_state' => 'sent']));
    $changedPayload = ['body' => 'Changed text', 'idempotency_key' => 'fixture-key-s2', 'supersedes' => 'fixture-key-s1'];
    $changed = composerDoorPost($this, $actor, $conversation, 'reply', $changedPayload);
    $unknown = composerDoorPost($this, $actor, $conversation, 'reply', ['body' => 'Third', 'idempotency_key' => 'fixture-key-s3', 'supersedes' => 'fixture-unknown-key']);
    composerDoorPost($this, $other, $conversation, 'reply', ['body' => 'Theirs', 'idempotency_key' => 'fixture-key-s4'])->assertStatus(201);
    $colleague = composerDoorPost($this, $actor, $conversation, 'reply', ['body' => 'Fourth', 'idempotency_key' => 'fixture-key-s5', 'supersedes' => 'fixture-key-s4']);
    $repeat = composerDoorPost($this, $actor, $conversation, 'reply', $changedPayload);

    $arrived = ['key' => 'fixture-key-s1', 'arrived' => true, 'waiting' => false, 'message_id' => $first->json('message_id')];
    $changed->assertStatus(201);
    expect($first->json())->toHaveKey('superseded')
        ->and($first->json('superseded'))->toBeNull()
        ->and($changed->json('replayed'))->toBeFalse()
        ->and($changed->json('message_id'))->not->toBe($first->json('message_id'))
        ->and($changed->json('superseded'))->toBe($arrived)
        ->and($unknown->json('superseded'))->toBe(['key' => 'fixture-unknown-key', 'arrived' => false, 'waiting' => false, 'message_id' => null])
        // A colleague's key tells nothing.
        ->and($colleague->json('superseded'))->toBe(['key' => 'fixture-key-s4', 'arrived' => false, 'waiting' => false, 'message_id' => null])
        ->and($repeat->json('replayed'))->toBeTrue()
        ->and($repeat->json('superseded'))->toBe($arrived);
});

it('FR-29 for notes: a changed note under a new key is a new note and the answer says the first one arrived; a reply key tells the note door nothing', function (): void {
    [$tenant, $tenantId, $conversation, $ticket, $actor] = composerScene();

    $first = composerDoorPost($this, $actor, $conversation, 'note', ['body' => 'First note', 'idempotency_key' => 'fixture-note-s1']);
    $first->assertStatus(201);
    $changed = composerDoorPost($this, $actor, $conversation, 'note', ['body' => 'Changed note', 'idempotency_key' => 'fixture-note-s2', 'supersedes' => 'fixture-note-s1']);
    composerDoorPost($this, $actor, $conversation, 'reply', ['body' => 'A reply', 'idempotency_key' => 'fixture-reply-s3'])->assertStatus(201);
    $crossed = composerDoorPost($this, $actor, $conversation, 'note', ['body' => 'Third note', 'idempotency_key' => 'fixture-note-s4', 'supersedes' => 'fixture-reply-s3']);

    $changed->assertStatus(201);
    expect($first->json())->toHaveKey('superseded')
        ->and($first->json('superseded'))->toBeNull()
        ->and($changed->json('message_id'))->not->toBe($first->json('message_id'))
        ->and($changed->json('superseded'))->toBe(['key' => 'fixture-note-s1', 'arrived' => true, 'waiting' => false, 'message_id' => $first->json('message_id')])
        ->and($crossed->json('superseded'))->toBe(['key' => 'fixture-reply-s3', 'arrived' => false, 'waiting' => false, 'message_id' => null]);
});

it('C-04: an over-long text is refused as JSON the page can read (422), never as a redirect it would take for "no clear answer"', function (): void {
    [$tenant, $tenantId, $conversation, $ticket, $actor] = composerScene();
    $before = composerWrites($tenant);

    $reply = composerDoorPost($this, $actor, $conversation, 'reply', ['body' => str_repeat('a', 16385), 'idempotency_key' => 'fixture-key-v1']);
    $note = composerDoorPost($this, $actor, $conversation, 'note', ['body' => str_repeat('a', 16385), 'idempotency_key' => 'fixture-key-v2']);

    expect([$reply->getStatusCode(), $reply->json('code')])->toBe([422, 'validation_failed'])
        ->and([$note->getStatusCode(), $note->json('code')])->toBe([422, 'validation_failed'])
        ->and(composerWrites($tenant))->toBe($before);
});

it('T-03: a repeat of a reply whose lane push was lost puts it onto its lane again — and a reply that has left the queue is not pushed twice', function (): void {
    [$tenant, $tenantId, $conversation, $ticket, $actor] = composerScene();
    Illuminate\Support\Facades\Queue::fake();
    $lane = App\Jobs\Conversations\EnqueueOutboundLane::class;
    $payload = ['body' => 'Pushed again when still queued', 'idempotency_key' => 'fixture-key-l1'];

    $first = composerDoorPost($this, $actor, $conversation, 'reply', $payload);
    $first->assertStatus(201);
    Illuminate\Support\Facades\Queue::assertPushed($lane, 1);

    // The answer was a 500 after the commit (the queue was down): the page sends again.
    $again = composerDoorPost($this, $actor, $conversation, 'reply', $payload);
    $again->assertStatus(201);
    expect($again->json('replayed'))->toBeTrue()
        ->and($again->json('message_id'))->toBe($first->json('message_id'));
    Illuminate\Support\Facades\Queue::assertPushed($lane, 2);
    Illuminate\Support\Facades\Queue::assertPushed($lane, fn ($job): bool => $job->messageId === $first->json('message_id'));

    // Once it has left the queue, a repeat pushes nothing.
    asTenant($tenant, fn () => DB::table('messages')->where('id', $first->json('message_id'))->update(['delivery_state' => 'sent']));
    composerDoorPost($this, $actor, $conversation, 'reply', $payload)->assertStatus(201);
    Illuminate\Support\Facades\Queue::assertPushed($lane, 2);
});

it('FR-29 ruling D: after TWO changes of a text the page names every key it never got an answer for — the one that arrived is found', function (): void {
    [$tenant, $tenantId, $conversation, $ticket, $actor] = composerScene();
    $first = composerDoorPost($this, $actor, $conversation, 'reply', ['body' => 'First text', 'idempotency_key' => 'fixture-key-d1']);
    $first->assertStatus(201);
    asTenant($tenant, fn () => DB::table('messages')->where('id', $first->json('message_id'))->update(['delivery_state' => 'sent']));

    $third = composerDoorPost($this, $actor, $conversation, 'reply', [
        'body' => 'Third text', 'idempotency_key' => 'fixture-key-d3', 'supersedes' => ['fixture-key-d2', 'fixture-key-d1'],
    ]);
    $none = composerDoorPost($this, $actor, $conversation, 'reply', [
        'body' => 'Fourth text', 'idempotency_key' => 'fixture-key-d4', 'supersedes' => ['fixture-key-dx', 'fixture-key-dy'],
    ]);
    $tooMany = composerDoorPost($this, $actor, $conversation, 'reply', [
        'body' => 'Fifth text', 'idempotency_key' => 'fixture-key-d5', 'supersedes' => array_fill(0, 9, 'fixture-key-dz'),
    ]);

    $third->assertStatus(201);
    $none->assertStatus(201);
    expect($third->json('superseded.arrived'))->toBeTrue()
        ->and($third->json('superseded.key'))->toBe('fixture-key-d1')
        ->and($none->json('superseded.arrived'))->toBeFalse()
        ->and([$tooMany->getStatusCode(), $tooMany->json('code')])->toBe([422, 'validation_failed']);
});

it('C-04: a text that is too long in BYTES (Amharic, three bytes a letter) is refused at once as 422 — never a server error the waiting list would retry for ten minutes', function (): void {
    [$tenant, $tenantId, $conversation, $ticket, $actor] = composerScene();
    $before = composerWrites($tenant);
    $long = str_repeat('ሰ', 6000); // 6,000 letters, 18,000 bytes

    $note = composerDoorPost($this, $actor, $conversation, 'note', ['body' => $long, 'idempotency_key' => 'fixture-key-b1']);
    $reply = composerDoorPost($this, $actor, $conversation, 'reply', ['body' => $long, 'idempotency_key' => 'fixture-key-b2']);

    expect([$note->getStatusCode(), $note->json('code')])->toBe([422, 'validation_failed'])
        ->and([$reply->getStatusCode(), $reply->json('code')])->toBe([422, 'validation_failed'])
        ->and(composerWrites($tenant))->toBe($before);
});

/*
|--------------------------------------------------------------------------
| After the lead session's review of this change (2026-12-29).
|--------------------------------------------------------------------------
*/

/** The draft the server holds for this person in this conversation (null: none). */
function composerDraft(Tests\TestCase $test, App\Models\User $actor, App\Models\Conversation $conversation): ?string
{
    $body = $test->actingAs($actor, 'staff')
        ->getJson('https://localhost/inbox/thread/'.$conversation->identifier().'/draft')
        ->assertOk()
        ->json('body');

    return is_string($body) ? $body : null;
}

function composerSaveDraft(Tests\TestCase $test, App\Models\User $actor, App\Models\Conversation $conversation, string $body): void
{
    $test->actingAs($actor, 'staff')
        ->patchJson('https://localhost/inbox/thread/'.$conversation->identifier().'/draft', ['body' => $body])
        ->assertOk();
}

it('FR-20/FR-22: for a page that says what its draft was, a sent reply clears the draft only when it IS that text or its saved earlier state — a newer text the agent is writing keeps its draft', function (): void {
    [$tenant, $tenantId, $conversation, $ticket, $actor] = composerScene();

    // The first reply went out late; meanwhile the agent wrote the next one.
    composerSaveDraft($this, $actor, $conversation, 'The next reply, half written');
    composerDoorPost($this, $actor, $conversation, 'reply', ['body' => 'The first reply', 'idempotency_key' => 'fixture-key-d1', 'stale_draft' => null])->assertStatus(201);
    expect(composerDraft($this, $actor, $conversation))->toBe('The next reply, half written');

    // The draft of the text that IS sent is cleared.
    composerSaveDraft($this, $actor, $conversation, 'The second reply');
    composerDoorPost($this, $actor, $conversation, 'reply', ['body' => 'The second reply', 'idempotency_key' => 'fixture-key-d2', 'stale_draft' => null])->assertStatus(201);
    expect(composerDraft($this, $actor, $conversation))->toBeNull();

    // So is the half-typed state of it that the page had saved before the press.
    composerSaveDraft($this, $actor, $conversation, 'The thi');
    composerDoorPost($this, $actor, $conversation, 'reply', ['body' => 'The third reply', 'idempotency_key' => 'fixture-key-d5', 'stale_draft' => 'The thi'])->assertStatus(201);
    expect(composerDraft($this, $actor, $conversation))->toBeNull();

    // A send that says nothing about its draft clears it, as Doc 04 FR-20 always had it.
    composerSaveDraft($this, $actor, $conversation, 'Something else');
    composerDoorPost($this, $actor, $conversation, 'reply', ['body' => 'The fourth reply', 'idempotency_key' => 'fixture-key-d6'])->assertStatus(201);
    expect(composerDraft($this, $actor, $conversation))->toBeNull();
});

it('FR-20 (review 4): a sent reply clears the saved BEGINNING of itself also when the page could not name it — a draft that is another text stays', function (): void {
    [$tenant, $tenantId, $conversation, $ticket, $actor] = composerScene();

    // The page saved the beginning; the save of the whole text never arrived, so the page
    // believes the draft IS the sent text and names nothing.
    composerSaveDraft($this, $actor, $conversation, 'Your withdr');
    composerDoorPost($this, $actor, $conversation, 'reply', ['body' => 'Your withdrawal is on its way.', 'idempotency_key' => 'fixture-key-b1', 'stale_draft' => null])->assertStatus(201);
    expect(composerDraft($this, $actor, $conversation))->toBeNull('the beginning of a reply that was sent is still a draft');

    // A text that merely shares its first letters with the sent one is another text.
    composerSaveDraft($this, $actor, $conversation, 'Your account is next');
    composerDoorPost($this, $actor, $conversation, 'reply', ['body' => 'Your bonus is credited.', 'idempotency_key' => 'fixture-key-b2', 'stale_draft' => null])->assertStatus(201);
    expect(composerDraft($this, $actor, $conversation))->toBe('Your account is next');
});

it('FR-20 (review 7): a repeated reply clears the draft of its OWN text, as the first answer would have — and no other', function (): void {
    [$tenant, $tenantId, $conversation, $ticket, $actor] = composerScene();
    $payload = ['body' => 'Hello, it is done.', 'idempotency_key' => 'fixture-key-b3', 'stale_draft' => null];

    composerDoorPost($this, $actor, $conversation, 'reply', $payload)->assertStatus(201);
    // The answer was lost: the page still holds the text and saved it as a draft again.
    composerSaveDraft($this, $actor, $conversation, 'Hello, it is done.');

    $again = composerDoorPost($this, $actor, $conversation, 'reply', $payload);

    $again->assertStatus(201);
    expect($again->json('replayed'))->toBeTrue()
        ->and(composerDraft($this, $actor, $conversation))->toBeNull('a reply the server says is sent is still a draft');

    // The earlier state the page names goes as well; a newer text does not.
    composerSaveDraft($this, $actor, $conversation, 'Hello, it');
    composerDoorPost($this, $actor, $conversation, 'reply', $payload)->assertStatus(201);
    expect(composerDraft($this, $actor, $conversation))->toBeNull();
    composerSaveDraft($this, $actor, $conversation, 'And one more thing');
    composerDoorPost($this, $actor, $conversation, 'reply', ['stale_draft' => 'And one more thing'] + $payload)->assertStatus(201);
    expect(composerDraft($this, $actor, $conversation))->toBeNull();
    composerSaveDraft($this, $actor, $conversation, 'A new reply');
    composerDoorPost($this, $actor, $conversation, 'reply', $payload)->assertStatus(201);
    expect(composerDraft($this, $actor, $conversation))->toBe('A new reply');
});

it('N-04 (review 5): the note door clears a reply draft only when the note IS that text or begins with it — whatever the page names, a begun reply keeps its draft', function (): void {
    [$tenant, $tenantId, $conversation, $ticket, $actor] = composerScene();

    // A reply was begun; then an unrelated note is added (an AI summary, say).
    composerSaveDraft($this, $actor, $conversation, 'Dear customer, your case');
    composerDoorPost($this, $actor, $conversation, 'note', ['body' => 'Summary: the player asks about a late withdrawal.', 'idempotency_key' => 'fixture-key-b4', 'stale_draft' => 'Dear customer, your case'])->assertStatus(201);
    expect(composerDraft($this, $actor, $conversation))->toBe('Dear customer, your case');

    // A reply text that was turned into a note and finished there does not stay behind.
    composerSaveDraft($this, $actor, $conversation, 'The player was rude');
    composerDoorPost($this, $actor, $conversation, 'note', ['body' => 'The player was rude - do not refund (internal)', 'idempotency_key' => 'fixture-key-b5'])->assertStatus(201);
    expect(composerDraft($this, $actor, $conversation))->toBeNull('the beginning of an internal note is still a customer-reply draft');
});

it('FR-20 (third review, S6): clearing the draft of a sent reply touches neither a COLLEAGUE\'S draft nor the author\'s draft in ANOTHER conversation', function (): void {
    [$tenant, $tenantId, $conversation, $ticket, $actor] = composerScene();
    $colleague = inboxScopedActor('All', 'S6 Colleague');
    $drafts = app(App\Domain\Conversations\Drafts\DraftStore::class);
    $text = 'The very same words';

    $other = asTenant($tenant, function () use ($tenantId, $conversation): App\Models\Conversation {
        $id = (string) Str::uuid7();
        DB::table('conversations')->insert([
            'id' => $id, 'tenant_id' => $tenantId, 'channel' => 'fakechan', 'channel_ref_id' => 'bot-1',
            'external_chat_id' => 'chat-'.Str::random(10),
            'customer_id' => $conversation->customer_id, 'state' => 'active',
        ]);

        return App\Models\Conversation::query()->findOrFail($id);
    });
    $bodyOf = fn (App\Models\User $user, App\Models\Conversation $where): ?string => asTenant($tenant, fn () => $drafts->for($user, $where)?->getAttribute('body'));

    asTenant($tenant, function () use ($drafts, $actor, $colleague, $conversation, $other, $text): void {
        $drafts->save($actor, $conversation, $text, null);
        $drafts->save($colleague, $conversation, $text, null);   // a colleague wrote the same words here
        $drafts->save($actor, $other, $text, null);              // and the author wrote them elsewhere too
        $drafts->clearSent($actor, $conversation, $text, $text);
    });

    expect($bodyOf($actor, $conversation))->toBeNull()
        ->and($bodyOf($colleague, $conversation))->toBe($text, 'a colleague\'s draft was cleared by another person\'s send')
        ->and($bodyOf($actor, $other))->toBe($text, 'a draft in another conversation was cleared');
});

it('FR-20 (third review, S6): the reply door clears only the SENDER\'S draft of THIS conversation', function (): void {
    [$tenant, $tenantId, $conversation, $ticket, $actor] = composerScene();
    $colleague = inboxScopedActor('All', 'S6 Door Colleague');
    grantPermissions($colleague, ['tickets.view', 'conversations.view', 'tickets.reply'], 'S6 Door Colleague Role');

    composerSaveDraft($this, $colleague, $conversation, 'Hello, it is done.');
    composerSaveDraft($this, $actor, $conversation, 'Hello, it is done.');
    composerDoorPost($this, $actor, $conversation, 'reply', ['body' => 'Hello, it is done.', 'idempotency_key' => 'fixture-key-s6', 'stale_draft' => null])->assertStatus(201);

    expect(composerDraft($this, $actor, $conversation))->toBeNull()
        ->and(composerDraft($this, $colleague, $conversation))->toBe('Hello, it is done.');
});

it('FR-20 (third review, S4): a draft save that names the key of a reply is not stored once that reply exists — the text of a sent reply does not come back as a draft', function (): void {
    [$tenant, $tenantId, $conversation, $ticket, $actor] = composerScene();
    $colleague = inboxScopedActor('All', 'S4 Colleague');
    grantPermissions($colleague, ['tickets.view', 'conversations.view', 'tickets.reply'], 'S4 Colleague Role');
    $door = 'https://localhost/inbox/thread/'.$conversation->identifier().'/draft';
    $text = 'It is on its way to you.';

    // The reply is stored; its answer never reached the page. The page, while it closes,
    // saves the text as its draft and names the key the reply went out under.
    composerDoorPost($this, $actor, $conversation, 'reply', ['body' => $text, 'idempotency_key' => 'fixture-key-s4', 'stale_draft' => null])->assertStatus(201);
    $this->actingAs($actor, 'staff')->patchJson($door, ['body' => $text, 'unless_sent' => 'fixture-key-s4'])->assertOk();
    expect(composerDraft($this, $actor, $conversation))->toBeNull('the text of a reply that was sent is a draft again');

    // The page typed on, that state was saved, and it was taken back: it goes as well. Another
    // text (written in another tab) is not the page's to clear.
    foreach (['It is on its way to you. And' => null, 'Something else.' => 'Something else.'] as $row => $left) {
        $this->actingAs($actor, 'staff')->patchJson($door, ['body' => $row])->assertOk();
        $this->actingAs($actor, 'staff')->patchJson($door, ['body' => $text, 'unless_sent' => 'fixture-key-s4', 'stale_draft' => 'It is on its way to you. And'])
            ->assertOk()->assertJsonPath('sent', true);
        expect(composerDraft($this, $actor, $conversation))->toBe($left);
    }

    // A key the server does not know (the reply never arrived): the draft IS stored.
    $this->actingAs($actor, 'staff')->patchJson($door, ['body' => 'Never arrived.', 'unless_sent' => 'fixture-key-unknown'])->assertOk();
    expect(composerDraft($this, $actor, $conversation))->toBe('Never arrived.');

    // A colleague's reply under that key does not stop the author's own draft.
    $this->actingAs($colleague, 'staff')->patchJson($door, ['body' => $text, 'unless_sent' => 'fixture-key-s4'])->assertOk();
    expect(composerDraft($this, $colleague, $conversation))->toBe($text);

    // A plain draft save is as before.
    $this->actingAs($actor, 'staff')->patchJson($door, ['body' => 'Typing on.'])->assertOk();
    expect(composerDraft($this, $actor, $conversation))->toBe('Typing on.');
});

it('Doc 07 FR-22: of two draft saves of one page the later one stays, whichever arrives last', function (): void {
    [$tenant, $tenantId, $conversation, $ticket, $actor] = composerScene();
    $door = 'https://localhost/inbox/thread/'.$conversation->identifier().'/draft';
    $save = fn (?string $body, string $writer, int $seq) => $this->actingAs($actor, 'staff')->patchJson($door, ['body' => $body, 'writer' => $writer, 'writer_seq' => $seq]);

    $save('the first words, and the last', 'fixture-page-a', 2)->assertOk()->assertJsonMissingPath('late');
    $save('the first words', 'fixture-page-a', 1)->assertOk()->assertJsonPath('late', true);
    expect(composerDraft($this, $actor, $conversation))->toBe('the first words, and the last');

    // A deletion is a save too.
    $save(null, 'fixture-page-a', 4)->assertOk();
    $save('the first words, and the last', 'fixture-page-a', 3)->assertOk()->assertJsonPath('late', true);
    expect(composerDraft($this, $actor, $conversation))->toBeNull();

    // Another page counts for itself: last writer wins (Doc 04 EC-06).
    $save('from the other tab', 'fixture-page-b', 1)->assertOk();
    expect(composerDraft($this, $actor, $conversation))->toBe('from the other tab');
    $this->actingAs($actor, 'staff')->patchJson($door, ['body' => 'a page that does not count'])->assertOk();
    expect(composerDraft($this, $actor, $conversation))->toBe('a page that does not count');
    $this->actingAs($actor, 'staff')->patchJson($door, ['body' => 'x', 'writer' => 'fixture-page-a'])->assertInvalid('writer_seq');
});

it('Doc 04 FR-20/T-03: what was written below a reply on its way stays a draft without the words of that reply', function (string $order): void {
    [$tenant, $tenantId, $conversation, $ticket, $actor] = composerScene();
    $door = 'https://localhost/inbox/thread/'.$conversation->identifier().'/draft';
    [$reply, $next] = ['Your code is on its way.', "Thank you.\nGoodbye."];
    $blanks = $order === 'saved after it' ? "\u{00A0}\n" : " \n\n"; // (the ends of the reply are trimmed)
    $send = fn () => composerDoorPost($this, $actor, $conversation, 'reply', ['body' => $reply, 'idempotency_key' => 'fixture-key-below', 'stale_draft' => null])->assertStatus(201);
    $save = fn () => $this->actingAs($actor, 'staff')->patchJson($door, ['body' => $reply.$blanks.$next, 'unless_sent' => 'fixture-key-below', 'sent_text' => $reply])->assertOk();

    if ($order === 'saved first') {
        $save();
        $this->actingAs($actor, 'staff')->getJson($door)->assertJsonPath('reply_key', 'fixture-key-below');
        $send();
    } elseif ($order === 'saved after it') {
        $send();
        $save();
    } else {
        $send();
        $this->actingAs($actor, 'staff')->patchJson($door, ['body' => null])->assertOk();
        asTenant($tenant, fn () => DB::table('message_drafts')->where('conversation_id', $conversation->identifier())
            ->update(['body' => $reply."\n".$next, 'cleared_at' => null, 'reply_key' => 'fixture-key-below']));
        $send()->assertJsonPath('replayed', true);
    }
    expect(composerDraft($this, $actor, $conversation))->toBe($next);
    $this->actingAs($actor, 'staff')->getJson($door)->assertJsonPath('reply_key', null);
})->with(['saved first', 'saved after it', 'sent again']);

it('Doc 07 BR-01: a new text that begins with the words of a sent reply is not cut', function (): void {
    [$tenant, $tenantId, $conversation, $ticket, $actor] = composerScene();
    $door = 'https://localhost/inbox/thread/'.$conversation->identifier().'/draft';

    // It names no reply: the agent wrote it as a text of its own.
    composerSaveDraft($this, $actor, $conversation, "Hello.\nThis is a new reply.");
    composerDoorPost($this, $actor, $conversation, 'reply', ['body' => 'Hello.', 'idempotency_key' => 'fixture-key-hello', 'stale_draft' => null])->assertStatus(201);
    expect(composerDraft($this, $actor, $conversation))->toBe("Hello.\nThis is a new reply.");

    // Below a sent reply, but not on a new line: all of it is the next text.
    $this->actingAs($actor, 'staff')->patchJson($door, ['body' => 'Hello. And more.', 'unless_sent' => 'fixture-key-hello', 'sent_text' => 'Hello.'])
        ->assertOk()->assertJsonMissingPath('sent');
    expect(composerDraft($this, $actor, $conversation))->toBe('Hello. And more.');

    // It goes on in the same line: not the next text below the reply.
    $this->actingAs($actor, 'staff')->patchJson($door, ['body' => 'Good morning, sir.', 'unless_sent' => 'fixture-key-morning', 'sent_text' => 'Good morning'])->assertOk();
    composerDoorPost($this, $actor, $conversation, 'reply', ['body' => 'Good morning', 'idempotency_key' => 'fixture-key-morning', 'stale_draft' => null])->assertStatus(201);
    expect(composerDraft($this, $actor, $conversation))->toBe('Good morning, sir.');
});

it('N-04/BR-02: a text saved as a reply draft and then added as an internal NOTE does not stay behind as a customer-reply draft', function (): void {
    [$tenant, $tenantId, $conversation, $ticket, $actor] = composerScene();

    composerSaveDraft($this, $actor, $conversation, 'Internal: the player was rude, do not refund');
    composerDoorPost($this, $actor, $conversation, 'note', ['body' => 'Internal: the player was rude, do not refund', 'idempotency_key' => 'fixture-key-d3'])->assertStatus(201);
    expect(composerDraft($this, $actor, $conversation))->toBeNull();

    // Another note leaves a reply draft alone.
    composerSaveDraft($this, $actor, $conversation, 'A reply in progress');
    composerDoorPost($this, $actor, $conversation, 'note', ['body' => 'An unrelated note', 'idempotency_key' => 'fixture-key-d4'])->assertStatus(201);
    expect(composerDraft($this, $actor, $conversation))->toBe('A reply in progress');
});

it('N-04/BR-02: a draft save that arrives after the internal NOTE with its words is no customer-reply draft', function (): void {
    [, , $conversation, , $actor] = composerScene();
    $door = 'https://localhost/inbox/thread/'.$conversation->identifier().'/draft';
    $text = 'INTERNAL: ask the bank first.';

    composerDoorPost($this, $actor, $conversation, 'note', ['body' => $text, 'idempotency_key' => 'fixture-key-late-note'])->assertStatus(201);
    // The slow save of the same words lands now; the page then names the note it became.
    foreach ([$text => null, 'INTERNAL: ask' => null, 'For the customer.' => 'For the customer.'] as $row => $left) {
        $this->actingAs($actor, 'staff')->patchJson($door, ['body' => $row])->assertOk();
        $this->actingAs($actor, 'staff')->patchJson($door, ['body' => $text, 'unless_sent' => 'fixture-key-late-note'])
            ->assertOk()->assertJsonPath('sent', true);
        expect(composerDraft($this, $actor, $conversation))->toBe($left);
    }
});

it('Doc 04 FR-20: a page that only takes a sent text out of its draft stores nothing, also when the server does not know that text', function (): void {
    [, , $conversation, , $actor] = composerScene();
    $door = 'https://localhost/inbox/thread/'.$conversation->identifier().'/draft';

    foreach ([null, 'Something else.'] as $row) {
        $this->actingAs($actor, 'staff')->patchJson($door, ['body' => $row])->assertOk();
        $this->actingAs($actor, 'staff')->patchJson($door, ['body' => 'Not known here.', 'unless_sent' => 'fixture-key-nowhere', 'only_clear' => true])->assertOk();
        expect(composerDraft($this, $actor, $conversation))->toBe($row);
    }
});

it('FR-29 ruling D: "the earlier text arrived" is said only for a reply that was SENT — one still in the queue is pushed again and reported as waiting, a failed one is not reported', function (): void {
    [$tenant, $tenantId, $conversation, $ticket, $actor] = composerScene();
    Illuminate\Support\Facades\Queue::fake();
    $lane = App\Jobs\Conversations\EnqueueOutboundLane::class;

    $first = composerDoorPost($this, $actor, $conversation, 'reply', ['body' => 'First text', 'idempotency_key' => 'fixture-key-q1']);
    $first->assertStatus(201);
    $firstId = $first->json('message_id');
    $state = fn (string $to) => asTenant($tenant, fn () => DB::table('messages')->where('id', $firstId)->update(['delivery_state' => $to]));
    $changed = fn (string $key) => composerDoorPost($this, $actor, $conversation, 'reply', ['body' => 'Changed '.$key, 'idempotency_key' => $key, 'supersedes' => 'fixture-key-q1']);
    $pushesOfFirst = fn (): int => Illuminate\Support\Facades\Queue::pushed($lane, fn ($job): bool => $job->messageId === $firstId)->count();

    // Still in the queue (its lane push may have been lost): on its way, not "sent".
    $state('queued');
    expect($pushesOfFirst())->toBe(1);
    $waiting = $changed('fixture-key-q2');
    expect($waiting->json('superseded'))->toBe(['key' => 'fixture-key-q1', 'arrived' => false, 'waiting' => true, 'message_id' => $firstId])
        ->and($pushesOfFirst())->toBe(2);

    foreach (['sent', 'delivered'] as $index => $arrived) {
        $state($arrived);
        expect($changed('fixture-key-q3'.$index)->json('superseded'))
            ->toBe(['key' => 'fixture-key-q1', 'arrived' => true, 'waiting' => false, 'message_id' => $firstId]);
    }

    foreach (['failed_final', 'canceled'] as $index => $failed) {
        $state($failed);
        expect($changed('fixture-key-q4'.$index)->json('superseded'))
            ->toBe(['key' => 'fixture-key-q1', 'arrived' => false, 'waiting' => false, 'message_id' => null]);
    }
    expect($pushesOfFirst())->toBe(2);
});

/*
|--------------------------------------------------------------------------
| The draft door's lock (Doc 04 FR-20, T-03): a draft save that names the key of a
| reply and that reply never pass each other. Two real PostgreSQL sessions in one
| process, the pattern of IdempotencyKeyRaceTest.
|--------------------------------------------------------------------------
*/

/** @return Illuminate\Database\Connection the second session, bound to the tenant */
function draftLockHolder(string $tenantId): Illuminate\Database\Connection
{
    commitFixtures(); // the second session must see the fixtures
    config(['database.connections.pgsql_holder' => config('database.connections.pgsql')]);
    $holder = DB::connection('pgsql_holder');
    $holder->statement("SELECT set_config('app.tenant_id', ?, false)", [$tenantId]);

    return $holder;
}

function draftLockCleanup(string $tenantId): void
{
    $holder = DB::connection('pgsql_holder');
    if ($holder->transactionLevel() > 0) {
        $holder->rollBack();
    }
    DB::purge('pgsql_holder');
    DB::setDefaultConnection('pgsql');
    DB::connection('pgsql')->statement("SET lock_timeout = '5s'"); // TestCase's own value
    cleanupTenants([$tenantId]);
}

it('FR-20 / T-03 (the draft door\'s lock): the draft save of a closing page WAITS for the reply that is being written under the key it names, and then stores nothing', function (): void {
    Illuminate\Support\Facades\Queue::fake();
    [$tenant, $tenantId, $conversation, $ticket, $actor] = composerScene();
    $door = 'https://localhost/inbox/thread/'.$conversation->identifier().'/draft';
    $text = 'On its way while the page closes.';
    $holder = draftLockHolder($tenantId);

    try {
        // Session one: the reply is written under the key and has not committed yet.
        $holder->beginTransaction();
        DB::setDefaultConnection('pgsql_holder');
        app(App\Domain\Conversations\Outbound\ComposeOutbound::class)
            ->compose($conversation, 'agent', $actor->identifier(), 'text', $text, 'fixture-key-n12');
        DB::setDefaultConnection('pgsql');

        // Session two: the page's draft save, naming that key, at the same moment.
        DB::connection('pgsql')->statement("SET lock_timeout = '300ms'");
        $waited = null;
        try {
            $this->withoutExceptionHandling()->actingAs($actor, 'staff')->patchJson($door, ['body' => $text, 'unless_sent' => 'fixture-key-n12']);
        } catch (Illuminate\Database\QueryException $e) {
            $waited = $e;
        }
        expect($waited)->not->toBeNull('the draft save did not wait for the reply — it looked before the reply was there')
            ->and($waited?->getCode())->toBe('55P03');
        expect(DB::connection('pgsql_platform')->table('message_drafts')->where('conversation_id', $conversation->identifier())->whereNotNull('body')->count())
            ->toBe(0, 'a draft was stored while the reply was still being written');

        // The reply lands. The draft save, tried again, finds it and stores nothing.
        $holder->commit();
        DB::connection('pgsql')->statement("SET lock_timeout = '5s'");
        $this->actingAs($actor, 'staff')->patchJson($door, ['body' => $text, 'unless_sent' => 'fixture-key-n12'])
            ->assertOk()->assertJsonPath('sent', true);
        expect(composerDraft($this, $actor, $conversation))->toBeNull();
    } finally {
        draftLockCleanup($tenantId);
    }
});

it('FR-20 / T-03 (the draft door\'s lock): a reply WAITS for a draft save that holds the key, and then clears the draft that save stored', function (): void {
    Illuminate\Support\Facades\Queue::fake();
    [$tenant, $tenantId, $conversation, $ticket, $actor] = composerScene();
    $text = 'The draft lands first.';
    $holder = draftLockHolder($tenantId);

    try {
        // Session one: the draft door's own steps — the lock, then the draft — not committed yet.
        $holder->beginTransaction();
        DB::setDefaultConnection('pgsql_holder');
        app(App\Domain\Conversations\Storage\MessageRepository::class)->lockIdempotencyKey($conversation, 'fixture-key-n12b');
        app(App\Domain\Conversations\Drafts\DraftStore::class)->save($actor, $conversation, $text, null);
        DB::setDefaultConnection('pgsql');

        // Session two: the reply under that key must wait.
        DB::connection('pgsql')->statement("SET lock_timeout = '300ms'");
        $waited = null;
        try {
            $this->withoutExceptionHandling();
            composerDoorPost($this, $actor, $conversation, 'reply', ['body' => $text, 'idempotency_key' => 'fixture-key-n12b', 'stale_draft' => null]);
        } catch (Illuminate\Database\QueryException $e) {
            $waited = $e;
        }
        expect($waited)->not->toBeNull('the reply did not wait for the draft save that held its key')
            ->and($waited?->getCode())->toBe('55P03');

        // The draft save commits; the reply goes through and clears that draft.
        $holder->commit();
        DB::connection('pgsql')->statement("SET lock_timeout = '5s'");
        composerDoorPost($this, $actor, $conversation, 'reply', ['body' => $text, 'idempotency_key' => 'fixture-key-n12b', 'stale_draft' => null])->assertStatus(201);
        expect(composerDraft($this, $actor, $conversation))->toBeNull('the draft of the sent reply stayed');
    } finally {
        draftLockCleanup($tenantId);
    }
});
