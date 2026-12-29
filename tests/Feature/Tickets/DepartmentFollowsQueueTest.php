<?php

declare(strict_types=1);

use App\Domain\Customers\Rg\RgFlagService;
use App\Domain\Customers\Search\CustomerSearch;
use App\Domain\Customers\Search\CustomerSearchDocuments;
use App\Domain\Inbox\Search\SearchProxy;
use App\Domain\Inbox\Status\AgentStatus;
use App\Domain\Org\Seeding\OrganizationSeeder;
use App\Domain\Org\Structure\QueueWriter;
use App\Domain\Routing\Pipeline\RoutingPipeline;
use App\Domain\Routing\Strategies\AssignmentStrategy;
use App\Domain\Tickets\Creation\CreateTicket;
use App\Domain\Tickets\Creation\NewTicket;
use App\Domain\Tickets\Creation\TicketSource;
use App\Domain\Tickets\Placement\PlaceInQueue;
use App\Domain\Tickets\Transfer\TransferTicket;
use App\Jobs\Customers\CustomerSearchIndexer;
use App\Jobs\Inbox\ListProjectorConsumer;
use App\Jobs\Routing\TicketCreatedRouter;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Events\ConsumerRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| Doc 11 FR-08 / A-49 / A-50, Doc 03 FR-06, Doc 07 SEC-01 — a queue's department reaches the ticket
|--------------------------------------------------------------------------
| Staff with the scope Team or Department see a ticket through tickets.department_id. Placement
| wrote the queue only, so no such person could see, find or be given a new ticket. Placement
| FILLS an empty department; only a transfer CHANGES one. The gambling-help queue (queues.is_rg)
| is left out: its department would tell staff without the RG permission who is flagged
| (Doc 08 BR-03).
*/

/** @return array{0: string, 1: string, 2: string} [tenantId, departmentId, queueId] of the seeded department */
function departmentScene(string $slug = 'general'): array
{
    $tenant = createTenant();
    app(OrganizationSeeder::class)->seed();
    /** @var object{id: string, default_queue_id: string} $department */
    $department = DB::table('departments')->where('slug', $slug)->first(['id', 'default_queue_id']);

    return [$tenant->identifier(), $department->id, $department->default_queue_id];
}

/** A new ticket, created and routed through the real doors, with every copy brought up to date. */
function routedTicket(): Ticket
{
    [, $conversation] = conversationFixture();
    $ticket = app(CreateTicket::class)->create(new NewTicket($conversation, TicketSource::Agent));
    (new TicketCreatedRouter(relayOutboxRow('ticket.created')))->handle(app(RoutingPipeline::class));

    return $ticket->refresh();
}

function joinDepartment(User $user, string $departmentId): User
{
    DB::table('user_departments')->insert([
        'id' => (string) Str::uuid7(), 'tenant_id' => app(App\Support\Tenancy\TenantContext::class)->tenantId(),
        'user_id' => $user->identifier(), 'department_id' => $departmentId, 'kind' => 'direct',
    ]);

    return $user;
}

/** Staff who see one department's tickets: scope Dept through membership, scope Team through a team on the queue. */
function departmentStaff(string $level, string $departmentId, string $queueId): User
{
    $tenantId = app(App\Support\Tenancy\TenantContext::class)->tenantId();
    $user = inboxScopedActor($level, 'Fixture '.$level.' Staff');
    if ($level === 'Dept') {
        return joinDepartment($user, $departmentId);
    }
    $teamId = (string) Str::uuid7();
    DB::table('teams')->insert(['id' => $teamId, 'tenant_id' => $tenantId, 'name' => 'Fixture Team '.Str::random(4)]);
    DB::table('team_members')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $tenantId, 'team_id' => $teamId, 'user_id' => $user->identifier()]);
    DB::table('queue_teams')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $tenantId, 'queue_id' => $queueId, 'team_id' => $teamId]);

    return $user;
}

it('placement fills an EMPTY department from the queue — without a second event, and never over a department that is already there', function (): void {
    [, $general, $generalQueue] = departmentScene();
    $payments = (string) DB::table('departments')->where('slug', 'payments')->value('id');

    $ticket = routedTicket();
    expect($ticket->getAttribute('queue_id'))->toBe($generalQueue)
        ->and($ticket->department_id)->toBe($general)
        ->and(DB::table('outbox')->where('name', 'ticket.transferred')->count())->toBe(0);

    [, $conversation] = conversationFixture();
    $explicit = app(CreateTicket::class)->create(new NewTicket($conversation, TicketSource::Agent, departmentId: $payments));
    app(PlaceInQueue::class)->place($explicit, $generalQueue, null, 'test');
    expect($explicit->refresh()->department_id)->toBe($payments, 'placement CHANGED a department — only a transfer may');
});

it('the emergency path (the engine failed, FS-04) fills the department of the queue the ticket is parked in', function (): void {
    [, $general, $generalQueue] = departmentScene();
    [, $conversation] = conversationFixture();
    $ticket = app(CreateTicket::class)->create(new NewTicket($conversation, TicketSource::Agent));
    app()->instance(AssignmentStrategy::class, new class implements AssignmentStrategy
    {
        public function name(): string
        {
            return 'broken';
        }

        public function order(string $queueId, array $routable, array $ticket): array
        {
            throw new LogicException('fixture: the engine fails');
        }
    });

    $result = app(RoutingPipeline::class)->route($ticket, 'created', []);

    expect($result['outcome'])->toBe('parked_error')
        ->and($ticket->refresh()->getAttribute('queue_id'))->toBe($generalQueue)
        ->and($ticket->department_id)->toBe($general);
});

it('a transfer still decides the department', function (): void {
    departmentScene();
    $payments = DB::table('departments')->where('slug', 'payments')->first(['id', 'default_queue_id']);
    $admin = ticketActor(['tickets.department.change', 'tickets.view'], 'Fixture Transfer Admin');
    $ticket = routedTicket();

    app(TransferTicket::class)->transfer($ticket, $payments->id, $admin, $payments->default_queue_id);

    expect($ticket->refresh()->department_id)->toBe($payments->id)
        ->and($ticket->getAttribute('queue_id'))->toBe($payments->default_queue_id);
});

it('Doc 08 BR-03: a ticket placed in the gambling-help queue gets NO department — found by the queue\'s mark, not by its name', function (): void {
    departmentScene();
    // The name says nothing: the marked queue is called something else here.
    DB::table('queues')->where('is_rg', true)->update(['name' => 'Fixture Quiet Queue']);
    $rgQueue = (string) DB::table('queues')->where('is_rg', true)->value('id');
    [, $conversation] = conversationFixture();
    $ticket = app(CreateTicket::class)->create(new NewTicket($conversation, TicketSource::Agent));
    app(RgFlagService::class)->set((string) $ticket->customer_id, 'fixture: chasing losses', 'staff', User::factory()->create()->identifier());

    (new TicketCreatedRouter(relayOutboxRow('ticket.created')))->handle(app(RoutingPipeline::class));

    $ticket->refresh();
    expect($ticket->getAttribute('queue_id'))->toBe($rgQueue)
        ->and($ticket->department_id)->toBeNull();
});

it('Doc 03 FR-06: with nobody online, a new ticket is visible to the staff of its department — list and thread — and to nobody of another department', function (string $level): void {
    [$tenantId, $general, $generalQueue] = departmentScene();
    activateTenant(App\Models\Tenant::query()->findOrFail($tenantId));
    $payments = DB::table('departments')->where('slug', 'payments')->first(['id', 'default_queue_id']);

    $ticket = routedTicket();
    runListProjector(relayOutboxRow('ticket.created'));

    $ours = departmentStaff($level, $general, $generalQueue);
    $theirs = departmentStaff($level, $payments->id, $payments->default_queue_id);

    $list = fn (User $user): array => array_column((array) $this->actingAs($user, 'staff')
        ->getJson('https://localhost/inbox/list?view=unassigned')->assertOk()->json('rows'), 'ticket_id');
    $thread = fn (User $user): int => $this->actingAs($user, 'staff')
        ->getJson('https://localhost/inbox/thread/'.$ticket->conversation_id)->getStatusCode();

    expect($list($ours))->toBe([$ticket->identifier()])
        ->and($thread($ours))->toBe(200)
        ->and($list($theirs))->toBe([])
        ->and($thread($theirs))->toBe(404);
})->with(['Dept', 'Team']);

it('the queue placement refreshes the list row and both searches: the row and the search keep a COPY of the department', function (): void {
    [$tenantId, $general, $generalQueue] = departmentScene();
    $staff = departmentStaff('Dept', $general, $generalQueue);
    [, $conversation] = conversationFixture();
    $ticket = app(CreateTicket::class)->create(new NewTicket($conversation, TicketSource::Agent));
    DB::table('tickets')->where('id', $ticket->identifier())->update(['subject' => 'kudu-new-ticket']);
    DB::table('customers')->where('id', $ticket->customer_id)->update(['display_name' => 'Kudu Fixture']);
    // The copies are written BEFORE the queue is known — the order of a real new ticket.
    runListProjector(relayOutboxRow('ticket.created'));
    app(CustomerSearchDocuments::class)->writeFor((string) $ticket->customer_id);

    try {
        (new TicketCreatedRouter(DB::table('events')->where('name', 'ticket.created')->value('id')))->handle(app(RoutingPipeline::class));
        $waiting = relayOutboxRow('ticket.waiting');
        $consumers = ConsumerRegistry::consumersFor('ticket.waiting');
        if (in_array(ListProjectorConsumer::class, $consumers, true)) {
            runListProjector($waiting);
        }
        if (in_array(CustomerSearchIndexer::class, $consumers, true)) {
            (new CustomerSearchIndexer($waiting))->handle(app(CustomerSearchDocuments::class));
        }

        expect(DB::table('ticket_list_items')->where('ticket_id', $ticket->identifier())->value('department_id'))->toBe($general)
            ->and(array_column(app(SearchProxy::class)->search('kudu-new-ticket', $staff)['tickets'], 'id'))->toBe([$ticket->identifier()])
            ->and(array_column(app(CustomerSearch::class)->search('Kudu', joinDepartment(customersScopedActor('Dept', 'Fixture Dept Finder'), $general))['hits'], 'id'))->toBe([$ticket->customer_id]);
    } finally {
        dropCustomersSearchIndex();
    }
});

it('FR-15: routing can now GIVE a new ticket to a department-scoped agent of that queue', function (): void {
    [, $general, $generalQueue] = departmentScene();
    $agent = departmentStaff('Dept', $general, $generalQueue);
    $admin = ticketActor(['org.queues.manage'], 'Fixture Queue Admin');
    app(QueueWriter::class)->addMember($generalQueue, $agent->identifier(), $admin->identifier());
    app(AgentStatus::class)->set($agent, 'online');

    expect(routedTicket()->assignee_id)->toBe($agent->identifier());
});
