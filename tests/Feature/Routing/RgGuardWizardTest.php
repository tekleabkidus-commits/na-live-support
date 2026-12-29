<?php

declare(strict_types=1);

use App\Domain\Org\Restructure\ChunkedMover;
use App\Domain\Org\Restructure\DeleteDepartmentWizard;
use App\Domain\Org\Restructure\ReferenceInventory;
use App\Domain\Routing\Waiting\WaitingSets;
use App\Domain\Tickets\Assignment\AssignTicket;
use App\Domain\Tickets\Guards\Move;
use App\Domain\Tickets\Guards\TicketNotActionable;
use App\Domain\Tickets\Placement\PlaceInQueue;
use App\Domain\Tickets\Resolution\ResolveTicket;
use App\Domain\Tickets\Transitions\TicketStatus;
use App\Domain\Tickets\Transitions\TicketTransitionService;
use App\Domain\Tickets\Transitions\TransitionContext;
use App\Jobs\Org\RestructureJob;
use Illuminate\Support\Facades\DB;

/*
|--------------------------------------------------------------------------
| The delete-department wizard and the special queue (CLAUDE.md N-11, Doc 11 BR-02 / FR-01 / FR-18; ADR 0038)
|--------------------------------------------------------------------------
| Ruling 10(a): tickets lying in the deleted department's RG queue go to the replacement RG queue — whatever
| department they carry. Ruling 10(b): a ticket of the deleted department that lies in an RG queue which is NOT
| deleted keeps its queue and gets only the new department. The wizard always ends for the person.
|
| Helpers (rgDoorScene, heldTicket, ordinaryTicket, guardActor, whereItSits) live in RgGuardDoorsTest.php.
*/

const WIZARD_RG_STAFF = ['tickets.view', 'tickets.status.change', 'tickets.assign', 'tickets.assign_self', 'supervision.reassign', 'customers.rg_flag.view', 'tickets.close'];

it('10(b): a ticket of the deleted department that lies in the RG queue of ANOTHER department keeps its queue and gets the new department — open, assigned or closed; the deletion ends', function () {
    $s = rgDoorScene();
    $operator = grantAllPermissions(ticketActor([]));
    $worker = guardActor(WIZARD_RG_STAFF, 'Wizard RG Worker');
    $waiting = heldTicket($s, 'flagged');   // department Payments, lies in the RG queue of the RG department
    $assigned = heldTicket($s, 'flagged');
    app(AssignTicket::class)->assign($assigned, $worker, $worker);
    $closed = heldTicket($s, 'flagged');
    app(TicketTransitionService::class)->transition($closed, TicketStatus::Open, TransitionContext::staff($worker));
    app(ResolveTicket::class)->resolve($closed->fresh(), $worker, 'answered in the conversation');
    app(TicketTransitionService::class)->transition($closed->fresh(), TicketStatus::Closed, TransitionContext::staff($worker));
    $plain = ordinaryTicket($s);
    app(WaitingSets::class)->keepOrAddLast($s['rg'], $waiting->identifier());
    $confirm = app(ReferenceInventory::class)->confirmationFor(app(ReferenceInventory::class)->ticketsOfDepartment($s['payments']));

    app(DeleteDepartmentWizard::class)->execute($s['payments'], ['target_queue_id' => $s['depositsQueue']], $confirm, $operator);

    expect(DB::table('departments')->where('id', $s['payments'])->value('deleted_at'))->not->toBeNull('the deletion did not end');
    foreach ([$waiting, $assigned, $closed] as $ticket) {
        expect(whereItSits($ticket)['queue_id'])->toBe($s['rg'], 'a ticket was taken out of its RG queue (N-11)')
            ->and(whereItSits($ticket)['department_id'])->toBe($s['deposits']);
    }
    expect(whereItSits($closed)['status'])->toBe('closed')
        ->and(whereItSits($plain)['queue_id'])->toBe($s['depositsQueue'])
        ->and(app(WaitingSets::class)->position($s['rg'], $waiting->identifier()))->not->toBeNull('the waiting ticket left the waiting set of its RG queue')
        ->and(app(WaitingSets::class)->position($s['depositsQueue'], $waiting->identifier()))->toBeNull();
    // The holder: kept when the person may see the new department; else the ticket waits again in ITS queue.
    $after = whereItSits($assigned);
    expect($after['assignee_id'] === $worker->identifier() || app(WaitingSets::class)->position($s['rg'], $assigned->identifier()) !== null)->toBeTrue();
});

it('10(b) at the guard: a restructure move that keeps the queue is permitted; one that names another queue for a ticket in the RG queue stays refused', function () {
    $s = rgDoorScene();
    $operator = grantAllPermissions(ticketActor([]));
    $ticket = heldTicket($s, 'flagged');

    app(App\Domain\Tickets\Transfer\TransferTicket::class)->transfer($ticket, $s['deposits'], $operator, $s['rg'], Move::Restructure);
    expect(whereItSits($ticket))->toMatchArray(['queue_id' => $s['rg'], 'department_id' => $s['deposits']]);

    expect(fn () => app(PlaceInQueue::class)->place($ticket->fresh(), $s['depositsQueue'], $operator, 'restructure', Move::Restructure))->toThrow(TicketNotActionable::class);
    expect(fn () => app(App\Domain\Tickets\Transfer\TransferTicket::class)->transfer($ticket->fresh(), $s['payments'], $operator, null, Move::Restructure))->toThrow(TicketNotActionable::class);
    expect(whereItSits($ticket)['queue_id'])->toBe($s['rg']);
});

it('10(a): deleting the RG department moves EVERY ticket lying in its RG queue to the replacement RG queue — also tickets that carry another department, assigned or not; the count and the confirmation include them', function () {
    $s = rgDoorScene();
    $operator = grantAllPermissions(ticketActor([]));
    $worker = guardActor(WIZARD_RG_STAFF, 'Wizard RG Worker');
    $own = heldTicket($s, 'flagged', departmentId: $s['rgDepartment']);
    $foreignWaiting = heldTicket($s, 'flagged');   // department Payments — routing wrote only the queue
    $foreignAssigned = heldTicket($s, 'flagged');
    app(AssignTicket::class)->assign($foreignAssigned, $worker, $worker);
    expect(whereItSits($foreignWaiting)['department_id'])->toBe($s['payments'], 'precondition: the ticket carries ANOTHER department');

    $query = app(ReferenceInventory::class)->ticketsOfDepartment($s['rgDepartment']);
    expect((clone $query)->count())->toBe(3);
    $confirm = app(ReferenceInventory::class)->confirmationFor($query);
    $queries = 0;
    DB::listen(static function () use (&$queries): void {
        $queries++;
    });

    app(DeleteDepartmentWizard::class)->execute($s['rgDepartment'], ['target_queue_id' => $s['paymentsQueue'], 'replacement_rg_queue_id' => $s['depositsQueue']], $confirm, $operator);

    foreach ([$own, $foreignWaiting, $foreignAssigned] as $ticket) {
        expect(whereItSits($ticket)['queue_id'])->toBe($s['depositsQueue'], 'a ticket stayed behind in the deleted queue');
    }
    expect((bool) DB::table('queues')->where('id', $s['depositsQueue'])->value('is_rg'))->toBeTrue()
        ->and(DB::table('tickets')->where('queue_id', $s['rg'])->count())->toBe(0)
        ->and(whereItSits($foreignWaiting)['department_id'])->toBe($s['payments'], 'a ticket of another department lost its department')
        ->and(DB::table('departments')->where('id', $s['rgDepartment'])->value('deleted_at'))->not->toBeNull()
        ->and($queries)->toBeLessThan(1500, 'the move went round more than it should');
});

it('the wizard always ends for the person: any refusal inside the job writes a stopped state, and nothing is deleted', function () {
    $s = rgDoorScene();
    // May run the wizard, but may not transfer tickets: the move is refused inside the job.
    $operator = guardActor(['org.departments.manage', 'org.queues.manage', 'tickets.view'], 'Wizard Half Operator');
    ordinaryTicket($s);
    $confirm = app(ReferenceInventory::class)->confirmationFor(app(ReferenceInventory::class)->ticketsOfDepartment($s['payments']));

    (new RestructureJob($s['tenant']->identifier(), DeleteDepartmentWizard::WIZARD, $s['payments'], ['target_queue_id' => $s['depositsQueue']], $confirm, $operator->identifier()))->handle();
    bindTenant($s['tenant']);

    $state = app(ChunkedMover::class)->readProgress(DeleteDepartmentWizard::WIZARD, $s['payments'])['state'] ?? null;
    expect($state)->toBeString()->toStartWith('stopped_')
        ->and(DB::table('departments')->where('id', $s['payments'])->value('deleted_at'))->toBeNull();
});

it('the wizard page has ONE general sentence for a stop it does not know, in both languages', function () {
    foreach (['en', 'am'] as $locale) {
        expect(trans('org.wizard.stopped_other', [], $locale))->not->toBe('org.wizard.stopped_other')
            ->and(trans('org.wizard.chip_stopped', [], $locale))->not->toBe('org.wizard.chip_stopped');
    }
    $page = (string) file_get_contents(base_path('resources/js/Pages/Admin/Org/RestructureWizard.vue'));
    expect($page)->toContain("startsWith('stopped_')")->toContain('t.stopped_other')->toContain('t.chip_stopped');
});
