<?php

declare(strict_types=1);

use App\Domain\Inbox\ReadModels\ListProjector;
use App\Domain\Org\Restructure\DeleteDepartmentWizard;
use App\Domain\Org\Restructure\DeleteQueueWizard;
use App\Domain\Org\Restructure\ReferenceInventory;
use App\Domain\Org\Restructure\RestructureRefused;
use App\Domain\Org\Seeding\OrganizationSeeder;
use App\Domain\Org\Structure\DepartmentWriter;
use App\Domain\Org\Structure\QueueWriter;
use App\Domain\Routing\Manual\Reassign;
use App\Domain\Routing\Pipeline\RoutingPipeline;
use App\Domain\Routing\RoutingRefused;
use App\Domain\Tickets\Assignment\AssignTicket;
use App\Domain\Tickets\Creation\CreateTicket;
use App\Domain\Tickets\Creation\NewTicket;
use App\Domain\Tickets\Creation\TicketSource;
use App\Domain\Tickets\Guards\Move;
use App\Domain\Tickets\Guards\TicketNotActionable;
use App\Domain\Tickets\Merge\MergeTickets;
use App\Domain\Tickets\Placement\PlaceInQueue;
use App\Domain\Tickets\Split\SplitTicket;
use App\Domain\Tickets\Transfer\TransferTicket;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/*
|--------------------------------------------------------------------------
| CLAUDE.md N-11 / Doc 11 BR-02 / FR-08 step 2 / SEC-06 — NO DOOR MOVES A HELD TICKET
|--------------------------------------------------------------------------
| One guard (RgGuard, bound to Doc 06's MoveGuard) stands behind every writer of a ticket's
| queue, department and holder. A ticket is HELD when it sits in the tenant's is_rg queue, or
| when the RG check names it and the tenant has an is_rg queue. BR-02's ONE exception:
| an individual manual reassign by RG-permitted staff, audited. A refusal is one neutral
| answer with no reason in it: 409 operation_refused at the HTTP doors (Doc 08 BR-03).
|
| Rulings recorded here as "advisor ruling, strict reading of Doc 11 BR-02": transfer is
| refused for everyone; the assign door uses RgFinality's own rule; a held ticket is never
| merged into an ordinary one; unassign stays open (the ticket remains in the queue).
*/

const RG_STAFF = ['tickets.view', 'tickets.status.change', 'tickets.assign', 'tickets.assign_self', 'tickets.department.change', 'tickets.merge', 'tickets.split', 'supervision.reassign', 'customers.rg_flag.view'];
const PLAIN_STAFF = ['tickets.view', 'tickets.status.change', 'tickets.assign', 'tickets.assign_self', 'tickets.department.change', 'tickets.merge', 'tickets.split', 'supervision.reassign'];

function guardActor(array $permissions, string $roleName): User
{
    $role = Role::query()->firstOrCreate(
        ['name' => $roleName],
        ['color' => 'role-agent', 'permissions' => $permissions, 'scopes' => ['tickets' => 'All', 'conversations' => 'All', 'customers' => 'All', 'reports' => 'All']],
    );
    $user = User::factory()->create();
    $user->forceFill(['role_id' => $role->getKey()])->save();
    app(App\Support\Rbac\CapabilityCacheInvalidator::class)->forgetUser($user);

    return $user;
}

/** @return array{tenant: Tenant, rg: string, rgDepartment: string, payments: string, paymentsQueue: string, deposits: string, depositsQueue: string} */
function rgDoorScene(): array
{
    $tenant = createTenant();
    app(OrganizationSeeder::class)->seed();
    /** @var object{id: string, department_id: string} $rg */
    $rg = DB::table('queues')->where('is_rg', true)->first(['id', 'department_id']);
    $payments = (string) DB::table('departments')->where('slug', 'payments')->value('id');
    $deposits = (string) DB::table('departments')->where('slug', 'deposits')->value('id');
    activateTenant($tenant);

    return [
        'tenant' => $tenant, 'rg' => (string) $rg->id, 'rgDepartment' => (string) $rg->department_id,
        'payments' => $payments, 'paymentsQueue' => (string) DB::table('departments')->where('id', $payments)->value('default_queue_id'),
        'deposits' => $deposits, 'depositsQueue' => (string) DB::table('departments')->where('id', $deposits)->value('default_queue_id'),
    ];
}

/**
 * A held ticket, three ways:
 *   flagged  — the customer carries the RG flag; routing put the ticket in the is_rg queue
 *   by_hand  — NOT flagged; the ticket was placed in the is_rg queue directly
 *   outside  — flagged, but the ticket sits in an ordinary queue (it already left)
 */
function heldTicket(array $s, string $how, ?string $customerId = null, ?string $departmentId = null): Ticket
{
    if ($customerId === null) {
        [, $conversation] = conversationFixture();
    } else {
        $conversation = anotherConversation($s['tenant']->identifier(), 'held-'.$how, $customerId);
    }
    $ticket = app(CreateTicket::class)->create(new NewTicket($conversation, TicketSource::Agent, departmentId: $departmentId ?? $s['payments']));
    if ($how === 'flagged') {
        DB::table('customers')->where('id', $ticket->customer_id)->update(['rg_flag' => true]);
        app(RoutingPipeline::class)->route($ticket, 'created');
    } elseif ($how === 'by_hand') {
        app(PlaceInQueue::class)->place($ticket, $s['rg'], null, 'fixture', Move::RoutingRun);
    } else {
        app(PlaceInQueue::class)->place($ticket, $s['paymentsQueue'], null, 'fixture', Move::RoutingRun);
        DB::table('customers')->where('id', $ticket->customer_id)->update(['rg_flag' => true]);
    }
    $ticket = $ticket->fresh();
    expect($ticket->getAttribute('queue_id'))->toBe($how === 'outside' ? $s['paymentsQueue'] : $s['rg'], 'precondition: the fixture ticket is where the case says');

    return $ticket;
}

function ordinaryTicket(array $s, ?string $customerId = null): Ticket
{
    $conversation = $customerId === null ? conversationFixture()[1] : anotherConversation($s['tenant']->identifier(), 'ordinary', $customerId);
    $ticket = app(CreateTicket::class)->create(new NewTicket($conversation, TicketSource::Agent, departmentId: $s['payments']));
    app(PlaceInQueue::class)->place($ticket, $s['paymentsQueue'], null, 'fixture', Move::RoutingRun);

    return $ticket->fresh();
}

/** @return array{queue_id: ?string, department_id: ?string, assignee_id: ?string, status: string, merged_into: ?string} */
function whereItSits(Ticket $ticket): array
{
    return (array) DB::table('tickets')->where('id', $ticket->identifier())->first(['queue_id', 'department_id', 'assignee_id', 'status', 'merged_into']);
}

/** A problem body without the parts that differ per request. */
function neutralBody(Illuminate\Testing\TestResponse $response): array
{
    $body = (array) $response->json();
    unset($body['trace_id'], $body['instance']);

    return $body;
}

/**
 * The guard's ONE answer at a single-ticket door: 409, the stable code operation_refused and one calm sentence.
 * The agent has the ticket open, so it is not "not found"; and the body names no reason (Doc 08 BR-03).
 *
 * @return array<string, mixed> the neutral body, to compare between cases
 */
function assertCalmRefusal(Illuminate\Testing\TestResponse $response): array
{
    $response->assertStatus(409);
    $body = neutralBody($response);
    expect($body['code'] ?? null)->toBe('operation_refused')
        ->and($body['title'] ?? null)->toBe(__('foundation.error.operation_refused'))
        ->and($body['detail'] ?? null)->toBe(__('foundation.error.operation_refused'))
        ->and(array_key_exists('refusal_code', $body))->toBeFalse()
        ->and((string) json_encode($body))->not->toMatch('/\brg\b|responsible|gambl|gaming|flag|queue/i');

    return $body;
}

$cases = ['in the RG queue, customer flagged' => 'flagged', 'in the RG queue, put there by hand' => 'by_hand', 'customer flagged, ticket already outside the queue' => 'outside'];

// ── 1. Staff transfer (Doc 06 FR-22) ─────────────────────────────────────────

it('transfer: a held ticket is refused for EVERYONE, RG-permitted staff included — department, queue and holder unchanged', function (string $how) {
    $s = rgDoorScene();
    $ticket = heldTicket($s, $how);
    $before = whereItSits($ticket);

    foreach ([guardActor(PLAIN_STAFF, 'Guard Plain'), guardActor(RG_STAFF, 'Guard RG')] as $actor) {
        expect(fn () => app(TransferTicket::class)->transfer($ticket, $s['deposits'], $actor))->toThrow(TicketNotActionable::class);
    }
    expect(whereItSits($ticket))->toBe($before);
    expect(DB::table('outbox')->where('name', 'ticket.transferred')->count())->toBe(0);
})->with($cases);

it('transfer: an ordinary ticket still transfers as before', function () {
    $s = rgDoorScene();
    $ticket = ordinaryTicket($s);
    app(TransferTicket::class)->transfer($ticket, $s['deposits'], guardActor(PLAIN_STAFF, 'Guard Plain'));
    expect(whereItSits($ticket)['department_id'])->toBe($s['deposits']);
});

it('transfer DOOR: a held ticket gets ONE calm answer (409 operation_refused) — the same body for every kind of held ticket, with a department only or a queue named, assigned or not', function () {
    $s = rgDoorScene();
    $actor = guardActor(RG_STAFF, 'Guard RG');
    $bodies = [];
    foreach (['flagged', 'by_hand', 'outside'] as $how) {
        foreach ([['department_id' => $s['deposits']], ['department_id' => $s['deposits'], 'queue_id' => $s['depositsQueue']]] as $input) {
            foreach ([false, true] as $assigned) {
                $ticket = heldTicket($s, $how);
                if ($assigned) {
                    app(AssignTicket::class)->claim($ticket, guardActor(['tickets.view', 'tickets.status.change', 'tickets.assign_self'], 'Guard Holder'));
                }
                app(ListProjector::class)->recomputeTicket($ticket->identifier());
                $before = whereItSits($ticket);
                $refused = $this->actingAs($actor, 'staff')->postJson('https://localhost/inbox/t/'.$ticket->identifier().'/transfer', $input);
                bindTenant($s['tenant']);
                $bodies[] = assertCalmRefusal($refused);
                expect(whereItSits($ticket))->toBe($before);
            }
        }
    }
    expect(array_unique(array_map('json_encode', $bodies)))->toHaveCount(1, 'the answer differs between kinds of held ticket');

    // A ticket that does not exist for this actor is still "not found" — a different answer.
    $unknown = $this->actingAs($actor, 'staff')->postJson('https://localhost/inbox/t/'.(string) Illuminate\Support\Str::uuid7().'/transfer', ['department_id' => $s['deposits']]);
    $unknown->assertStatus(404);
});

// ── 3. Automation transfer (Doc 12 FR-03) ────────────────────────────────────

it('rule transfer: a rule that names a department AND a queue changes nothing on a held, assigned ticket — the action ends failed with a neutral reason', function (string $how) {
    $s = rgDoorScene();
    $ticket = heldTicket($s, $how);
    $holder = guardActor(['tickets.view', 'tickets.status.change', 'tickets.assign_self'], 'Guard Holder');
    app(AssignTicket::class)->claim($ticket, $holder);
    $before = whereItSits($ticket);

    $actions = [['type' => 'transfer_department', 'department_id' => $s['deposits'], 'queue_id' => $s['depositsQueue']]];
    $executionId = automationActionScene($s['tenant'], $ticket, $actions);
    $outcomes = runChain($executionId, $actions);

    expect($outcomes[0]['outcome'])->toBe('failed')->and($outcomes[0]['reason'])->toBe('transfer_refused');
    expect(json_encode($outcomes[0]))->not->toMatch('/\brg\b|responsible|gambl|gaming|flag/i');
    expect(whereItSits($ticket))->toBe($before);
})->with($cases);

// ── 4. Assign to another person (Doc 06 FR-15 / Doc 11 FR-15) ─────────────────

it('assign door: only RG-permitted staff (supervision.reassign AND customers.rg_flag.view) give a held ticket to a person — and that act is audited high-visibility', function (string $how) {
    $s = rgDoorScene();
    $ticket = heldTicket($s, $how);
    $target = guardActor(['tickets.view'], 'Guard Target');

    $noSupervision = guardActor(['tickets.view', 'tickets.status.change', 'tickets.assign', 'customers.rg_flag.view'], 'Guard RG View Only');
    foreach ([guardActor(PLAIN_STAFF, 'Guard Plain'), $noSupervision] as $actor) {
        expect(fn () => app(AssignTicket::class)->assign($ticket, $target, $actor))->toThrow(TicketNotActionable::class);
    }
    expect(whereItSits($ticket)['assignee_id'])->toBeNull();
    expect(DB::table('audit_log')->where('action_key', 'routing.manual_reassign')->count())->toBe(0);

    $rgStaff = guardActor(RG_STAFF, 'Guard RG');
    app(AssignTicket::class)->assign($ticket, $target, $rgStaff);
    $after = whereItSits($ticket);
    expect($after['assignee_id'])->toBe($target->identifier())->and($after['queue_id'])->toBe($ticket->getAttribute('queue_id'));
    $audit = (array) json_decode((string) DB::table('audit_log')->where('action_key', 'routing.manual_reassign')->where('entity_id', $ticket->identifier())->value('payload'), true);
    expect($audit['held'])->toBeTrue()
        ->and($audit['from_queue_is_rg'])->toBe($how !== 'outside')
        ->and($audit['new_assignee_id'])->toBe($target->identifier());
})->with($cases);

it('assign DOOR: the refusal is the one calm answer (409 operation_refused); the claim by a person who works the queue stays the normal path', function () {
    $s = rgDoorScene();
    $ticket = heldTicket($s, 'flagged');
    app(ListProjector::class)->recomputeTicket($ticket->identifier());
    $actor = guardActor(PLAIN_STAFF, 'Guard Plain');
    $target = guardActor(['tickets.view'], 'Guard Target');

    $refused = $this->actingAs($actor, 'staff')->postJson('https://localhost/inbox/t/'.$ticket->identifier().'/assign', ['assignee_id' => $target->identifier()]);
    bindTenant($s['tenant']);
    assertCalmRefusal($refused);
    expect(whereItSits($ticket)['assignee_id'])->toBeNull();

    // The normal working path: a person claims the ticket for themselves.
    $worker = guardActor(['tickets.view', 'tickets.status.change', 'tickets.assign_self'], 'Guard Holder');
    app(AssignTicket::class)->claim($ticket, $worker);
    expect(whereItSits($ticket)['assignee_id'])->toBe($worker->identifier())->and(whereItSits($ticket)['queue_id'])->toBe($s['rg']);
});

it('reassign (supervisor door): the refusal names no reason — it is the one calm answer', function () {
    $s = rgDoorScene();
    $ticket = heldTicket($s, 'flagged');
    $plain = guardActor(PLAIN_STAFF, 'Guard Plain');
    $target = guardActor(['tickets.view'], 'Guard Target');

    $thrown = null;
    try {
        app(Reassign::class)->reassign($ticket, $target, $plain);
    } catch (RoutingRefused $e) {
        $thrown = $e;
    }
    expect($thrown)->not->toBeNull()
        ->and($thrown->refusalCode)->toBe('operation_refused')
        ->and($thrown->getMessage())->not->toMatch('/\brg\b|responsible|gambl|gaming|flag/i');
    expect(DB::table('routing_decisions')->where('ticket_id', $ticket->identifier())->where('trigger', 'manual')->count())->toBe(0);

    $done = app(Reassign::class)->reassign($ticket, $target, guardActor(RG_STAFF, 'Guard RG'));
    expect($done['from_queue_is_rg'])->toBeTrue();
    expect(DB::table('audit_log')->where('action_key', 'routing.manual_reassign')->where('entity_id', $ticket->identifier())->count())->toBe(1, 'the exception is audited exactly once');
});

// ── 5. Unassign (advisor ruling: unchanged) ─────────────────────────────────

it('unassign: staff without the RG right may return a held ticket to its queue — it REMAINS in the RG queue', function () {
    $s = rgDoorScene();
    $ticket = heldTicket($s, 'flagged');
    $holder = guardActor(['tickets.view', 'tickets.status.change', 'tickets.assign_self'], 'Guard Holder');
    app(AssignTicket::class)->claim($ticket, $holder);

    app(AssignTicket::class)->unassign($ticket->fresh(), guardActor(PLAIN_STAFF, 'Guard Plain'));

    expect(whereItSits($ticket)['assignee_id'])->toBeNull()->and(whereItSits($ticket)['queue_id'])->toBe($s['rg']);
});

// ── 6. Merge (Doc 06 FR-20) ──────────────────────────────────────────────────

it('merge: a held ticket is never merged INTO an ordinary one, by anyone — the source stays open where it sits', function () {
    $s = rgDoorScene();
    $source = heldTicket($s, 'by_hand');
    $target = ordinaryTicket($s, (string) $source->customer_id);
    $before = whereItSits($source);

    foreach ([guardActor(PLAIN_STAFF, 'Guard Plain'), guardActor(RG_STAFF, 'Guard RG')] as $actor) {
        expect(fn () => app(MergeTickets::class)->merge([$source], $target, $actor))->toThrow(TicketNotActionable::class);
    }
    expect(whereItSits($source))->toBe($before);
});

it('merge: an ordinary ticket merged INTO a ticket in the RG queue is allowed — nothing leaves the queue', function () {
    $s = rgDoorScene();
    $target = heldTicket($s, 'by_hand');
    $source = ordinaryTicket($s, (string) $target->customer_id);

    app(MergeTickets::class)->merge([$source], $target, guardActor(PLAIN_STAFF, 'Guard Plain'));

    expect(whereItSits($source)['merged_into'])->toBe($target->identifier())->and(whereItSits($target)['queue_id'])->toBe($s['rg']);
});

it('merge: a FLAGGED customer\'s ticket that lies outside the RG queue may be merged INTO that customer\'s ticket in the RG queue — and into no ordinary one', function () {
    $s = rgDoorScene();
    $source = heldTicket($s, 'outside');
    $target = ordinaryTicket($s, (string) $source->customer_id);
    app(RoutingPipeline::class)->route($target, 'created');   // the customer is flagged: routing puts this one into the RG queue
    expect(whereItSits($target)['queue_id'])->toBe($s['rg']);
    $ordinaryTarget = ordinaryTicket($s, (string) $source->customer_id);
    $actor = guardActor(PLAIN_STAFF, 'Guard Plain');

    expect(fn () => app(MergeTickets::class)->merge([$source], $ordinaryTarget, $actor))->toThrow(TicketNotActionable::class);
    app(MergeTickets::class)->merge([$source->fresh()], $target->fresh(), $actor);

    expect(whereItSits($source)['merged_into'])->toBe($target->identifier());
});

it('a company WITHOUT an RG queue is not blocked: a flagged customer\'s ticket is transferred, assigned and marked as before', function () {
    $s = rgDoorScene();
    DB::table('queues')->where('id', $s['rg'])->update(['is_rg' => false]);   // fixture: this company has no special queue
    $actor = guardActor([...PLAIN_STAFF, 'tickets.spam.mark'], 'Guard Plain Spam');
    $receiver = guardActor(PLAIN_STAFF, 'Guard Receiver');
    [$a, $b, $c] = [heldTicket($s, 'outside'), heldTicket($s, 'outside'), heldTicket($s, 'outside')];

    app(TransferTicket::class)->transfer($a, $s['deposits'], $actor);
    app(AssignTicket::class)->assign($b, $receiver, $actor);
    app(App\Domain\Tickets\Spam\SpamTicket::class)->mark($c, $actor, 'looks like an advert, not a request');

    expect(whereItSits($a)['department_id'])->toBe($s['deposits'])
        ->and(whereItSits($b)['assignee_id'])->toBe($receiver->identifier())
        ->and(whereItSits($c)['status'])->toBe('spam');
});

it('assign door, the permitted exception: the ticket stays in its queue with the new holder, and the audit row says "held"', function () {
    $s = rgDoorScene();
    $ticket = heldTicket($s, 'flagged');
    $actor = guardActor(RG_STAFF, 'Guard RG');
    $receiver = guardActor(PLAIN_STAFF, 'Guard Receiver');

    app(AssignTicket::class)->assign($ticket, $receiver, $actor);

    expect(whereItSits($ticket))->toMatchArray(['queue_id' => $s['rg'], 'assignee_id' => $receiver->identifier()]);
    $row = DB::table('audit_log')->where('action_key', 'routing.manual_reassign')->where('entity_id', $ticket->identifier())->orderByDesc('id')->first();
    expect((array) json_decode((string) $row->payload, true))->toMatchArray(['held' => true, 'from_queue_is_rg' => true]);
});

it('assign door, the permitted exception, with a REAL commit: the ticket leaves the waiting set of its queue once the assignment is committed (FS-02)', function () {
    $s = rgDoorScene();
    $ticket = heldTicket($s, 'flagged');
    $actor = guardActor(RG_STAFF, 'Guard RG');
    $receiver = guardActor(PLAIN_STAFF, 'Guard Receiver');

    onRealWorker($s['tenant']->identifier(), function () use ($s, $ticket, $actor, $receiver): void {
        $waiting = app(App\Domain\Routing\Waiting\WaitingSets::class);
        $waiting->keepOrAddLast($s['rg'], $ticket->identifier());

        app(AssignTicket::class)->assign($ticket, $receiver, $actor);

        expect(whereItSits($ticket))->toMatchArray(['queue_id' => $s['rg'], 'assignee_id' => $receiver->identifier()])
            ->and($waiting->position($s['rg'], $ticket->identifier()))->toBeNull('a ticket somebody holds is still waiting');
    });
});

it('reassign (supervisor door), the permitted exception: the ticket leaves the waiting set of its queue, and the audit row says "held", as the assign door does', function () {
    $s = rgDoorScene();
    $ticket = heldTicket($s, 'flagged');
    $waiting = app(App\Domain\Routing\Waiting\WaitingSets::class);
    $waiting->keepOrAddLast($s['rg'], $ticket->identifier());
    $actor = guardActor(RG_STAFF, 'Guard RG');
    $receiver = guardActor(PLAIN_STAFF, 'Guard Receiver');

    app(Reassign::class)->reassign($ticket, $receiver, $actor);

    expect($waiting->position($s['rg'], $ticket->identifier()))->toBeNull()
        ->and(whereItSits($ticket))->toMatchArray(['queue_id' => $s['rg'], 'assignee_id' => $receiver->identifier()]);
    $row = DB::table('audit_log')->where('action_key', 'routing.manual_reassign')->where('entity_id', $ticket->identifier())->orderByDesc('id')->first();
    expect((array) json_decode((string) $row->payload, true))->toMatchArray(['held' => true, 'from_queue_is_rg' => true]);
});

// ── 7. Restructure wizards (Doc 11 FR-01 / FR-18) ────────────────────────────

it('delete-queue wizard: the tickets of the RG queue move to the REPLACEMENT RG queue and only there', function () {
    $s = rgDoorScene();
    $operator = grantAllPermissions(ticketActor([]));
    $ticket = heldTicket($s, 'flagged', departmentId: $s['rgDepartment']);
    // The RG queue is its department's default: give the department another default first (EC-10).
    $other = app(QueueWriter::class)->create($s['rgDepartment'], 'Guard secondary', $operator->identifier());
    app(DepartmentWriter::class)->update($s['rgDepartment'], ['default_queue_id' => $other], $operator->identifier());
    $confirm = app(ReferenceInventory::class)->confirmationFor(app(ReferenceInventory::class)->ticketsOfQueue($s['rg']));

    expect(fn () => app(DeleteQueueWizard::class)->execute($s['rg'], ['target_queue_id' => $s['paymentsQueue'], 'replacement_rg_queue_id' => $s['depositsQueue']], $confirm, $operator))
        ->toThrow(RestructureRefused::class, 'replacement_rg_target_required');
    expect(whereItSits($ticket)['queue_id'])->toBe($s['rg']);

    app(DeleteQueueWizard::class)->execute($s['rg'], ['target_queue_id' => $s['depositsQueue'], 'replacement_rg_queue_id' => $s['depositsQueue']], $confirm, $operator);
    expect(whereItSits($ticket)['queue_id'])->toBe($s['depositsQueue'])
        ->and((bool) DB::table('queues')->where('id', $s['depositsQueue'])->value('is_rg'))->toBeTrue();
});

it('delete-department wizard: tickets in the department\'s RG queue go to the replacement RG queue, its ordinary tickets to the chosen target', function () {
    $s = rgDoorScene();
    $operator = grantAllPermissions(ticketActor([]));
    $held = heldTicket($s, 'flagged', departmentId: $s['rgDepartment']);
    [, $conversation] = conversationFixture();
    $plain = app(CreateTicket::class)->create(new NewTicket($conversation, TicketSource::Agent, departmentId: $s['rgDepartment']));
    $side = app(QueueWriter::class)->create($s['rgDepartment'], 'Guard side queue', $operator->identifier());
    app(PlaceInQueue::class)->place($plain, $side, null, 'fixture', Move::RoutingRun);
    $confirm = app(ReferenceInventory::class)->confirmationFor(app(ReferenceInventory::class)->ticketsOfDepartment($s['rgDepartment']));

    app(DeleteDepartmentWizard::class)->execute($s['rgDepartment'], ['target_queue_id' => $s['paymentsQueue'], 'replacement_rg_queue_id' => $s['depositsQueue']], $confirm, $operator);

    expect(whereItSits($held)['queue_id'])->toBe($s['depositsQueue'], 'a ticket of the RG queue was moved to an ordinary queue (N-11)')
        ->and(whereItSits($plain)['queue_id'])->toBe($s['paymentsQueue'])
        ->and((bool) DB::table('queues')->where('id', $s['depositsQueue'])->value('is_rg'))->toBeTrue();
});

// ── 8. Split (Doc 06 FR-21): no change — routing forces the queue ─────────────

it('split: the new ticket of a flagged customer is routed into the RG queue whatever department the splitter chose', function () {
    $s = rgDoorScene();
    $origin = heldTicket($s, 'flagged');
    $message = reopenCustomerMessage($s['tenant']->identifier(), (string) $origin->conversation_id);

    $new = app(SplitTicket::class)->split($origin, [$message], guardActor(PLAIN_STAFF, 'Guard Plain'), departmentId: $s['deposits']);
    app(RoutingPipeline::class)->route($new, 'created', ['explicit_department_id' => $s['deposits']]);   // what TicketCreatedRouter does

    expect(whereItSits($new)['queue_id'])->toBe($s['rg']);
});

// ── The system writers ────────────────────────────────────────────────────────

it('routing run: a flagged customer\'s ticket in the RG queue stays there on every re-route trigger', function (string $trigger) {
    $s = rgDoorScene();
    $ticket = heldTicket($s, 'flagged');

    app(RoutingPipeline::class)->route($ticket, $trigger, ['explicit_department_id' => $s['payments']]);

    expect(whereItSits($ticket)['queue_id'])->toBe($s['rg']);
})->with(['availability', 'unassigned', 'reopened', 'transferred', 'automation', 'orphan']);

it('the queue writer itself refuses: no caller can place a held ticket in an ordinary queue by naming a staff or rule move', function (Move $move) {
    $s = rgDoorScene();
    $ticket = heldTicket($s, 'flagged');

    expect(fn () => app(PlaceInQueue::class)->place($ticket, $s['paymentsQueue'], null, 'fixture', $move))->toThrow(TicketNotActionable::class);
    expect(whereItSits($ticket)['queue_id'])->toBe($s['rg']);
})->with([Move::StaffTransfer, Move::RuleTransfer, Move::Restructure, Move::Merge, Move::EngineErrorPark, Move::RoutingRun]);
