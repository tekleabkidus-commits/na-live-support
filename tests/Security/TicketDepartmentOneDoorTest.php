<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Doc 11 A-49 (ruling 2026-12-29), Doc 08 BR-03 — who may write tickets.department_id
|--------------------------------------------------------------------------
| The department decides who SEES a ticket. Creation names it, a transfer changes it, placement
| fills an empty one (never for the gambling-help queue). A fifth writer would decide visibility
| without any of those rules. PlaceInQueueOneDoorTest's shape, with its positive control.
*/

const DEPARTMENT_ID_DOORS = [
    'app/Domain/Tickets/Creation/CreateTicket.php',
    'app/Domain/Tickets/Placement/DepartmentRepair.php',
    'app/Domain/Tickets/Placement/PlaceInQueue.php',
    'app/Domain/Tickets/Transfer/TransferTicket.php',
];

/** A variable handed to a write on tickets, that got the column in an array literal or as an added key. */
function preparesDepartmentId(string $code, string $ticket): bool
{
    preg_match_all('/'.$ticket.'[^;]*->(?:update|insert|create|fill|forceFill|upsert)\s*\(\s*\$(\w+)/s', $code, $writes);
    foreach (array_unique($writes[2]) as $name) {
        if (preg_match('/\$'.$name.'\s*=\s*\[[^;]*[\'"]department_id[\'"]\s*=>|\$'.$name.'\[[\'"]department_id[\'"]\]\s*=[^=>]/s', $code) === 1) {
            return true;
        }
    }

    return false;
}

function writesTicketDepartmentId(string $source): bool
{
    $code = '';
    foreach (token_get_all($source) as $token) {
        if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }
        $code .= is_array($token) ? $token[1] : $token;
    }

    // A write VERB on the tickets table (or its model, or a $ticket) whose own argument names the column,
    // an array prepared for one, an attribute set, or raw SQL.
    $ticket = '(Ticket::|table\([\'"]tickets[\'"]\)|\$ticket\b)';

    return preg_match('/'.$ticket.'[^;]*->(update|insert|create|fill|forceFill|upsert)\s*\([^;]*[\'"]department_id[\'"]\s*=>/s', $code) === 1
        || preg_match('/Ticket::(query\(\)->)?(create|insert)\s*\([^;]*[\'"]department_id[\'"]\s*=>/s', $code) === 1
        || preparesDepartmentId($code, $ticket)
        || preg_match('/\$ticket->setAttribute\(\s*[\'"]department_id[\'"]/', $code) === 1
        || preg_match('/\$ticket->department_id\s*=[^=>]/', $code) === 1
        || preg_match('/UPDATE\s+tickets\s[^;]*SET\s[^;]*department_id\s*=/is', $code) === 1;
}

/** @return list<string> */
function ticketDepartmentIdWriters(): array
{
    $writers = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('app'), FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if ($file->getExtension() === 'php' && writesTicketDepartmentId((string) file_get_contents($file->getPathname()))) {
            $writers[] = 'app'.substr($file->getPathname(), strlen(base_path('app')));
        }
    }
    sort($writers);

    return $writers;
}

it('can see a planted department writer — the positive control', function (string $planted): void {
    expect(writesTicketDepartmentId('<?php '.$planted))->toBeTrue();
})->with([
    'query builder' => ["DB::table('tickets')->where('id', \$id)->update(['department_id' => \$d]);"],
    'model query' => ['Ticket::query()->whereKey($id)->update(["department_id" => $d]);'],
    'one model' => ["\$ticket->forceFill(['department_id' => \$d])->save();"],
    'attribute' => ['$ticket->department_id = $d;'],
    'prepared array' => ["\$update = ['department_id' => \$d]; Ticket::query()->whereKey(\$id)->update(\$update);"],
    'array under another name' => ["\$values = ['department_id' => \$d]; Ticket::query()->whereKey(\$id)->update(\$values);"],
    'key added to an array' => ["\$update['department_id'] = \$d; Ticket::query()->whereKey(\$id)->update(\$update);"],
    'setAttribute' => ["\$ticket->setAttribute('department_id', \$d); \$ticket->save();"],
    'raw SQL' => ["DB::statement('UPDATE tickets SET department_id = ? WHERE id = ?', [\$d, \$id]);"],
]);

it('does not take a read, or another table, for a writer', function (string $harmless): void {
    expect(writesTicketDepartmentId('<?php '.$harmless))->toBeFalse();
})->with([
    'read' => ["\$rows = DB::table('tickets')->where('department_id', \$d)->get();"],
    'event payload' => ["\$t = Ticket::query()->find(\$id); \$events->publish('x', ['department_id' => \$t->department_id]);"],
    'another table' => ["\$t = Ticket::query()->find(\$id); DB::table('queues')->insert(['department_id' => \$d]);"],
]);

it('exactly four files under app/ write tickets.department_id: creation, transfer, placement and its one-time repair', function (): void {
    expect(ticketDepartmentIdWriters())->toBe(DEPARTMENT_ID_DOORS, 'who writes a department now: '.implode(', ', ticketDepartmentIdWriters()));
});
