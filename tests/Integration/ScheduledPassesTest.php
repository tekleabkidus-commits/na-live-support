<?php

declare(strict_types=1);

/*
| Doc 05 FR-22/FR-29, Doc 09 FR-17, Doc 03 FR-09: the scheduled passes that look for
| tenants with work, started the way the scheduler starts them — a NEW process with NO
| tenant bound. Every other test of these commands ran inside a connection that had
| already served a tenant, which hid that four of the five died on their first query
| ("unrecognized configuration parameter app.tenant_id") in every real installation.
*/

use Symfony\Component\Process\Process;

test('a scheduled pass works in a fresh process with no tenant bound', function (string $command): void {
    $database = config()->string('database.connections.pgsql.database');
    $process = new Process([PHP_BINARY, 'artisan', $command], base_path(), ['DB_DATABASE' => $database, 'APP_ENV' => 'testing']);
    $process->setTimeout(60)->run();

    expect($process->getExitCode())->toBe(0, $process->getOutput().$process->getErrorOutput());
})->with([
    'telegram:health-poll',
    'telegram:window-sweep',
    'rbac:expire-overrides',
    'ai:embed-ticket-summaries',
    'ai:supervisor-hourly',
]);
