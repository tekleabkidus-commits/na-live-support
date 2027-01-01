<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| CLAUDE.md N-11 / Doc 11 BR-02 — EVERY WRITER ASKS THE ONE GUARD (the static sweep)
|--------------------------------------------------------------------------
|
| The PlaceInQueueOneDoorTest pattern, widened. A ticket's queue, department and holder are
| each written by a pinned, short list of files under app/, and every one of those files that
| a person or a rule can reach asks the bound MoveGuard before it writes. A NEW file that writes
| one of the three columns turns this test red until somebody looks at it and either routes it
| through a guarded door or adds it here with the reason.
|
| Also pinned: the three SYSTEM moves (the cases the guard lets through without a person) are
| named by exactly one caller each. Positive controls prove the detectors see a planted writer.
|
| LIMIT: the detectors read text for the write forms used under app/ today. A write of one of
| these columns in another form is not recognised by this sweep.
*/

/**
 * Files the detector reports for tickets.assignee_id. The detector reads text, so the list holds
 * real writers AND files that only name the key next to a ticket write; each has its reason.
 */
const ASSIGNEE_WRITERS = [
    'app/Domain/Tickets/Assignment/AssignTicket.php',          // THE door: assign (guarded), claim, system assign, unassign
    'app/Domain/Tickets/Assignment/AssigneeDeactivated.php',   // sets the holder to NULL when a user is deactivated: the ticket returns to its own queue
    'app/Domain/Tickets/Merge/MergeTickets.php',               // names the key in the merge snapshot (the merge itself is guarded)
    'app/Domain/Tickets/Merge/UnmergeTicket.php',              // restores the holder the source had BEFORE the merge, or NULL: nothing new is chosen
    'app/Domain/Tickets/Reopen/ReopenTicket.php',              // sets the holder to NULL on reopen: the ticket returns to its own queue
    'app/Domain/Tickets/Transitions/TicketTransitionService.php', // names the key in an event payload; writes status only
    'app/Http/Controllers/Routing/SupervisorOpsController.php', // names the key in request validation; the write is Reassign -> AssignTicket
];

/** Files the detector reports for tickets.merged_into. */
const MERGE_WRITERS = [
    'app/Domain/Tickets/Merge/MergeTickets.php',    // THE merge door (guarded)
    'app/Domain/Tickets/Merge/UnmergeTicket.php',   // clears merged_into: the source comes BACK to where it was
];

/** Files the detector reports for tickets.department_id. */
const DEPARTMENT_WRITERS = [
    'app/Domain/Sla/Instances/InstanceArmer.php',                   // names the key in a comparison map; writes SLA rows only
    'app/Domain/Tickets/Creation/CreateTicket.php',                 // the INSERT of a new ticket: nothing is moved; routing places it afterwards
    'app/Domain/Tickets/Placement/PlaceInQueue.php',                // the department comes with the queue, behind the same guard
    'app/Domain/Tickets/Transfer/TransferTicket.php',               // THE department mover (guarded)
    'app/Http/Controllers/Inbox/TicketOperationsController.php',    // names the key in validation and the response; the write is TransferTicket
    'app/Http/Controllers/Workflow/WorkflowScreensController.php',  // names the key in a screen payload; no ticket write
];

/** PHP source with comments and docblocks removed. */
function sweepCode(string $source): string
{
    $code = '';
    foreach (token_get_all($source) as $token) {
        if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }
        $code .= is_array($token) ? $token[1] : $token;
    }

    return $code;
}

/** Does this source WRITE the named column onto the tickets table (an update or an insert that names it)? */
function writesTicketColumn(string $source, string $column): bool
{
    $code = sweepCode($source);
    $ticketWrite = preg_match('/(Ticket::query\(\)|Ticket::where|Ticket::create|table\([\'"]tickets[\'"]\))/i', $code) === 1
        && preg_match('/->(update|insert|create|forceFill|fill)\(/', $code) === 1;
    $names = preg_match('/[\'"]'.$column.'[\'"]\s*=>/', $code) === 1
        || preg_match('/->'.$column.'\s*=[^=>]/', $code) === 1
        || preg_match('/SET\s+'.$column.'\s*=/i', $code) === 1;

    return $ticketWrite && $names;
}

/** @return array<string, string> path => source, every PHP file under app/ */
function appSources(): array
{
    $out = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('app'), FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        if ($file->getExtension() === 'php') {
            $out['app'.substr($file->getPathname(), strlen(base_path('app')))] = (string) file_get_contents($file->getPathname());
        }
    }
    ksort($out);

    return $out;
}

/** @return list<string> */
function ticketColumnWriters(string $column): array
{
    return array_keys(array_filter(appSources(), static fn (string $source): bool => writesTicketColumn($source, $column)));
}

function asksTheGuard(string $path): bool
{
    return preg_match('/\$this->guard->permit\(/', sweepCode((string) file_get_contents(base_path($path)))) === 1;
}

/** @return list<string> files under app/ that name the given Move case */
function namesMove(string $case): array
{
    return array_keys(array_filter(appSources(), static fn (string $source): bool => str_contains(sweepCode($source), 'Move::'.$case)));
}

it('can see a planted writer — the positive controls', function () {
    expect(writesTicketColumn("<?php Ticket::query()->whereKey(\$id)->update(['department_id' => \$d]);", 'department_id'))->toBeTrue()
        ->and(writesTicketColumn("<?php DB::table('tickets')->where('id', \$id)->update(['assignee_id' => \$u]);", 'assignee_id'))->toBeTrue()
        ->and(writesTicketColumn("<?php DB::table('tickets')->where('id', \$id)->update(['queue_id' => \$q]);", 'queue_id'))->toBeTrue()
        ->and(writesTicketColumn("<?php \$rows = DB::table('tickets')->where('department_id', \$d)->get();", 'department_id'))->toBeFalse('a READ was flagged')
        ->and(writesTicketColumn("<?php /* ['assignee_id' => 1] */ \$t = Ticket::query()->find(\$id);", 'assignee_id'))->toBeFalse('a comment was flagged');
});

it('queue_id: one writer, and it asks the guard', function () {
    expect(ticketColumnWriters('queue_id'))->toBe(['app/Domain/Tickets/Placement/PlaceInQueue.php']);
    expect(asksTheGuard('app/Domain/Tickets/Placement/PlaceInQueue.php'))->toBeTrue();
});

it('department_id: the writers are pinned, and the one a person or a rule can reach asks the guard', function () {
    expect(ticketColumnWriters('department_id'))->toBe(DEPARTMENT_WRITERS, 'a new writer of tickets.department_id exists — route it through TransferTicket or add it here with the reason');
    expect(asksTheGuard('app/Domain/Tickets/Transfer/TransferTicket.php'))->toBeTrue();
});

it('assignee_id: the writers are pinned, and the door that gives a ticket to ANOTHER person asks the guard', function () {
    $writers = ticketColumnWriters('assignee_id');
    expect($writers)->toContain('app/Domain/Tickets/Assignment/AssignTicket.php');
    expect(asksTheGuard('app/Domain/Tickets/Assignment/AssignTicket.php'))->toBeTrue();
    expect($writers)->toBe(ASSIGNEE_WRITERS, 'a new writer of tickets.assignee_id exists — route it through AssignTicket or add it here with the reason');
});

it('merge: the one merge door asks the guard', function () {
    $doors = array_keys(array_filter(appSources(), static fn (string $source): bool => preg_match('/[\'"]merged_into[\'"]\s*=>/', sweepCode($source)) === 1
        && preg_match('/->(update|insert)\(/', sweepCode($source)) === 1 && preg_match('/Ticket::|table\([\'"]tickets[\'"]\)/', sweepCode($source)) === 1));
    expect($doors)->toContain('app/Domain/Tickets/Merge/MergeTickets.php');
    expect(asksTheGuard('app/Domain/Tickets/Merge/MergeTickets.php'))->toBeTrue();
    expect($doors)->toBe(MERGE_WRITERS, 'a new writer of tickets.merged_into exists — route it through MergeTickets or add it here with the reason');
});

it('the three SYSTEM moves have exactly one caller each (plus the guard that decides them)', function () {
    $guard = 'app/Domain/Routing/Rg/RgGuard.php';
    expect(namesMove('RoutingRun'))->toBe(['app/Domain/Routing/Pipeline/RoutingPipeline.php', $guard])
        ->and(namesMove('EngineErrorPark'))->toBe(['app/Domain/Routing/Pipeline/RoutingPipeline.php', $guard])
        ->and(namesMove('QueueReplacement'))->toBe(['app/Domain/Org/Restructure/ChunkedMover.php', $guard]);
});
