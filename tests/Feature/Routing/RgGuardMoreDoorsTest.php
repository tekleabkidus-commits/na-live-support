<?php

declare(strict_types=1);

use App\Domain\Org\Restructure\ChunkedMover;
use App\Domain\Org\Restructure\DeleteDepartmentWizard;
use App\Domain\Org\Restructure\DeleteQueueWizard;
use App\Domain\Org\Restructure\ReferenceInventory;
use App\Domain\Org\Structure\QueueWriter;
use App\Domain\Routing\Pipeline\RoutingPipeline;
use App\Domain\Tickets\Guards\Move;
use App\Domain\Tickets\Guards\TicketNotActionable;
use App\Domain\Tickets\Placement\PlaceInQueue;
use Illuminate\Support\Facades\DB;

/*
|--------------------------------------------------------------------------
| The move guard at the remaining doors (CLAUDE.md N-11, Doc 11 BR-02 / FR-01 / FR-18, Doc 12 FR-03; ADR 0038)
|--------------------------------------------------------------------------
| Rule transfer (more shapes), rule assign with a directed agent, and the restructure wizards: a deletion ENDS,
| and no ticket is taken out of the special queue by it.
|
| Helpers (rgDoorScene, heldTicket, ordinaryTicket, guardActor, whereItSits) live in RgGuardDoorsTest.php.
*/

it('rule transfer: a held ticket that nobody holds is not moved either — with a department only, or a department and a queue', function (string $how, bool $withQueue) {
    $s = rgDoorScene();
    $ticket = heldTicket($s, $how);
    $before = whereItSits($ticket);
    expect($before['assignee_id'])->toBeNull();

    $action = ['type' => 'transfer_department', 'department_id' => $s['deposits']] + ($withQueue ? ['queue_id' => $s['depositsQueue']] : []);
    $outcomes = runChain(automationActionScene($s['tenant'], $ticket, [$action]), [$action]);

    expect($outcomes[0]['outcome'])->toBe('failed')->and($outcomes[0]['reason'])->toBe('transfer_refused');
    expect(json_encode($outcomes[0]))->not->toMatch('/\brg\b|responsible|gambl|gaming|flag/i');
    expect(whereItSits($ticket))->toBe($before);
})->with(['in the RG queue, customer flagged' => 'flagged', 'in the RG queue, put there by hand' => 'by_hand', 'customer flagged, ticket already outside the queue' => 'outside'])
    ->with(['department only' => false, 'department and queue' => true]);

it('rule assign: for a flagged customer the queue is forced, and a directed agent who does not work that queue is not tried', function () {
    $s = rgDoorScene();
    [, $conversation] = conversationFixture();
    $ticket = app(App\Domain\Tickets\Creation\CreateTicket::class)->create(new App\Domain\Tickets\Creation\NewTicket($conversation, App\Domain\Tickets\Creation\TicketSource::Agent, departmentId: $s['payments']));
    DB::table('customers')->where('id', $ticket->customer_id)->update(['rg_flag' => true]);
    $directed = guardActor(['tickets.view', 'tickets.status.change', 'tickets.assign_self'], 'Guard Directed');

    $action = ['type' => 'assign', 'queue_id' => $s['paymentsQueue'], 'assignee_id' => $directed->identifier()];
    $outcomes = runChain(automationActionScene($s['tenant'], $ticket, [$action]), [$action]);

    $after = whereItSits($ticket);
    expect($outcomes[0]['outcome'])->toBe('ok')
        ->and($after['queue_id'])->toBe($s['rg'])
        ->and($after['assignee_id'])->toBeNull();
    $record = (array) json_decode((string) DB::table('routing_decisions')->where('ticket_id', $ticket->identifier())->orderByDesc('id')->value('record'), true);
    $steps = array_column($record['steps'], 'step');
    expect($steps)->toContain('rg_override')->toContain('directed');
});

it('delete-queue wizard on an ORDINARY queue: it ends; a flagged customer\'s ticket in it moves with the rest, and the next routing run puts it into the RG queue', function () {
    $s = rgDoorScene();
    $operator = grantAllPermissions(ticketActor([]));
    $side = app(QueueWriter::class)->create($s['payments'], 'Guard side queue', $operator->identifier());
    $flagged = heldTicket($s, 'outside');
    $plain = ordinaryTicket($s);
    foreach ([$flagged, $plain] as $ticket) {
        app(PlaceInQueue::class)->place($ticket, $side, null, 'fixture', Move::RoutingRun);
    }
    $inRgQueue = heldTicket($s, 'flagged');   // lies in the RG queue: this deletion must not touch it
    $confirm = app(ReferenceInventory::class)->confirmationFor(app(ReferenceInventory::class)->ticketsOfQueue($side));

    app(DeleteQueueWizard::class)->execute($side, ['target_queue_id' => $s['paymentsQueue']], $confirm, $operator);

    expect(DB::table('queues')->where('id', $side)->value('deleted_at'))->not->toBeNull('the deletion did not end')
        ->and(whereItSits($flagged)['queue_id'])->toBe($s['paymentsQueue'])
        ->and(whereItSits($plain)['queue_id'])->toBe($s['paymentsQueue'])
        ->and(whereItSits($inRgQueue)['queue_id'])->toBe($s['rg']);

    app(RoutingPipeline::class)->route($flagged->fresh() ?? $flagged, 'orphan');
    expect(whereItSits($flagged)['queue_id'])->toBe($s['rg']);
});

it('delete-department wizard on an ORDINARY department: it ends; a flagged customer\'s ticket in it moves with the rest, and the next routing run puts it into the RG queue', function () {
    $s = rgDoorScene();
    $operator = grantAllPermissions(ticketActor([]));
    $flagged = heldTicket($s, 'outside');   // department Payments, its ordinary default queue
    $plain = ordinaryTicket($s);
    $confirm = app(ReferenceInventory::class)->confirmationFor(app(ReferenceInventory::class)->ticketsOfDepartment($s['payments']));

    app(DeleteDepartmentWizard::class)->execute($s['payments'], ['target_queue_id' => $s['depositsQueue']], $confirm, $operator);

    expect(DB::table('departments')->where('id', $s['payments'])->value('deleted_at'))->not->toBeNull('the deletion did not end')
        ->and(whereItSits($flagged)['queue_id'])->toBe($s['depositsQueue'])
        ->and(whereItSits($plain)['queue_id'])->toBe($s['depositsQueue'])
        ->and(DB::table('tickets')->whereIn('queue_id', DB::table('queues')->where('is_rg', true)->select('id'))->where('department_id', $s['payments'])->count())->toBe(0);

    app(RoutingPipeline::class)->route($flagged->fresh() ?? $flagged, 'orphan');
    expect(whereItSits($flagged)['queue_id'])->toBe($s['rg']);
});

it('the mover never loops: a ticket the guard refuses inside a chunk ends the move with a failure — that chunk moves nothing', function () {
    $s = rgDoorScene();
    $operator = grantAllPermissions(ticketActor([]));
    $plain = ordinaryTicket($s);
    $held = heldTicket($s, 'flagged');   // lies in the RG queue; this move names no replacement queue for it
    $before = [whereItSits($plain), whereItSits($held)];
    // As in the wizards, the query is "the tickets that still lie in the old place": a moved ticket leaves it.
    $stillThere = DB::table('tickets')->whereIn('queue_id', [$s['paymentsQueue'], $s['rg']]);
    $queries = 0;
    DB::listen(static function () use (&$queries): void {
        $queries++;
    });

    expect(fn () => app(ChunkedMover::class)->move('fixture', $s['paymentsQueue'], $stillThere, $s['depositsQueue'], $operator, 'org.queues.manage'))
        ->toThrow(TicketNotActionable::class);

    expect([whereItSits($plain), whereItSits($held)])->toBe($before, 'a refused chunk left a ticket moved')
        ->and($queries)->toBeLessThan(400, 'the move went round more than once');
});
