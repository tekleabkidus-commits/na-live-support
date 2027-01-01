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
use App\Models\Role;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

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

/**
 * A held ticket that carries the department it came from (Payments), as tickets placed before a placement
 * took the department along do until `tickets:places-refresh` has run.
 */
function earlierHeldTicket(array $s): Ticket
{
    $ticket = heldTicket($s, 'flagged');
    DB::table('tickets')->where('id', $ticket->identifier())->update(['department_id' => $s['payments']]);

    return $ticket->refresh();
}

it('10(b): a ticket of the deleted department that lies in the RG queue of ANOTHER department keeps its queue and gets the new department — open, assigned or closed; the deletion ends', function () {
    $s = rgDoorScene();
    $operator = grantAllPermissions(ticketActor([]));
    $worker = guardActor(WIZARD_RG_STAFF, 'Wizard RG Worker');
    $waiting = earlierHeldTicket($s);   // department Payments, lies in the RG queue of the RG department
    $assigned = earlierHeldTicket($s);
    app(AssignTicket::class)->assign($assigned, $worker, $worker);
    $closed = earlierHeldTicket($s);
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
    expect(whereItSits($assigned)['assignee_id'])->toBe($worker->identifier());   // scope All: the holder stays
});

/** A Dept-scope RG worker: may see tickets of the departments the person belongs to, and no others. */
function wizardDeptWorker(array $s, string $departmentId): User
{
    $role = Role::query()->firstOrCreate(
        ['name' => 'Wizard Dept RG Worker'],
        ['color' => 'role-agent', 'permissions' => WIZARD_RG_STAFF, 'scopes' => ['tickets' => 'Dept', 'conversations' => 'All', 'customers' => 'All', 'reports' => 'All']],
    );
    $user = User::factory()->create();
    $user->forceFill(['role_id' => $role->getKey()])->save();
    DB::table('user_departments')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $s['tenant']->identifier(), 'user_id' => $user->identifier(), 'department_id' => $departmentId, 'kind' => 'direct']);
    app(App\Support\Rbac\CapabilityCacheInvalidator::class)->forgetUser($user);

    return $user;
}

it('10(b), the holder: one who may see every ticket (or the own ones) KEEPS it when the department is deleted', function (string $scope) {
    $s = rgDoorScene();
    $operator = grantAllPermissions(ticketActor([]));
    $holder = guardActor(WIZARD_RG_STAFF, 'Wizard Holder '.$scope);
    DB::table('roles')->where('id', $holder->role_id)->update(['scopes' => json_encode(['tickets' => $scope, 'conversations' => 'All', 'customers' => 'All', 'reports' => 'All'])]);
    app(App\Support\Rbac\CapabilityCacheInvalidator::class)->forgetUser($holder);
    $ticket = earlierHeldTicket($s);
    DB::table('tickets')->where('id', $ticket->identifier())->update(['assignee_id' => $holder->identifier(), 'status' => 'open']);
    app(WaitingSets::class)->remove($s['rg'], $ticket->identifier());
    $confirm = app(ReferenceInventory::class)->confirmationFor(app(ReferenceInventory::class)->ticketsOfDepartment($s['payments']));

    app(DeleteDepartmentWizard::class)->execute($s['payments'], ['target_queue_id' => $s['depositsQueue']], $confirm, $operator);

    expect(whereItSits($ticket))->toMatchArray(['queue_id' => $s['rg'], 'department_id' => $s['deposits'], 'assignee_id' => $holder->identifier()])
        ->and(app(WaitingSets::class)->position($s['rg'], $ticket->identifier()))->toBeNull('a ticket somebody holds is waiting');
})->with(['All', 'Own']);

it('10(b), the holder: one who may not see the new department loses it — the ticket waits again in ITS RG queue, at the place its waiting time gives it, and not in the target queue', function () {
    $s = rgDoorScene();
    $operator = grantAllPermissions(ticketActor([]));
    $holder = wizardDeptWorker($s, $s['payments']);
    $ticket = earlierHeldTicket($s);   // created first: it has waited longest
    $younger = heldTicket($s, 'flagged', departmentId: $s['rgDepartment']);
    DB::table('tickets')->where('id', $ticket->identifier())->update(['assignee_id' => $holder->identifier(), 'status' => 'open']);
    $waiting = app(WaitingSets::class);
    $waiting->remove($s['rg'], $ticket->identifier());
    $waiting->remove($s['rg'], $younger->identifier());
    $waiting->add($s['rg'], $younger->identifier(), WaitingSets::score(false, 0, time() + 60));
    $confirm = app(ReferenceInventory::class)->confirmationFor(app(ReferenceInventory::class)->ticketsOfDepartment($s['payments']));

    app(DeleteDepartmentWizard::class)->execute($s['payments'], ['target_queue_id' => $s['depositsQueue']], $confirm, $operator);

    expect(whereItSits($ticket))->toMatchArray(['queue_id' => $s['rg'], 'department_id' => $s['deposits'], 'assignee_id' => null])
        ->and($waiting->position($s['depositsQueue'], $ticket->identifier()))->toBeNull('the ticket waits in the target queue')
        ->and($waiting->position($s['rg'], $ticket->identifier()))->toBe(1, 'the ticket went behind one that has waited less')
        ->and($waiting->position($s['rg'], $younger->identifier()))->toBe(2);
});

it('10(b) at the guard: a restructure move that keeps the queue is permitted; one that names another queue for a ticket in the RG queue stays refused', function () {
    $s = rgDoorScene();
    $operator = grantAllPermissions(ticketActor([]));
    $ticket = earlierHeldTicket($s);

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
    $foreignWaiting = earlierHeldTicket($s);   // department Payments
    $foreignAssigned = earlierHeldTicket($s);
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

it('the wizard always ends for the person, whichever family the refusal belongs to: a door outside the operator\'s scope, a structure rule', function (string $case) {
    $s = rgDoorScene();
    $operator = guardActor(['org.departments.manage', 'org.queues.manage', 'tickets.view', 'tickets.department.change'], 'Wizard '.$case);
    $choices = ['target_queue_id' => $s['depositsQueue']];
    if ($case === 'out of scope') {
        // Like the default Manager: the tickets move to a department this person does not belong to.
        DB::table('roles')->where('id', $operator->role_id)->update(['scopes' => json_encode(['tickets' => 'Dept', 'conversations' => 'All', 'customers' => 'All', 'reports' => 'All'])]);
        app(App\Support\Rbac\CapabilityCacheInvalidator::class)->forgetUser($operator);
        ordinaryTicket($s);
    } else {
        // This department has no special queue, but the request names one: at most one per company (Doc 11 FR-03).
        $choices = ['replacement_rg_queue_id' => $s['depositsQueue']];
    }
    $confirm = app(ReferenceInventory::class)->confirmationFor(app(ReferenceInventory::class)->ticketsOfDepartment($s['payments']));

    (new RestructureJob($s['tenant']->identifier(), DeleteDepartmentWizard::WIZARD, $s['payments'], $choices, $confirm, $operator->identifier()))->handle();
    bindTenant($s['tenant']);

    expect(app(ChunkedMover::class)->readProgress(DeleteDepartmentWizard::WIZARD, $s['payments'])['state'] ?? null)->toBe('stopped_refused')
        ->and(DB::table('departments')->where('id', $s['payments'])->value('deleted_at'))->toBeNull();
})->with(['out of scope', 'structure rule']);

it('deleting an EMPTY department or queue ends with "done" too', function (string $kind) {
    $s = rgDoorScene();
    $operator = grantAllPermissions(ticketActor([]));
    $inventory = app(ReferenceInventory::class);
    if ($kind === 'department') {
        [$wizard, $id, $confirm] = [DeleteDepartmentWizard::WIZARD, $s['payments'], $inventory->confirmationFor($inventory->ticketsOfDepartment($s['payments']))];
    } else {
        $id = (string) app(App\Domain\Org\Structure\QueueWriter::class)->create($s['payments'], 'Empty fixture queue', $operator->identifier());
        [$wizard, $confirm] = [App\Domain\Org\Restructure\DeleteQueueWizard::WIZARD, $inventory->confirmationFor($inventory->ticketsOfQueue($id))];
    }

    (new RestructureJob($s['tenant']->identifier(), $wizard, $id, [], $confirm, $operator->identifier()))->handle();
    bindTenant($s['tenant']);

    expect(DB::table($kind === 'department' ? 'departments' : 'queues')->where('id', $id)->value('deleted_at'))->not->toBeNull()
        ->and(app(ChunkedMover::class)->readProgress($wizard, $id)['state'] ?? null)->toBe('done');
})->with(['department', 'queue']);

it('a queue with only CLOSED tickets: the preview says a target is needed, and the page asks for one by that same answer', function () {
    $s = rgDoorScene();
    $operator = grantAllPermissions(ticketActor([]));
    $closed = heldTicket($s, 'flagged', departmentId: $s['rgDepartment']);
    DB::table('tickets')->where('id', $closed->identifier())->update(['status' => 'closed']);

    $preview = app(DeleteDepartmentWizard::class)->preview($s['rgDepartment'], $operator);

    expect($preview['tickets']['open'])->toBe(0)
        ->and($preview['tickets']['total'])->toBe(1)
        ->and($preview['choices']['target_queue_id']['required'])->toBeTrue();
    $page = (string) file_get_contents(base_path('resources/js/Pages/Admin/Org/RestructureWizard.vue'));
    expect($page)->toContain('choices?.target_queue_id')->not->toMatch('/needsTarget = computed\(\(\) => \(inv\.value\?\.tickets\.open/');
});

it('the wizard page has ONE general sentence for a stop it does not know, in both languages', function () {
    foreach (['en', 'am'] as $locale) {
        expect(trans('org.wizard.stopped_other', [], $locale))->not->toBe('org.wizard.stopped_other')
            ->and(trans('org.wizard.chip_stopped', [], $locale))->not->toBe('org.wizard.chip_stopped');
    }
    $page = (string) file_get_contents(base_path('resources/js/Pages/Admin/Org/RestructureWizard.vue'));
    expect($page)->toContain("startsWith('stopped_')")->toContain('t.stopped_other')->toContain('t.chip_stopped');
});
