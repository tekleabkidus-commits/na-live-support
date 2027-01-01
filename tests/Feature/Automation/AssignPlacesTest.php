<?php

declare(strict_types=1);

use App\Domain\Inbox\Status\AgentStatus;
use App\Domain\Org\Seeding\OrganizationSeeder;
use App\Domain\Org\Structure\QueueWriter;
use App\Domain\Routing\Pipeline\RoutingPipeline;
use App\Domain\Routing\Strategies\AssignmentStrategy;
use App\Domain\Tickets\Creation\CreateTicket;
use App\Domain\Tickets\Creation\NewTicket;
use App\Domain\Tickets\Creation\TicketSource;
use App\Domain\Tickets\Transfer\TransferTicket;
use App\Jobs\Routing\TicketTransferredRouter;
use App\Models\Tenant;
use App\Models\Ticket;
use Illuminate\Support\Facades\DB;

/*
|--------------------------------------------------------------------------
| Doc 12 FR-03, Doc 11 FR-03/FR-08/FS-04 — a ticket is where the rule or the person put it
|--------------------------------------------------------------------------
|
| In every test the place is NOT the company's default department: with the default queue each of
| these would be right by accident.
*/

/** @return array{tenant: Tenant, ticket: Ticket, payments: string, queue: string, general: string} a new ticket that lies nowhere yet */
function assignPlaceScene(?string $into = null): array
{
    $tenant = createTenant();
    bindTenant($tenant);
    app(OrganizationSeeder::class)->seed();
    $payments = (string) DB::table('departments')->where('slug', 'payments')->value('id');
    $department = $into === null ? null : (string) DB::table('departments')->where('slug', $into)->value('id');
    [, $conversation] = conversationFixture();
    $ticket = app(CreateTicket::class)->create(new NewTicket($conversation, TicketSource::Agent, departmentId: $department));
    if ($department !== null) {
        app(RoutingPipeline::class)->route($ticket, 'created', ['explicit_department_id' => $department]);
    }

    return [
        'tenant' => $tenant, 'ticket' => $ticket->fresh(), 'payments' => $payments,
        'queue' => (string) DB::table('departments')->where('id', $payments)->value('default_queue_id'),
        'general' => (string) DB::table('departments')->where('slug', 'general')->value('id'),
    ];
}

/** @return array{0: string|null, 1: string|null} the slug of the ticket's department, and of its queue's */
function assignPlaceOf(Ticket $ticket): array
{
    $row = DB::table('tickets as t')->leftJoin('departments as d', 'd.id', '=', 't.department_id')->leftJoin('queues as q', 'q.id', '=', 't.queue_id')
        ->leftJoin('departments as o', 'o.id', '=', 'q.department_id')->where('t.id', $ticket->identifier())->first(['d.slug as mine', 'o.slug as of_queue']);

    return [$row->mine, $row->of_queue];
}

/** @param array<string, string> $assign */
function assignByRule(array $scene, array $assign): array
{
    $actions = [['type' => 'assign'] + $assign];

    return array_intersect_key(runChain(automationActionScene($scene['tenant'], $scene['ticket'], $actions), $actions)[0], ['outcome' => 1, 'reason' => 1]);
}

it('a rule puts a ticket into the queue it names, whatever department that queue is of', function (?string $liesIn): void {
    $scene = assignPlaceScene($liesIn);

    expect(assignByRule($scene, ['queue_id' => $scene['queue']]))->toEqual(['outcome' => 'ok'])
        ->and(assignPlaceOf($scene['ticket']))->toBe(['payments', 'payments']);

    // Who counts by department reads in the event which one it was before, and which one it is now.
    $said = json_decode((string) DB::table('outbox')->where('name', 'ticket.waiting')->orderByDesc('id')->value('payload'), true);
    expect([$said['old_department_id'], $said['new_department_id']])->toBe([$liesIn === null ? null : $scene['general'], $scene['payments']]);
})->with(['it lies nowhere yet' => null, 'it waits in General' => 'general']);

it('a rule that names only a person leaves the ticket where it waits; the log says that the person was not free', function (): void {
    $scene = assignPlaceScene('payments');
    $second = app(QueueWriter::class)->create($scene['payments'], 'Fixture second queue', grantAllPermissions(ticketActor([], 'Assign Place Boss'))->identifier());
    app(RoutingPipeline::class)->route($scene['ticket'], 'created', ['explicit_queue_id' => $second]);

    expect(assignByRule($scene, ['assignee_id' => ticketActor(['tickets.view'], 'Assign Place Away')->identifier()]))->toEqual(['outcome' => 'ok', 'reason' => 'person_not_available'])
        ->and(assignPlaceOf($scene['ticket']))->toBe(['payments', 'payments'])
        ->and(DB::table('tickets')->where('id', $scene['ticket']->identifier())->value('queue_id'))->toBe($second);
});

it('the person a rule names takes the ticket from the queue it waits in, and the log has nothing to add', function (): void {
    $scene = assignPlaceScene('payments');
    $boss = grantAllPermissions(ticketActor([], 'Assign Place Boss'));
    $agent = grantAllPermissions(ticketActor([], 'Assign Place Free'));
    app(QueueWriter::class)->addMember($scene['queue'], $agent->identifier(), $boss->identifier());
    app(AgentStatus::class)->set($agent, 'online');

    expect(assignByRule($scene, ['assignee_id' => $agent->identifier()]))->toEqual(['outcome' => 'ok'])
        ->and($scene['ticket']->fresh()->assignee_id)->toBe($agent->identifier());
});

it('a queue that is not used is not an "ok": one that was closed since leaves the ticket where it is; for the help queue the log names no reason', function (): void {
    $scene = assignPlaceScene('general');
    DB::table('queues')->where('id', $scene['queue'])->update(['is_active' => false]);
    expect(assignByRule($scene, ['queue_id' => $scene['queue']]))->toEqual(['outcome' => 'failed', 'reason' => 'queue_not_used'])
        ->and(assignPlaceOf($scene['ticket']))->toBe(['general', 'general']);

    DB::table('queues')->where('id', $scene['queue'])->update(['is_active' => true]);
    DB::table('customers')->where('id', $scene['ticket']->customer_id)->update(['rg_flag' => true]);
    expect(assignByRule($scene, ['queue_id' => $scene['queue']]))->toEqual(['outcome' => 'ok'])
        ->and(DB::table('queues')->where('id', $scene['ticket']->fresh()->getAttribute('queue_id'))->value('is_rg'))->toBeTrue();
});

it('FS-04: a short fault of the engine parks the ticket in the default queue and does not undo the transfer a person made', function (): void {
    $scene = assignPlaceScene('general');
    app(TransferTicket::class)->transfer($scene['ticket'], $scene['payments'], grantAllPermissions(ticketActor([], 'Assign Place Mover')));
    $transfer = relayOutboxRow('ticket.transferred');

    $working = app(AssignmentStrategy::class);
    app()->instance(AssignmentStrategy::class, new class implements AssignmentStrategy
    {
        public function name(): string
        {
            return 'broken';
        }

        public function order(string $queueId, array $routable, array $ticket): array
        {
            throw new LogicException('a short fault');
        }
    });
    app()->forgetInstance(RoutingPipeline::class);
    (new TicketTransferredRouter($transfer))->handle(app(RoutingPipeline::class));
    expect(DB::table('routing_decisions')->where('ticket_id', $scene['ticket']->identifier())->orderByDesc('id')->value('outcome'))->toBe('parked_error')
        ->and(assignPlaceOf($scene['ticket']))->toBe(['payments', 'general']);

    // The engine is well again: the next routing goes by the department that the ticket carries, as every router does.
    app()->instance(AssignmentStrategy::class, $working);
    app()->forgetInstance(RoutingPipeline::class);
    $fresh = $scene['ticket']->fresh();
    app(RoutingPipeline::class)->route($fresh, 'unassigned', ['explicit_department_id' => $fresh->department_id]);
    expect(assignPlaceOf($scene['ticket']))->toBe(['payments', 'payments']);
});
