<?php

declare(strict_types=1);

use App\Domain\Inbox\ReadModels\ListProjector;
use App\Domain\Inbox\Status\AgentStatus;
use App\Domain\Inbox\Views\SavedViewFilters;
use App\Domain\Org\Membership\DepartmentAccess;
use App\Domain\Org\Seeding\OrganizationSeeder;
use App\Domain\Routing\Pipeline\RoutingPipeline;
use App\Domain\Tickets\Creation\CreateTicket;
use App\Domain\Tickets\Creation\NewTicket;
use App\Domain\Tickets\Creation\TicketSource;
use App\Domain\Tickets\Guards\Move;
use App\Domain\Tickets\Placement\PlaceInQueue;
use App\Domain\Tickets\Storage\TicketScope;
use App\Domain\Tickets\Transfer\TransferTicket;
use App\Jobs\Customers\CustomerSearchIndexer;
use App\Jobs\Inbox\IndexSearchDocuments;
use App\Jobs\Inbox\ListProjectorConsumer;
use App\Models\Role;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Events\ConsumerRegistry;
use App\Support\Rbac\CapabilityCacheInvalidator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/*
|--------------------------------------------------------------------------
| Doc 11 FR-03 / FR-15, Doc 03 FR-03, Doc 08 BR-03 — A TICKET TAKES ITS QUEUE'S DEPARTMENT
|--------------------------------------------------------------------------
| A queue belongs to exactly one department. A ticket that routing put in a queue and that kept no
| department was outside every Team and Department scope: the leads of that department did not see
| it, and routing could not give it to an agent who works in that scope.
*/

/** @return array{department: string, queue: string} */
function placeOf(string $slug): array
{
    $row = DB::table('departments')->where('slug', $slug)->first(['id', 'default_queue_id']);

    return ['department' => (string) $row->id, 'queue' => (string) $row->default_queue_id];
}

function placesScene(): void
{
    activateTenant(createTenant());
    app(OrganizationSeeder::class)->seed();
}

/** Somebody whose ticket scope is their department's, with access to that department and its queue. */
function departmentPerson(string $departmentId, string $name, string $scope = 'Dept'): User
{
    $role = Role::query()->create([
        'name' => $name, 'color' => 'role-agent', 'permissions' => ['tickets.view', 'conversations.view'],
        'scopes' => ['tickets' => $scope, 'conversations' => $scope, 'customers' => $scope, 'reports' => $scope],
    ]);
    $user = User::factory()->create();
    $user->forceFill(['role_id' => $role->getKey()])->save();
    app(DepartmentAccess::class)->grant($user->identifier(), $departmentId, $user->identifier());
    app(CapabilityCacheInvalidator::class)->forgetUser($user);

    return $user;
}

function routedTicket(): Ticket
{
    [, $conversation] = conversationFixture();

    return app(CreateTicket::class)->create(new NewTicket($conversation, TicketSource::Agent));
}

it('a ticket that routing puts in a queue has the department of that queue, in the row and in the list', function () {
    placesScene();
    $general = placeOf('general');
    $ticket = routedTicket();
    expect($ticket->getAttribute('department_id'))->toBeNull();

    app(RoutingPipeline::class)->route($ticket, 'created');
    runListProjector(relayOutboxRow('ticket.waiting'));

    $row = DB::table('tickets')->where('id', $ticket->identifier())->first(['queue_id', 'department_id']);
    expect($row->queue_id)->toBe($general['queue'])->and($row->department_id)->toBe($general['department']);
    expect(ConsumerRegistry::consumersFor('ticket.waiting'))->toContain(ListProjectorConsumer::class, CustomerSearchIndexer::class);
    $item = DB::table('ticket_list_items')->where('ticket_id', $ticket->identifier())->first(['queue_id', 'department_id']);
    expect($item->queue_id)->toBe($general['queue'])->and($item->department_id)->toBe($general['department']);
});

it('FR-03 of Doc 03: the people of that department see the waiting ticket; the people of another one do not', function () {
    placesScene();
    $general = placeOf('general');
    $lead = departmentPerson($general['department'], 'Places General Lead');
    $other = departmentPerson(placeOf('payments')['department'], 'Places Payments Lead');
    $ticket = routedTicket();
    expect(app(TicketScope::class)->visible($lead, $ticket->identifier()))->toBeFalse();

    app(RoutingPipeline::class)->route($ticket, 'created');

    expect(app(TicketScope::class)->visible($lead, $ticket->identifier()))->toBeTrue()
        ->and(app(TicketScope::class)->visible($other, $ticket->identifier()))->toBeFalse();
});

it('FR-15: routing gives the ticket to an online agent whose scope is the department', function () {
    placesScene();
    $agent = departmentPerson(placeOf('general')['department'], 'Places General Agent');
    app(AgentStatus::class)->set($agent, 'online');
    $ticket = routedTicket();

    app(RoutingPipeline::class)->route($ticket, 'created');

    expect(DB::table('tickets')->where('id', $ticket->identifier())->value('assignee_id'))->toBe($agent->identifier());
});

it('a move to a queue of another department takes the ticket there', function () {
    placesScene();
    $ticket = routedTicket();
    app(RoutingPipeline::class)->route($ticket, 'created');

    $payments = placeOf('payments');
    $moved = app(PlaceInQueue::class)->place($ticket->refresh(), $payments['queue'], null, 'test', Move::RoutingRun);

    expect($moved->getAttribute('department_id'))->toBe($payments['department']);
});

/** A ticket in the gambling-help queue, projected into the list. */
function shieldedTicket(): Ticket
{
    $ticket = routedTicket();
    app(PlaceInQueue::class)->place($ticket, placeOf('responsible-gaming')['queue'], null, 'test', Move::RoutingRun);
    runListProjector(relayOutboxRow('ticket.waiting'));

    return $ticket->refresh();
}

it('BR-03 of Doc 08: the thread and the timeline name the gambling-help place only to the people who may see the flag', function () {
    placesScene();
    $place = placeOf('responsible-gaming');
    $ticket = shieldedTicket();
    $url = fn (string $path): string => 'https://localhost/inbox/'.$path;

    $cases = [
        [ticketActor(['tickets.view', 'conversations.view'], 'Places Viewer'), null, null],
        [ticketActor(['tickets.view', 'conversations.view', 'customers.rg_flag.view'], 'Places Flag Viewer'), $place['department'], $place['queue']],
    ];
    foreach ($cases as [$viewer, $department, $queue]) {
        $thread = $this->actingAs($viewer, 'staff')->getJson($url('thread/'.$ticket->conversation_id))->assertOk();
        expect($thread->json('tickets.0.department_id'))->toBe($department)
            ->and($thread->json('tickets.0.queue_id'))->toBe($queue)->and($thread->json('tickets.0.department_name') === null)->toBe($department === null);
        $waiting = collect((array) $this->getJson($url('t/'.$ticket->identifier().'/timeline'))->assertOk()->json('rows'))->firstWhere('name', 'ticket.waiting');
        expect($waiting)->not->toBeNull()->and($waiting['detail']['queue'] ?? null)->toBe($queue);
    }
});

it('BR-03: any other department is named to everybody who may open the ticket', function () {
    placesScene();
    $ticket = routedTicket();
    app(RoutingPipeline::class)->route($ticket, 'created');
    runListProjector(relayOutboxRow('ticket.waiting'));

    $department = placeOf('general')['department'];
    $this->actingAs(ticketActor(['tickets.view', 'conversations.view'], 'Places Any Viewer'), 'staff')
        ->getJson('https://localhost/inbox/thread/'.$ticket->conversation_id)->assertOk()
        ->assertJsonPath('tickets.0.department_id', $department);
});

it('a saved view by queue or department finds the tickets that lie there, and never the gambling-help ones', function () {
    placesScene();
    $general = placeOf('general');
    $shielded = placeOf('responsible-gaming');
    $ticket = routedTicket();
    app(RoutingPipeline::class)->route($ticket, 'created');
    runListProjector(relayOutboxRow('ticket.waiting'));
    shieldedTicket();

    foreach ([
        [['queue_id' => $general['queue']], [$ticket->identifier()]],
        [['department_id' => $general['department']], [$ticket->identifier()]],
        [['queue_id' => $shielded['queue']], []],
        [['department_id' => $shielded['department']], []],
    ] as [$filters, $expected]) {
        $sql = SavedViewFilters::sql(DB::table('ticket_list_items as li'), $filters)->pluck('li.ticket_id')->all();
        $perRow = DB::table('ticket_list_items')->get()->filter(fn (object $row): bool => SavedViewFilters::matches($filters, $row))->pluck('ticket_id')->values()->all();
        expect($sql)->toBe($expected)->and($perRow)->toBe($expected, 'the two forms of the filter disagree');
    }
});

it('tickets:places-refresh completes the tickets of before, leaves a chosen department alone, and may run twice', function () {
    placesScene();
    Queue::fake([IndexSearchDocuments::class]);
    $general = placeOf('general');
    $payments = placeOf('payments');
    [$old, $chosen, $unplaced] = [routedTicket(), routedTicket(), routedTicket()];
    DB::table('tickets')->where('id', $old->identifier())->update(['queue_id' => $general['queue']]);
    DB::table('tickets')->where('id', $chosen->identifier())->update(['queue_id' => $general['queue'], 'department_id' => $payments['department']]);
    $tenant = (string) $old->getAttribute('tenant_id');

    $this->artisan('tickets:places-refresh', ['--tenant' => $tenant])->expectsOutput("{$tenant}: 1 ticket(s) got their department, 2 read again")->assertSuccessful();
    $this->artisan('tickets:places-refresh', ['--tenant' => $tenant])->expectsOutput("{$tenant}: 0 ticket(s) got their department, 0 read again")->assertSuccessful();

    $department = fn (Ticket $t): ?string => DB::table('tickets')->where('id', $t->identifier())->value('department_id');
    expect($department($old))->toBe($general['department'])
        ->and($department($chosen))->toBe($payments['department'])
        ->and($department($unplaced))->toBeNull()
        ->and(DB::table('ticket_list_items')->where('ticket_id', $old->identifier())->value('department_id'))->toBe($general['department']);
    Queue::assertPushed(IndexSearchDocuments::class, 2); // the second run found nothing left to do
});

it('tickets:places-refresh goes on where it was stopped, and leaves search alone where only the queue was missing', function () {
    placesScene();
    Queue::fake([IndexSearchDocuments::class]);
    $general = placeOf('general');
    $tickets = [routedTicket(), routedTicket(), routedTicket()];
    foreach ($tickets as $ticket) {
        DB::table('tickets')->where('id', $ticket->identifier())->update(['queue_id' => $general['queue'], 'department_id' => $general['department']]);
        app(ListProjector::class)->recomputeTicket($ticket->identifier());
    }
    DB::table('ticket_list_items')->where('ticket_id', $tickets[1]->identifier())->update(['queue_id' => null]); // as before this change
    DB::table('tickets')->where('id', $tickets[2]->identifier())->update(['department_id' => null]);
    $tenant = (string) $tickets[0]->getAttribute('tenant_id');

    $this->artisan('tickets:places-refresh', ['--tenant' => $tenant])->expectsOutput("{$tenant}: 1 ticket(s) got their department, 2 read again")->assertSuccessful();

    Queue::assertPushed(IndexSearchDocuments::class, 1);
    expect(DB::table('ticket_list_items')->where('queue_id', $general['queue'])->where('department_id', $general['department'])->count())->toBe(3);
});

it('FR-22 of Doc 06: a rule that names a queue of another department moves the ticket there, and everything says so: the holder, the event, the audit entry', function () {
    placesScene();
    [$general, $payments] = [placeOf('general'), placeOf('payments')];
    $ticket = routedTicket();
    $holder = departmentPerson($general['department'], 'Places Kept Holder');
    DB::table('tickets')->where('id', $ticket->identifier())->update(['assignee_id' => $holder->identifier(), 'department_id' => $general['department']]);

    $moved = app(TransferTicket::class)->transferBySystem($ticket->refresh(), $general['department'], 'rule:fixture', $payments['queue'])->refresh();

    expect($moved->getAttribute('department_id'))->toBe($payments['department'])
        ->and($moved->assignee_id)->toBeNull('the holder works in the other department and would not see the ticket any more');
    $event = json_decode((string) DB::table('outbox')->where('name', 'ticket.transferred')->value('payload'), true);
    $audit = json_decode((string) DB::table('audit_log')->where('action_key', 'ticket.transferred')->value('payload'), true);
    expect($event['new_department_id'])->toBe($payments['department'])->and($event['assignee_retained'])->toBeFalse()
        ->and($audit['new_department_id'])->toBe($payments['department']);
});
