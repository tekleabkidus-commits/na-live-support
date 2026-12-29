<?php

declare(strict_types=1);

use App\Domain\Customers\Merge\CustomerMerge;
use App\Domain\Customers\Merge\MergeNotDone;
use App\Events\Conversations\RealtimePush;
use App\Models\User;
use App\Support\Events\OutboxRelay;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\Process;
use Symfony\Component\Uid\UuidV7;

/*
|--------------------------------------------------------------------------
| Doc 08 FS-02 / NFR-02 / T-03 (ADR 0044) — a merge is one database transaction
|--------------------------------------------------------------------------
|
| Everybody else sees the pair as it was, or merged; nothing between. The fixtures are committed, so that
| other connections and other processes see them, and removed at the end.
*/

/** @return object{tenant: string, a: string, b: string, actor: string, chat: string, ticket: string, processes: list<Process>} b is merged into a */
function oneMergeScene(): object
{
    legacyIdentityShapeEnforce();
    $tenantId = createTenant()->identifier();
    [$a, $b] = [enforcedCustomer($tenantId, '2026-05-01 10:00:00+00'), enforcedCustomer($tenantId, '2026-06-01 10:00:00+00')];
    $actor = User::factory()->create()->identifier();
    $chat = anchoredConversation($tenantId, $b, 'user-b');
    $ticket = rollupTicket($tenantId, $chat, $b, 'closed');
    DB::table('customer_identities')->insert([
        'id' => (string) new UuidV7, 'tenant_id' => $tenantId, 'customer_id' => $b, 'channel' => 'telegram', 'external_user_id' => 'user-b',
        'type' => 'telegram', 'value' => 'user-b', 'source' => 'channel_auto', 'metadata' => '{"display":"Fixture"}', 'created_at' => now(), 'updated_at' => now(),
    ]);
    commitFixtures();
    config(['database.connections.pgsql_second' => config('database.connections.pgsql')]);

    return (object) ['tenant' => $tenantId, 'a' => $a, 'b' => $b, 'actor' => $actor, 'chat' => $chat, 'ticket' => $ticket, 'processes' => []];
}

function oneMerge(object $s, ?callable $onChunk = null): string
{
    return app(CustomerMerge::class)->execute($s->a, $s->b, [], 'fixture: same player', $s->actor, $onChunk);
}

/** What a person with another connection sees. */
function seenFromOutside(object $s): array
{
    $look = DB::connection('pgsql_platform');

    return [
        'profiles' => $look->table('customers')->where('tenant_id', $s->tenant)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(),
        'chats' => $look->table('conversations')->where('tenant_id', $s->tenant)->orderBy('id')->pluck('customer_id', 'id')->all(),
        'tickets' => $look->table('tickets')->where('tenant_id', $s->tenant)->orderBy('id')->pluck('customer_id', 'id')->all(),
        'identities' => $look->table('customer_identities')->where('tenant_id', $s->tenant)->orderBy('id')->pluck('customer_id', 'id')->all(),
        'snapshots' => $look->table('customer_merge_snapshots')->where('tenant_id', $s->tenant)->count(),
        'events' => $look->table('outbox')->where('tenant_id', $s->tenant)->where('name', 'like', 'customer.%')->count(),
        'audit' => $look->table('audit_log')->where('tenant_id', $s->tenant)->where('action_key', 'like', 'customer.%')->count(),
    ];
}

/** @param array<string, string> $arguments */
function inAnotherProcess(object $s, string $act, array $arguments): Process
{
    $process = new Process([PHP_BINARY, 'tests/Support/act-on-a-customer.php', $act, $s->tenant, json_encode($arguments, JSON_THROW_ON_ERROR)], base_path(), timeout: 60);
    $process->start();
    $s->processes[] = $process;

    return $process;
}

/** The other processes first: one that still stands in its transaction would hold the rows. */
function endScene(object $s): void
{
    foreach ($s->processes ?? [] as $process) {
        $process->stop(0);
    }
    cleanupTenants([$s->tenant]);
}

/** @return array{id?: string, chat?: string, error?: string} */
function itsAnswer(Process $process): array
{
    $process->wait();
    $lines = explode("\n", trim($process->getOutput()));

    return (array) json_decode((string) end($lines), true) + ($process->isSuccessful() ? [] : ['error' => $process->getErrorOutput()]);
}

/** Until another session waits for a lock (true), or two seconds have passed (false). */
function somebodyWaits(): bool
{
    for ($i = 0; $i < 150; $i++) {
        if ((bool) DB::connection('pgsql_platform')->scalar('SELECT EXISTS (SELECT 1 FROM pg_locks WHERE NOT granted)')) {
            return true;
        }
        usleep(10_000);
    }

    return false;
}

/** Until every saved event of the company is relayed; the relay of a running stack may do a part of it. */
function relayAll(string $tenantId): void
{
    for ($i = 0; $i < 100; $i++) {
        asPlatformWorker(static fn (): int => app(OutboxRelay::class)->relayBatch(1000));
        if (DB::connection('pgsql_platform')->table('outbox')->where('tenant_id', $tenantId)->whereNull('relayed_at')->doesntExist()) {
            return;
        }
        usleep(20_000);
    }
    throw new RuntimeException('the relay left events behind');
}

afterEach(function (): void {
    DB::purge('pgsql_second');
});

it('between two steps everybody else still sees the pair as it was, and nothing is pushed; at the end they see it merged', function (): void {
    $s = oneMergeScene();
    try {
        // The real connection's rule about commits, with jobs that run here and now, so that they can be counted.
        config(['queue.connections.own' => ['driver' => 'sync', 'after_commit' => config('queue.connections.redis.after_commit')],
            'queue.default' => 'own', 'broadcasting.default' => 'null']);
        $jobs = 0;
        Queue::before(function (JobProcessing $event) use (&$jobs): void {
            $jobs += $event->job->resolveName() === RealtimePush::class ? 1 : 0;
        });
        $pushed = function () use (&$jobs): int {
            return $jobs;
        };
        $before = seenFromOutside($s);
        $steps = [];

        oneMerge($s, function (string $chunk) use ($s, $before, $pushed, &$steps): void {
            $steps[] = $chunk;
            expect(seenFromOutside($s))->toBe($before)->and($pushed())->toBe(0);
        });

        $after = seenFromOutside($s);
        expect($steps)->toBe(['conversations', 'tickets', 'notes_files', 'customer_identities'])
            ->and($pushed())->toBe(4)
            ->and(array_values(array_unique([...$after['chats'], ...$after['tickets'], ...$after['identities']])))->toBe([$s->a])
            ->and($after['snapshots'])->toBe(1);
    } finally {
        endScene($s);
    }
});

it('a process that is killed in the middle leaves both profiles as they were, and the merge can be done afterwards', function (string $chunk): void {
    $s = oneMergeScene();
    try {
        $before = seenFromOutside($s);
        $merge = inAnotherProcess($s, 'merge', ['survivor' => $s->a, 'merged' => $s->b, 'actor' => $s->actor, 'stand_at' => $chunk]);
        $merge->waitUntil(fn (string $type, string $output): bool => str_contains($output, 'standing'));
        $merge->signal(9);
        try {
            $merge->wait();
        } catch (Symfony\Component\Process\Exception\ProcessSignaledException) {
        }

        expect(seenFromOutside($s))->toBe($before);

        $done = null;
        for ($i = 0; $i < 100 && $done === null; $i++) { // the database notices the dead process by itself
            try {
                $done = oneMerge($s);
            } catch (App\Domain\Customers\Merge\MergeRunning) {
                usleep(50_000);
            }
        }
        expect($done)->toBeString()->and(seenFromOutside($s)['snapshots'])->toBe(1);
    } finally {
        endScene($s);
    }
})->with(['conversations', 'tickets', 'customer_identities']);

it('when the answer to the COMMIT is lost, the merge that was saved is reported as done', function (): void {
    $s = oneMergeScene();
    try {
        $lost = false;
        Event::listen(TransactionCommitting::class, function (TransactionCommitting $event) use (&$lost): void {
            if (! $lost && $event->connection->getName() === 'pgsql') {
                $lost = true;
                $pdo = DB::connection()->getPdo();
                $session = $pdo->query('SELECT pg_backend_pid()')->fetchColumn();
                $pdo->commit(); // saved
                DB::connection('pgsql_second')->select('SELECT pg_terminate_backend(?, 5000)', [$session]); // and nobody tells us
            }
        });

        $snapshot = oneMerge($s);

        $seen = seenFromOutside($s);
        expect($lost)->toBeTrue()
            ->and(DB::connection('pgsql_platform')->table('customer_merge_snapshots')->where('tenant_id', $s->tenant)->pluck('id')->all())->toBe([$snapshot])
            ->and(array_values(array_unique($seen['chats'])))->toBe([$s->a]);
    } finally {
        endScene($s);
    }
});

it('when the connection ends just before the COMMIT, nothing is saved and it says so', function (): void {
    $s = oneMergeScene();
    try {
        $before = seenFromOutside($s);
        $lost = false;
        Event::listen(TransactionCommitting::class, function (TransactionCommitting $event) use (&$lost): void {
            if (! $lost && $event->connection->getName() === 'pgsql') {
                $lost = true;
                $session = DB::connection()->getPdo()->query('SELECT pg_backend_pid()')->fetchColumn();
                DB::connection('pgsql_second')->select('SELECT pg_terminate_backend(?, 5000)', [$session]);
            }
        });

        expect(fn () => oneMerge($s))->toThrow(MergeNotDone::class);
        expect($lost)->toBeTrue()->and(seenFromOutside($s))->toBe($before);
    } finally {
        endScene($s);
    }
});

it('a merge that is saved stays a success when only the counters cannot be computed right after it', function (): void {
    $s = oneMergeScene();
    try {
        DB::connection()->beforeExecuting(function (string $sql): void {
            if (str_contains($sql, 'SET tickets_count')) {
                throw new RuntimeException('fixture: no counters now');
            }
        });
        expect(oneMerge($s))->toBeString()->and(seenFromOutside($s)['snapshots'])->toBe(1);
    } finally {
        endScene($s);
    }
});

/** @return array<string, string> the limits of this session */
function sessionLimits(): array
{
    return (array) DB::selectOne("SELECT current_setting('lock_timeout') AS lock_timeout, current_setting('statement_timeout') AS statement_timeout, current_setting('transaction_timeout') AS transaction_timeout");
}

it('the merge has time limits of its own, and the connection has its former ones afterwards', function (string $end): void {
    $s = oneMergeScene();
    try {
        $before = sessionLimits();
        $during = null;
        $run = function () use ($s, $end, &$during): void {
            oneMerge($s, function (string $chunk) use ($end, &$during): void {
                $during ??= sessionLimits();
                if ($end === 'fails' && $chunk === 'tickets') {
                    throw new RuntimeException('chaos');
                }
            });
        };
        $end === 'fails' ? expect($run)->toThrow(RuntimeException::class, 'chaos') : $run();

        expect($during)->toBe(['lock_timeout' => '2s', 'statement_timeout' => '5s', 'transaction_timeout' => '5s'])
            ->and(sessionLimits())->toBe($before);
    } finally {
        endScene($s);
    }
})->with(['ends well', 'fails']);

it('a merge that takes too long is ended by the database as a whole, and the same process works on for the right company', function (): void {
    $s = oneMergeScene();
    $other = createTenant()->identifier();
    $foreign = enforcedCustomer($other, '2026-05-01 10:00:00+00');
    commitFixtures();
    bindTenant($s->tenant);
    try {
        $before = seenFromOutside($s);

        expect(fn () => oneMerge($s, fn (string $chunk) => $chunk === 'tickets' ? usleep(5_300_000) : null))->toThrow(MergeNotDone::class);

        expect(seenFromOutside($s))->toBe($before)
            ->and(DB::scalar("SELECT current_setting('app.tenant_id', true)"))->toBe($s->tenant)
            ->and(DB::table('customers')->orderBy('id')->pluck('id')->all())->toBe(collect([$s->a, $s->b])->sort()->values()->all())
            ->and(DB::table('customers')->where('id', $foreign)->exists())->toBeFalse()
            ->and(sessionLimits()['transaction_timeout'])->toBe('0');
        oneMerge($s);
        expect(seenFromOutside($s)['snapshots'])->toBe(1);
    } finally {
        cleanupTenants([$s->tenant, $other]);
    }
});

it('a profile that somebody holds for too long: the page gets one clear sentence, and nothing has changed', function (): void {
    legacyIdentityShapeEnforce();
    $tenant = createTenant();
    activateTenant($tenant);
    [$a, $b] = [enforcedCustomer($tenant->identifier(), '2026-05-01 10:00:00+00'), enforcedCustomer($tenant->identifier(), '2026-06-01 10:00:00+00')];
    $actor = ticketActor(['customers.merge']);
    commitFixtures();
    config(['database.connections.pgsql_second' => config('database.connections.pgsql_platform')]);
    try {
        $s = (object) ['tenant' => $tenant->identifier(), 'a' => $a, 'b' => $b];
        $before = seenFromOutside($s);
        DB::connection('pgsql_second')->beginTransaction();
        DB::connection('pgsql_second')->select('SELECT id FROM customers WHERE id = ? FOR UPDATE', [$b]);

        $this->actingAs($actor, 'staff')
            ->postJson("https://localhost/api/staff/customers/{$a}/merge", ['merged_id' => $b, 'reason' => 'fixture: same player', 'confirm' => 'MERGE'])
            ->assertStatus(409)
            ->assertJsonPath('detail', __('customers.merge.not_done'));

        DB::connection('pgsql_second')->rollBack();
        expect(seenFromOutside($s))->toBe($before);
    } finally {
        DB::purge('pgsql_second');
        cleanupTenants([$tenant->identifier()]);
    }
});

it('a deadlock is tried again, three times in all', function (int $deadlocks): void {
    $s = oneMergeScene();
    try {
        $before = seenFromOutside($s);
        $tries = 0;
        $run = function () use ($s, $deadlocks, &$tries): string {
            return oneMerge($s, function (string $chunk) use ($deadlocks, &$tries): void {
                if ($chunk === 'tickets' && ++$tries <= $deadlocks) {
                    DB::unprepared("DO $$ BEGIN RAISE EXCEPTION 'deadlock detected' USING ERRCODE = '40P01'; END $$");
                }
            });
        };
        if ($deadlocks < 3) {
            expect($run())->toBeString()->and(seenFromOutside($s)['snapshots'])->toBe(1)->and($tries)->toBe($deadlocks + 1);
        } else {
            expect($run)->toThrow(MergeNotDone::class);
            expect($tries)->toBe(3)->and(seenFromOutside($s))->toBe($before);
        }
    } finally {
        endScene($s);
    }
})->with([1, 2, 3]);

it('a new ticket at the same moment, from another process, ends on the survivor — whoever comes first', function (string $first): void {
    $s = oneMergeScene();
    try {
        if ($first === 'the ticket') {
            // It stands with the chat in its hand until the merge waits for that chat, and then asks for the profile
            // (its foreign key). No deadlock: the key does not wait for the lock the merge has on the profile.
            $other = inAnotherProcess($s, 'ticket', ['chat' => $s->chat, 'stand_after_sql' => 'update "conversations"', 'until' => 'somebody waits']);
            $other->waitUntil(fn (string $type, string $output): bool => str_contains($output, 'standing'));
            $takenBack = 0;
            Event::listen(TransactionRolledBack::class, function () use (&$takenBack): void {
                $takenBack++;
            });
            oneMerge($s);
            expect($takenBack)->toBe(0, 'the two waited for each other');
        } else {
            $other = null;
            oneMerge($s, function (string $chunk) use ($s, &$other): void {
                if ($chunk === 'conversations') {
                    $other = inAnotherProcess($s, 'ticket', ['chat' => $s->chat]);
                    expect(somebodyWaits())->toBeTrue('the ticket did not wait');
                }
            });
        }
        $answer = itsAnswer($other);

        expect($answer)->toHaveKey('id')
            ->and(seenFromOutside($s)['tickets'])->toBe(collect([$s->ticket => $s->a, $answer['id'] => $s->a])->sortKeys()->all());
    } finally {
        endScene($s);
    }
})->with(['the ticket', 'the merge']);

it('a message in a known chat at the same moment waits, is stored once and belongs to the survivor', function (): void {
    $s = oneMergeScene();
    try {
        $other = null;
        oneMerge($s, function (string $chunk) use ($s, &$other): void {
            if ($chunk === 'tickets') {
                $other = inAnotherProcess($s, 'message', ['user' => 'user-b', 'bot' => 'fixture_bot', 'name' => 'New Name']);
                expect(somebodyWaits())->toBeTrue('the message did not wait');
            }
        });
        $answer = itsAnswer($other);

        $seen = seenFromOutside($s);
        expect($answer['chat'] ?? $answer)->toBe($s->chat)
            ->and($seen['chats'])->toBe([$s->chat => $s->a])
            ->and($seen['profiles'])->toHaveCount(2)
            ->and(DB::connection('pgsql_platform')->table('messages')->where('conversation_id', $s->chat)->where('id', $answer['id'])->count())->toBe(1);
    } finally {
        endScene($s);
    }
});

it('a responsible-gambling flag set from another process during the merge waits, and lands on the profile that is live then', function (bool $fails): void {
    $s = oneMergeScene();
    try {
        $other = null;
        $run = function () use ($s, $fails, &$other): void {
            oneMerge($s, function (string $chunk) use ($s, $fails, &$other): void {
                if ($chunk === 'tickets') {
                    $other = inAnotherProcess($s, 'flag', ['customer' => $s->b, 'actor' => $s->actor]);
                    expect(somebodyWaits())->toBeTrue('the flag did not wait');
                    if ($fails) {
                        throw new RuntimeException('chaos');
                    }
                }
            });
        };
        $fails ? expect($run)->toThrow(RuntimeException::class, 'chaos') : $run();

        expect(itsAnswer($other))->toHaveKey('id')
            ->and(DB::connection('pgsql_platform')->table('customers')->where('tenant_id', $s->tenant)->where('rg_flag', true)->pluck('id')->all())
            ->toBe([$fails ? $s->b : $s->a]);
    } finally {
        endScene($s);
    }
})->with(['the merge ends well' => false, 'the merge fails' => true]);

it('the relay sends the events of a merge that became visible late, although newer events of the company went out already', function (): void {
    $s = oneMergeScene();
    try {
        $outbox = fn () => DB::connection('pgsql_platform')->table('outbox')->where('tenant_id', $s->tenant);
        $newer = null;
        Event::listen(TransactionCommitting::class, function (TransactionCommitting $event) use ($s, $outbox, &$newer): void {
            if ($newer !== null || $event->connection->getName() !== 'pgsql') {
                return;
            }
            // The merge has written its events and has not saved them. Somebody else saves a newer one now.
            $newer = '';
            expect(itsAnswer(inAnotherProcess($s, 'message', ['user' => 'user-new', 'bot' => 'fixture_bot'])))->toHaveKey('id');
            relayAll($s->tenant);
            $newer = (string) $outbox()->where('name', 'message.received')->sole(['id'])->id;
        });
        oneMerge($s);

        expect(strcmp($outbox()->where('name', 'customer.merged')->sole(['id'])->id, (string) $newer))->toBeLessThan(0);

        relayAll($s->tenant);
        expect(DB::connection('pgsql_platform')->table('events')->where('tenant_id', $s->tenant)->where('name', 'customer.merged')->count())->toBe(1);
    } finally {
        endScene($s);
    }
});

it('NFR-02: 500 chats and 500 tickets fit into the time limit', function (): void {
    $s = oneMergeScene();
    try {
        $platform = DB::connection('pgsql_platform');
        $platform->statement("INSERT INTO conversations (id, tenant_id, channel, channel_ref_id, external_chat_id, customer_id, state)
            SELECT gen_random_uuid(), ?, 'telegram', 'fixture_bot', 'bulk-'||n, ?, 'active' FROM generate_series(1, 500) n", [$s->tenant, $s->b]);
        $platform->statement("INSERT INTO tickets (id, tenant_id, conversation_id, customer_id, number, status, priority, source)
            SELECT gen_random_uuid(), tenant_id, id, customer_id, 100000 + row_number() OVER (), 'closed', 'normal', 'agent' FROM conversations WHERE tenant_id = ? AND external_chat_id LIKE 'bulk-%'", [$s->tenant]);

        $start = hrtime(true);
        oneMerge($s);
        fwrite(STDERR, sprintf("\n[NFR-02] 501 chats + 501 tickets in one transaction: %d ms\n", (hrtime(true) - $start) / 1e6));

        expect(DB::table('conversations')->where('customer_id', $s->a)->count())->toBe(501)
            ->and(DB::table('tickets')->where('customer_id', $s->a)->count())->toBe(501);
    } finally {
        endScene($s);
    }
});
