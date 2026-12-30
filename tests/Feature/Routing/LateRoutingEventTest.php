<?php

declare(strict_types=1);

use App\Domain\Org\Seeding\OrganizationSeeder;
use App\Domain\Org\Structure\QueueWriter;
use App\Domain\Routing\Pipeline\RoutingPipeline;
use App\Domain\Tickets\Creation\CreateTicket;
use App\Domain\Tickets\Creation\NewTicket;
use App\Domain\Tickets\Creation\TicketSource;
use App\Domain\Tickets\Guards\Move;
use App\Domain\Tickets\Placement\PlaceInQueue;
use App\Domain\Tickets\Transfer\TransferTicket;
use App\Jobs\Routing\TicketTransferredRouter;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/*
|--------------------------------------------------------------------------
| Doc 11 FR-07/FR-16/EC-08/BR-02, C-09 — routing events that are carried out late
|--------------------------------------------------------------------------
|
| The first try fails, something newer happens and is carried out, the second try runs.
| What the rows say NOW decides, not what the old event says.
*/

/** @return array{tenantId: string, admin: User, ticket: Ticket, payments: string, general: string} a new ticket without a department */
function lateRoutingScene(): array
{
    $tenantId = createTenant()->identifier();
    app(OrganizationSeeder::class)->seed();
    $admin = ticketActor(['org.queues.manage', 'tickets.department.change', 'tickets.view', 'tickets.assign', 'tickets.status.change', 'tickets.reopen'], 'Fixture Late Admin');
    [, $conversation] = conversationFixture();

    return [
        'tenantId' => $tenantId, 'admin' => $admin,
        'ticket' => app(CreateTicket::class)->create(new NewTicket($conversation, TicketSource::Agent)),
        'payments' => (string) DB::table('departments')->where('slug', 'payments')->value('id'),
        'general' => (string) DB::table('departments')->where('slug', 'general')->value('id'),
    ];
}

function lateTransfer(array $scene, string $departmentId): TicketTransferredRouter
{
    app(TransferTicket::class)->transfer(Ticket::query()->findOrFail($scene['ticket']->identifier()), $departmentId, $scene['admin']);

    return new TicketTransferredRouter(relayOutboxRow('ticket.transferred'));
}

function lateQueueOf(array $scene): ?string
{
    return DB::table('tickets')->where('id', $scene['ticket']->identifier())->value('queue_id');
}

function lateDefaultQueue(string $departmentId): string
{
    return (string) DB::table('departments')->where('id', $departmentId)->value('default_queue_id');
}

it('a transfer carried out after a newer transfer moves nothing: the ticket stays in the newer department\'s queue', function (): void {
    $scene = lateRoutingScene();
    $old = lateTransfer($scene, $scene['payments']);
    firstTryFails($old);
    secondTryRuns(lateTransfer($scene, $scene['general']));
    expect(lateQueueOf($scene))->toBe(lateDefaultQueue($scene['general']));

    Log::spy();
    secondTryRuns($old);
    expect(lateQueueOf($scene))->toBe(lateDefaultQueue($scene['general']), 'the ticket of one department waits in the queue of another')
        ->and(DB::table('routing_decisions')->where('ticket_id', $scene['ticket']->identifier())->count())->toBe(1);
    Log::shouldHaveReceived('info')->once()->withArgs(fn (string $line, array $context = []): bool => $line === 'outbox.event_overtaken'
        && $context === ['event_id' => $old->eventId, 'event' => 'ticket.transferred', 'consumer' => 'TicketTransferredRouter', 'ticket_id' => $scene['ticket']->identifier()]);
});

it('a late transfer that is still the newest one is carried out', function (): void {
    $scene = lateRoutingScene();
    $transfer = lateTransfer($scene, $scene['payments']);
    firstTryFails($transfer);
    secondTryRuns($transfer);

    expect(lateQueueOf($scene))->toBe(lateDefaultQueue($scene['payments']));

    secondTryRuns(lateTransfer($scene, $scene['general']));   // and the next one, from queue to queue
    expect(lateQueueOf($scene))->toBe(lateDefaultQueue($scene['general']));
});

it('N-11: a gambling-help ticket stays in its queue, whatever old transfer is carried out', function (): void {
    $scene = lateRoutingScene();
    $old = lateTransfer($scene, $scene['payments']);
    firstTryFails($old);
    $newer = lateTransfer($scene, $scene['general']);
    DB::table('customers')->where('id', $scene['ticket']->customer_id)->update(['rg_flag' => true]);
    secondTryRuns($newer);
    $queue = lateQueueOf($scene);
    expect(DB::table('queues')->where('id', $queue)->value('is_rg'))->toBeTrue('fixture failed: the ticket is not in the help queue');

    secondTryRuns($old);
    expect(lateQueueOf($scene))->toBe($queue);
});

/** The gambling-help queue and its department. @return array{queue: string, department: string} */
function lateHelpQueue(): array
{
    $row = DB::table('queues')->where('is_rg', true)->whereNull('deleted_at')->first(['id', 'department_id']);

    return ['queue' => (string) $row->id, 'department' => (string) $row->department_id];
}

it('N-11: a person moves the ticket to the gambling-help team; the older transfer, carried out later, does not take it out again', function (): void {
    $scene = lateRoutingScene();
    $help = lateHelpQueue();
    $old = lateTransfer($scene, $scene['payments']);
    firstTryFails($old);
    secondTryRuns(lateTransfer($scene, $help['department']));   // no mark on the customer: only this move says it
    expect(lateQueueOf($scene))->toBe($help['queue'], 'fixture failed: the ticket is not in the help queue');

    secondTryRuns($old);
    expect(lateQueueOf($scene))->toBe($help['queue'], 'the gambling-help ticket left its queue');
});

it('N-11: no transfer event takes a ticket out of the gambling-help queue, also when the department is still the one it names', function (string $how): void {
    $scene = lateRoutingScene();
    $help = lateHelpQueue();
    $transfer = lateTransfer($scene, $scene['payments']);
    firstTryFails($transfer);
    if ($how === 'the mark was set, then cleared') {
        DB::table('customers')->where('id', $scene['ticket']->customer_id)->update(['rg_flag' => true]);
        app(RoutingPipeline::class)->route($scene['ticket']->fresh(), 'created', ['explicit_department_id' => $scene['payments']]);
        DB::table('customers')->where('id', $scene['ticket']->customer_id)->update(['rg_flag' => false]);
    } elseif ($how === 'its own department has another default queue') {
        DB::table('departments')->where('id', $help['department'])->update(['default_queue_id' => app(QueueWriter::class)->create($help['department'], 'Fixture second', $scene['admin']->identifier())]);
        app(TransferTicket::class)->transfer($scene['ticket']->fresh(), $help['department'], $scene['admin'], $help['queue']);
        $transfer = new TicketTransferredRouter(relayOutboxRow('ticket.transferred'));
    } else {
        // Doc 11 FR-18: a restructure gives the ticket a new department and leaves it in its queue.
        app(PlaceInQueue::class)->place($scene['ticket']->fresh(), $help['queue'], null, 'fixture', Move::RoutingRun);
        app(TransferTicket::class)->transfer($scene['ticket']->fresh(), $scene['general'], $scene['admin'], $help['queue'], Move::Restructure);
        $transfer = new TicketTransferredRouter(relayOutboxRow('ticket.transferred'));
    }
    expect(lateQueueOf($scene))->toBe($help['queue'], 'fixture failed: the ticket is not in the help queue');

    secondTryRuns($transfer);
    expect(lateQueueOf($scene))->toBe($help['queue'], 'the gambling-help ticket left its queue');
})->with(['the mark was set, then cleared', 'a restructure kept it there', 'its own department has another default queue']);

it('a transfer that names a queue leaves the ticket in it, also when the department has another default queue', function (): void {
    $scene = lateRoutingScene();
    $chosen = app(QueueWriter::class)->create($scene['payments'], 'Fixture chosen', $scene['admin']->identifier());
    app(TransferTicket::class)->transfer($scene['ticket']->fresh(), $scene['payments'], $scene['admin'], $chosen);
    secondTryRuns(new TicketTransferredRouter(relayOutboxRow('ticket.transferred')));

    expect(lateQueueOf($scene))->toBe($chosen);
});

it('a transfer whose department id was written in capital letters is carried out', function (): void {
    $scene = lateRoutingScene();
    secondTryRuns(lateTransfer($scene, strtoupper($scene['payments'])));

    expect(lateQueueOf($scene))->toBe(lateDefaultQueue($scene['payments']));
});

it('two transfer events of one ticket are carried out one after the other, never at the same moment', function (): void {
    $scene = lateRoutingScene();
    $transfer = lateTransfer($scene, $scene['payments']);
    $free = [];
    DB::connection()->beforeExecuting(function (string $sql) use (&$free, $scene): void {
        if (str_contains($sql, 'routing_decisions')) {
            $free[] = (bool) DB::connection('pgsql_migrator')->selectOne('SELECT pg_try_advisory_lock(?, hashtext(?)) AS free', [TicketTransferredRouter::ONE_AT_A_TIME, $scene['ticket']->identifier()])->free;
        }
    });
    secondTryRuns($transfer);

    expect($free)->not->toBe([])->and($free)->not->toContain(true)
        ->and((bool) DB::connection('pgsql_migrator')->selectOne('SELECT pg_try_advisory_lock(?, hashtext(?)) AS free', [TicketTransferredRouter::ONE_AT_A_TIME, $scene['ticket']->identifier()])->free)->toBeTrue('the lock is not given back');
    DB::connection('pgsql_migrator')->select('SELECT pg_advisory_unlock_all()');
});
