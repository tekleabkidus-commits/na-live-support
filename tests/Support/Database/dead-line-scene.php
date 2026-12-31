<?php

declare(strict_types=1);

/*
| One application process of its own; its database connection is the application's own one. The environment says
| which way it takes (the service dead-line, or straight) and which limits it has.
|
|   php tests/Support/Database/dead-line-scene.php <scene> [<tenant> or <sequence>]
|
| It prints one JSON line for each step: what came back, or the error, and the seconds it took.
*/

require __DIR__.'/../../bootstrap.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\Operations\SessionLock;
use App\Support\Tenancy\ResolutionSource;
use App\Support\Tenancy\RlsSession;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Network\DeadLine;

[$scene, $given] = [(string) $argv[1], (string) ($argv[2] ?? '')];
$db = DB::connection('pgsql');

$step = static function (string $name, Closure $do): void {
    $began = hrtime(true);
    try {
        $answer = ['answer' => $do()];
    } catch (Throwable $e) {
        for ($first = $e; $first->getPrevious() !== null; $first = $first->getPrevious());
        $answer = ['error' => $first->getMessage()];
    }
    echo json_encode(['step' => $name, 'seconds' => round((hrtime(true) - $began) / 1e9, 1)] + $answer, JSON_THROW_ON_ERROR)."\n";
};
$process = static fn (): int => (int) $db->scalar('SELECT pg_backend_pid()');
$rows = static fn (): array => $db->table('tenants')->orderBy('id')->pluck('id')->all();

match ($scene) {
    // One question that takes its time. The test ends the line meanwhile, or does not.
    'slow' => (static function () use ($step, $db, $given): void {
        $step('ready', static fn (): mixed => $db->scalar('SELECT 1'));
        $step('slow', static fn (): mixed => $db->scalar('SELECT 1 FROM pg_sleep(?)', [(int) $given]));
    })(),
    // The line is dead before the question goes out.
    'send' => (static function () use ($step, $db): void {
        $step('ready', static fn (): mixed => $db->scalar('SELECT 1'));
        $step('told', static fn (): string => (string) fgets(STDIN));
        $step('send', static fn (): mixed => $db->scalar('SELECT 1'));
    })(),
    'connect' => $step('connect', $process),
    // The line dies while nobody uses the connection.
    'quiet' => (static function () use ($step, $process): void {
        $step('ready', $process);
        DeadLine::say('die');
        sleep(5);
        $step('after', $process);
    })(),
    // A program that never asks a question outside a transaction.
    'transactions' => (static function () use ($step, $process, $db): void {
        foreach (['ready', 'dies', 'next', 'and next'] as $name) {
            $step($name, static fn (): int => $db->transaction(static function () use ($name, $process): int {
                $before = $process();
                if ($name === 'dies') {
                    DeadLine::say('die');
                }

                return min($before, $process());
            }));
        }
    })(),
    // The ROLLBACK is the first to meet the dead line; the work itself failed for another reason, or was given up.
    'rollback' => (static function () use ($step, $db, $rows, $given): void {
        app(TenantContext::class)->bind($given, ResolutionSource::Console);
        app(RlsSession::class)->set($given);
        $late = 0;
        $step('dies', static function () use ($db, &$late): void {
            $db->beginTransaction();
            $db->afterCommit(static function () use (&$late): void {
                $late++;
            });
            DeadLine::say('die');
            $db->rollBack();
        });
        $step('level', static fn (): int => $db->transactionLevel());
        $step('after', $rows);
        $step('in a transaction', static fn (): array => $db->transaction($rows));
        $step('late', static function () use (&$late): int {
            return $late;
        });
    })(),
    // Work inside a transaction fails and is caught there; the line died meanwhile, and the outer work goes on.
    'savepoint' => (static function () use ($step, $db, $given, $process): void {
        $step('ready', $process);
        $step('outer', static fn (): string => $db->transaction(static function () use ($db, $given, $process): string {
            try {
                $db->transaction(static function () use ($given, $process): never {
                    DeadLine::say('die');
                    if ($given === 'its own question meets it') {
                        $process();
                    }
                    throw new DomainException('fixture: the inner work fails');
                });
            } catch (Throwable) {
            }
            $process();

            return 'told as done';
        }));
        $step('level', static fn (): int => $db->transactionLevel());
        $step('after', $process);
    })(),
    // The server carries the question out, and nobody hears the answer.
    'counts' => (static function () use ($step, $db, $given, $process): void {
        $step('ready', $process);
        $step('counts', static fn (): mixed => $db->scalar('SELECT nextval(?::regclass) FROM (SELECT pg_sleep(2)) AS waited', [$given]));
        $step('after', $process);
    })(),
    // A session lock, and then nothing (0) or an answer that comes after so many seconds.
    'lock' => (static function () use ($step, $db, $given): void {
        $step('ready', static fn (): bool => (new SessionLock(0x6C696E65, 'fixture', shortKeepalives: true))->take());
        $given === '0' ? sleep(60) : $db->select('SELECT pg_sleep(?)', [(int) $given]);
        sleep(60);
    })(),
    // The company of the running work, before and after.
    'company' => (static function () use ($step, $db, $rows, $given): void {
        app(TenantContext::class)->bind($given, ResolutionSource::Console);
        app(RlsSession::class)->set($given);
        $step('ready', $rows);
        DeadLine::say('die');
        $step('dies', $rows);
        $step('after', $rows);
        $step('in a transaction', static fn (): array => $db->transaction($rows));
        app(TenantContext::class)->clear();
        app(RlsSession::class)->clear();
        $step('nobody bound', $rows);
    })(),
};
