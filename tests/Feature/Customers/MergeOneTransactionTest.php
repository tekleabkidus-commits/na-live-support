<?php

declare(strict_types=1);

use App\Domain\Conversations\Adapters\InboundSender;
use App\Domain\Conversations\Adapters\NormalizedInbound;
use App\Domain\Conversations\Inbound\InboundPersister;
use App\Domain\Conversations\Messages\MessageKind;
use App\Domain\Conversations\Outbound\ComposeOutbound;
use App\Domain\Customers\Identity\UnlinkIdentity;
use App\Domain\Customers\Merge\CustomerMerge;
use App\Domain\Customers\Merge\MergeNotDone;
use App\Domain\Customers\Merge\UnmergeCustomer;
use App\Domain\Org\Seeding\OrganizationSeeder;
use App\Events\Conversations\RealtimePush;
use App\Models\Conversation;
use App\Models\Role;
use App\Models\User;
use App\Support\Events\OutboxRelay;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\QueryException;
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
        'events' => $look->table('outbox')->where('tenant_id', $s->tenant)->orderBy('name')->pluck('name')->all(),
        'audit' => $look->table('audit_log')->where('tenant_id', $s->tenant)->orderBy('action_key')->pluck('action_key')->all(),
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

/** @return array{id?: string, chat?: string, error?: string, waited?: ?bool} */
function itsAnswer(Process $process): array
{
    $process->wait();
    $lines = explode("\n", trim($process->getOutput()));

    return (array) json_decode((string) end($lines), true) + ($process->isSuccessful() ? [] : ['error' => $process->getErrorOutput()]);
}

/** Until another session waits for this one (true), or two seconds have passed (false). */
function somebodyWaits(): bool
{
    $session = DB::scalar('SELECT pg_backend_pid()');
    for ($i = 0; $i < 150; $i++) {
        if ((bool) DB::connection('pgsql_platform')->scalar('SELECT EXISTS (SELECT 1 FROM pg_stat_activity WHERE ? = ANY (pg_blocking_pids(pid)))', [$session])) {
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

it('a process that is killed right after the COMMIT leaves the whole merge, its events and its audit entry included', function (): void {
    $whole = $killed = oneMergeScene();
    try {
        oneMerge($whole); // what a merge leaves that nobody disturbs
        $killed = oneMergeScene();
        $before = seenFromOutside($killed);

        $merge = inAnotherProcess($killed, 'merge', ['survivor' => $killed->a, 'merged' => $killed->b, 'actor' => $killed->actor, 'stand_at' => 'committed']);
        $merge->waitUntil(fn (string $type, string $output): bool => str_contains($output, 'standing'));
        $merge->signal(9);
        try {
            $merge->wait();
        } catch (Symfony\Component\Process\Exception\ProcessSignaledException) {
        }

        [$done, $seen] = [seenFromOutside($whole), seenFromOutside($killed)];
        expect(array_values(array_unique([...$seen['chats'], ...$seen['tickets'], ...$seen['identities']])))->toBe([$killed->a])
            ->and($seen['snapshots'])->toBe(1)
            ->and($seen['events'])->toBe($done['events'])->not->toBe($before['events'])
            ->and($seen['audit'])->toBe($done['audit'])->not->toBe($before['audit']);
    } finally {
        endScene($whole);
        endScene($killed);
    }
});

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

it('a merge that is saved stays a success when Redis cannot take the progress messages', function (): void {
    $s = oneMergeScene();
    try {
        config(['queue.connections.gone' => ['connection' => 'gone'] + config('queue.connections.redis'), 'queue.default' => 'gone',
            'database.redis.gone' => ['host' => '127.0.0.1', 'port' => 1] + config('database.redis.default')]);

        expect(fn () => Queue::connection('gone')->size())->toThrow(RedisException::class);
        expect(oneMerge($s))->toBeString()->and(seenFromOutside($s)['snapshots'])->toBe(1)
            ->and((int) DB::table('customers')->where('id', $s->a)->value('tickets_count'))->toBe(1);
    } finally {
        endScene($s);
    }
});

it('an error of the data itself is not answered with "try again"', function (): void {
    $s = oneMergeScene();
    try {
        $before = seenFromOutside($s);
        expect(fn () => oneMerge($s, fn (string $chunk) => $chunk === 'tickets' ? DB::select("SELECT 'x'::uuid") : null))->toThrow(QueryException::class, 'invalid input syntax');
        expect(seenFromOutside($s))->toBe($before);
    } finally {
        endScene($s);
    }
});

it('somebody who holds a ticket and then asks for its chat is not disturbed: the merge gives way, and can be done afterwards', function (): void {
    $s = oneMergeScene();
    try {
        $other = inAnotherProcess($s, 'ticket then chat', ['ticket' => $s->ticket, 'chat' => $s->chat, 'stand_after_sql' => 'update "tickets"', 'until' => 'somebody waits']);
        $other->waitUntil(fn (string $type, string $output): bool => str_contains($output, 'standing'));
        $before = seenFromOutside($s);

        expect(fn () => oneMerge($s))->toThrow(MergeNotDone::class);
        expect(itsAnswer($other))->toBe(['id' => '1', 'waited' => true])
            ->and(seenFromOutside($s)['tickets'])->toBe($before['tickets']);
        oneMerge($s);
        expect(seenFromOutside($s)['snapshots'])->toBe(1);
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

        expect($during)->toBe(['lock_timeout' => '500ms', 'statement_timeout' => '5s', 'transaction_timeout' => '5s'])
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

        expect($answer)->toHaveKey('id')->toHaveKey('waited', $first === 'the ticket' ? true : null)
            ->and(seenFromOutside($s)['tickets'])->toBe(collect([$s->ticket => $s->a, $answer['id'] => $s->a])->sortKeys()->all());
    } finally {
        endScene($s);
    }
})->with(['the ticket', 'the merge']);

it('a split at the same moment, from another process, ends on the survivor — whoever comes first', function (string $first): void {
    $s = oneMergeScene();
    try {
        $role = Role::query()->create(['name' => 'Fixture Splitter', 'color' => 'role-agent', 'permissions' => ['tickets.split'], 'scopes' => ['tickets' => 'All']]);
        User::query()->findOrFail($s->actor)->forceFill(['role_id' => $role->getKey()])->save();
        $split = ['ticket' => $s->ticket, 'message' => reopenCustomerMessage($s->tenant, $s->chat), 'actor' => $s->actor];
        if ($first === 'the split') {
            // It stands with the chat in its hand until the merge waits for that chat.
            $other = inAnotherProcess($s, 'split', $split + ['stand_after_sql' => 'FROM conversations WHERE id = ? FOR UPDATE', 'until' => 'somebody waits']);
            $other->waitUntil(fn (string $type, string $output): bool => str_contains($output, 'standing'));
            oneMerge($s);
        } else {
            $other = null;
            oneMerge($s, function (string $chunk) use ($s, $split, &$other): void {
                if ($chunk === 'conversations') {
                    $other = inAnotherProcess($s, 'split', $split);
                    expect(somebodyWaits())->toBeTrue('the split did not wait');
                }
            });
        }
        $answer = itsAnswer($other);

        expect($answer)->toHaveKey('id')->toHaveKey('waited', $first === 'the split' ? true : null)
            ->and(seenFromOutside($s)['tickets'])->toBe(collect([$s->ticket => $s->a, $answer['id'] => $s->a])->sortKeys()->all())
            ->and(json_decode((string) DB::connection('pgsql_platform')->table('outbox')->where('tenant_id', $s->tenant)
                ->where('name', 'ticket.created')->value('payload'), true)['customer_id'])->toBe($first === 'the split' ? $s->b : $s->a);
    } finally {
        endScene($s);
    }
})->with(['the split', 'the merge']);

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
            ->and(DB::connection('pgsql_platform')->table('messages')->where('conversation_id', $s->chat)->where('id', $answer['id'])->count())->toBe(1)
            ->and(namedFor($answer))->toBe([$s->a]);
    } finally {
        endScene($s);
    }
});

it('a message that has its chat already does not stand against a merge, an undo or an unlink: they wait, and nothing is taken back', function (string $act): void {
    $s = oneMergeScene();
    try {
        [$run] = $act === 'merge' ? [fn () => oneMerge($s)] : separation($s, $act);
        $other = inAnotherProcess($s, 'message', ['user' => 'user-b', 'bot' => 'fixture_bot', 'stand_after_sql' => 'update "conversations" set "last_customer_message_at"', 'until' => 'somebody waits']);
        $other->waitUntil(fn (string $type, string $output): bool => str_contains($output, 'standing'));
        $before = seenFromOutside($s)['chats'][$s->chat];
        $takenBack = 0;
        Event::listen(TransactionRolledBack::class, function () use (&$takenBack): void {
            $takenBack++;
        });

        $run();

        $answer = itsAnswer($other);
        expect($answer)->not->toHaveKey('error')->toHaveKey('waited', true)
            ->and($takenBack)->toBe(0, 'the two waited for each other')
            ->and(namedFor($answer))->toBe([$before])
            ->and(seenFromOutside($s)['chats'][$s->chat])->not->toBe($before);
    } finally {
        endScene($s);
    }
})->with(['merge', 'undo', 'unlink']);

it('an incoming message and a reply that is sent in the same chat do not wait for each other — whoever comes first', function (string $first): void {
    $s = oneMergeScene();
    try {
        Queue::fake();
        $message = ['user' => 'user-b', 'bot' => 'fixture_bot'];
        $send = fn (): string => app(ComposeOutbound::class)->compose(Conversation::query()->findOrFail($s->chat), 'agent', $s->actor, 'text', 'fixture: a reply', 'fixture-'.uniqid())->identifier();
        $answer = null;
        if ($first === 'the message') {
            $other = inAnotherProcess($s, 'message', $message + ['stand_after_sql' => 'update "conversations" set "last_customer_message_at"', 'until' => 'somebody waits']);
            $other->waitUntil(fn (string $type, string $output): bool => str_contains($output, 'standing'));
            $send();
            expect($other->isRunning())->toBeTrue('the reply waited for the message');
            $answer = itsAnswer($other);
        } else {
            $waited = false;
            DB::listen(function ($query) use ($s, $message, &$answer, &$waited): void {
                if ($answer === null && str_contains($query->sql, 'insert into "messages"')) {
                    $answer = [];
                    $other = inAnotherProcess($s, 'message', $message);
                    while ($other->isRunning() && ! $waited) {
                        $waited = somebodyWaits();
                    }
                    expect($waited)->toBeFalse('the message waited for the reply');
                    $answer = itsAnswer($other);
                }
            });
            $send();
        }

        expect($answer)->toHaveKey('id')->not->toHaveKey('error')
            ->and(DB::connection('pgsql_platform')->table('messages')->where('conversation_id', $s->chat)->orderBy('direction')->pluck('direction')->all())->toBe(['in', 'out']);
    } finally {
        endScene($s);
    }
})->with(['the message', 'the reply']);

it('a message in a known chat that waits for an undo or an unlink names the profile that has the chat then', function (string $act): void {
    $s = oneMergeScene();
    try {
        [$run] = separation($s, $act);
        $other = null;
        // The act has the profile, the chat and the ticket at this place.
        $place = $act === 'undo' ? 'update "customer_merge_snapshots"' : 'insert into "customers"';
        DB::listen(function ($query) use ($s, $place, &$other): void {
            if ($other === null && str_contains($query->sql, $place)) {
                $other = inAnotherProcess($s, 'message', ['user' => 'user-b', 'bot' => 'fixture_bot']);
                expect(somebodyWaits())->toBeTrue('the message did not wait');
            }
        });
        $run();
        $answer = itsAnswer($other);

        $owner = seenFromOutside($s)['chats'][$s->chat];
        expect($answer['chat'] ?? $answer)->toBe($s->chat)
            ->and($owner)->not->toBe($act === 'undo' ? $s->a : $s->b)
            ->and(namedFor($answer))->toBe([$owner]);
    } finally {
        endScene($s);
    }
})->with(['undo', 'unlink']);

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
            $newer = (string) new UuidV7;
            $outbox()->insert(['id' => $newer, 'tenant_id' => $s->tenant, 'event_id' => (string) new UuidV7, 'name' => 'customer.updated',
                'payload' => json_encode(['tenant_id' => $s->tenant, 'customer_id' => $s->a]), 'occurred_at' => now()]);
            relayAll($s->tenant);
            bindTenant($s->tenant); // the relay works for no company in particular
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

it('Doc 06 EC-04 / FS-03: a new ticket and a split in one chat at the same moment are both done — whoever comes first', function (string $first): void {
    $s = oneMergeScene();
    try {
        $role = Role::query()->create(['name' => 'Fixture Splitter', 'color' => 'role-agent', 'permissions' => ['tickets.split'], 'scopes' => ['tickets' => 'All']]);
        User::query()->findOrFail($s->actor)->forceFill(['role_id' => $role->getKey()])->save();
        $acts = [
            'ticket' => ['chat' => $s->chat],
            'split' => ['ticket' => $s->ticket, 'message' => reopenCustomerMessage($s->tenant, $s->chat), 'actor' => $s->actor],
        ];
        // The first one stands with what it took first (the chat, and the ticket number) until the other waits for it.
        $holds = $first === 'ticket' ? 'UPDATE tenant_sequences' : 'FROM conversations WHERE id = ? FOR UPDATE';
        $one = inAnotherProcess($s, $first, $acts[$first] + ['stand_after_sql' => $holds, 'until' => 'somebody waits']);
        $one->waitUntil(fn (string $type, string $output): bool => str_contains($output, 'standing'));
        $second = $first === 'ticket' ? 'split' : 'ticket';
        $answers = [itsAnswer(inAnotherProcess($s, $second, $acts[$second])), itsAnswer($one)];

        expect(array_column($answers, 'error'))->toBe([])->and($answers[1]['waited'])->toBeTrue()
            ->and(DB::connection('pgsql_platform')->table('tickets')->where('conversation_id', $s->chat)->where('status', 'new')->count())->toBe(2);
    } finally {
        endScene($s);
    }
})->with(['ticket', 'split']);

// ── The door of an incoming message (InboundPersister) ───────────────────────

/** One message through the real door, in this process. */
function oneMessage(string $customerId, string $user, string $bot, string $text = 'fixture'): App\Models\Message
{
    $inbound = new NormalizedInbound($user, 'ext-'.uniqid(), new InboundSender($user, 'Fixture', null), MessageKind::Text, $text, [], null, [], CarbonImmutable::now('UTC'), uniqid());

    return app(InboundPersister::class)->persist('telegram', $bot, $inbound, $customerId);
}

/**
 * The profiles that a message of another process names: as its author, and in its events.
 *
 * @param  array<string, mixed>  $answer
 * @return list<string>
 */
function namedFor(array $answer): array
{
    $look = DB::connection('pgsql_platform');
    $events = $look->table('outbox')->where('payload->conversation_id', $answer['chat'])
        ->where(fn ($event) => $event->where('payload->message_id', $answer['id'])->orWhere('name', 'conversation.created'))
        ->pluck('payload')->map(fn (string $payload): string => json_decode($payload, true)['customer_id']);

    return $events->push($look->table('messages')->where('id', $answer['id'])->value('author_id'))->unique()->values()->all();
}

/** @return list<string> */
function profilesOfTheChats(object $s): array
{
    return array_values(array_unique(seenFromOutside($s)['chats']));
}

it('a first message in another bot at the moment of a merge opens its chat on the survivor — whoever comes first', function (string $first): void {
    $s = oneMergeScene();
    try {
        $message = ['user' => 'user-b', 'bot' => 'another_bot'];
        if ($first === 'the message') {
            $other = inAnotherProcess($s, 'message', $message + ['stand_after_sql' => 'insert into "conversations"', 'until' => 'somebody waits']);
            $other->waitUntil(fn (string $type, string $output): bool => str_contains($output, 'standing'));
            $takenBack = 0;
            Event::listen(TransactionRolledBack::class, function () use (&$takenBack): void {
                $takenBack++;
            });
            oneMerge($s);
            expect($takenBack)->toBe(0, 'the two waited for each other');
        } else {
            $other = null;
            oneMerge($s, function (string $chunk) use ($s, $message, &$other): void {
                if ($chunk === 'conversations') {
                    $other = inAnotherProcess($s, 'message', $message);
                    expect(somebodyWaits())->toBeTrue('the message did not wait');
                }
            });
        }
        $answer = itsAnswer($other);

        $seen = seenFromOutside($s);
        expect($answer)->toHaveKey('id')->toHaveKey('waited', $first === 'the message' ? true : null)
            ->and($seen['chats'])->toBe(collect([$s->chat => $s->a, $answer['chat'] => $s->a])->sortKeys()->all())
            ->and($seen['profiles'])->toHaveCount(2)
            ->and(DB::connection('pgsql_platform')->table('messages')->where('conversation_id', $answer['chat'])->count())->toBe(1);
    } finally {
        endScene($s);
    }
})->with(['the message', 'the merge']);

it('two first messages of one person in two bots do not wait for each other, and a flag set meanwhile waits for them only', function (): void {
    $s = oneMergeScene();
    try {
        $one = inAnotherProcess($s, 'message', ['user' => 'user-b', 'bot' => 'bot_one', 'stand_after_sql' => 'insert into "conversations"', 'until' => 'somebody waits']);
        $one->waitUntil(fn (string $type, string $output): bool => str_contains($output, 'standing'));
        $two = itsAnswer(inAnotherProcess($s, 'message', ['user' => 'user-b', 'bot' => 'bot_two']));
        expect($two)->toHaveKey('id')->and($one->isRunning())->toBeTrue('the second message waited for the first');

        expect(itsAnswer(inAnotherProcess($s, 'flag', ['customer' => $s->b, 'actor' => $s->actor])))->toHaveKey('id')
            ->and(itsAnswer($one))->toHaveKey('id')->toHaveKey('waited', true)
            ->and(seenFromOutside($s)['chats'])->toHaveCount(3)
            ->and(DB::table('customers')->where('id', $s->b)->value('rg_flag'))->toBeTrue();
    } finally {
        endScene($s);
    }
});

it('a note or a ticket that only points at the chat or the profile does not wait for the merge', function (): void {
    $s = oneMergeScene();
    try {
        $seen = [];
        oneMerge($s, function (string $chunk) use ($s, &$seen): void {
            if ($chunk === 'conversations') {
                DB::connection('pgsql_platform')->transaction(function ($look) use ($s, &$seen): void {
                    $look->statement("SET LOCAL lock_timeout = '300ms'");
                    foreach (['conversations' => $s->chat, 'customers' => $s->b, 'tickets' => $s->ticket] as $table => $id) {
                        $seen[] = $look->table($table)->where('id', $id)->lock('for key share')->value('id'); // what a foreign key does
                    }
                });
            }
        });
        expect($seen)->toBe([$s->chat, $s->b, $s->ticket]);
    } finally {
        endScene($s);
    }
});

it('routing of a ticket at the moment of a merge ends well, and the ticket belongs to the survivor', function (): void {
    $s = oneMergeScene();
    try {
        app(OrganizationSeeder::class)->seed();
        $other = null;
        oneMerge($s, function (string $chunk) use ($s, &$other): void {
            if ($chunk === 'tickets') {
                $other = inAnotherProcess($s, 'route', ['ticket' => $s->ticket]);
                expect(somebodyWaits())->toBeTrue('routing did not meet the merge');
            }
        });

        expect(itsAnswer($other))->toHaveKey('id')
            ->and(seenFromOutside($s)['tickets'])->toBe([$s->ticket => $s->a])
            ->and(DB::connection('pgsql_platform')->table('audit_log')->where('tenant_id', $s->tenant)->where('action_key', 'routing.engine_error_parked')->count())->toBe(0);
    } finally {
        endScene($s);
    }
});

it('a new chat follows two merges in a row, and lands on the own profile again after the undo', function (): void {
    $s = oneMergeScene();
    try {
        $c = enforcedCustomer($s->tenant, '2026-04-01 10:00:00+00');
        $first = oneMerge($s);
        $second = app(CustomerMerge::class)->execute($c, $s->a, [], 'fixture: same player', $s->actor);
        $chat = oneMessage($s->b, 'user-b', 'bot_one')->conversation_id;
        $events = DB::table('outbox')->where('payload->conversation_id', $chat)->pluck('payload')->implode("\n");
        expect(DB::table('conversations')->where('id', $chat)->value('customer_id'))->toBe($c)
            ->and($events)->toContain($c)->not->toContain($s->b);

        app(UnmergeCustomer::class)->undo($second, 'fixture: two people', $s->actor);
        app(UnmergeCustomer::class)->undo($first, 'fixture: two people', $s->actor);
        $chat = oneMessage($s->b, 'user-b', 'bot_two')->conversation_id;
        expect(DB::table('conversations')->where('id', $chat)->value('customer_id'))->toBe($s->b);
    } finally {
        endScene($s);
    }
});

it('a message is stored also when the profiles point at each other', function (): void {
    $s = oneMergeScene();
    try {
        DB::table('customers')->where('id', $s->a)->update(['merged_into_id' => $s->b]);
        DB::table('customers')->where('id', $s->b)->update(['merged_into_id' => $s->a]);

        $message = oneMessage($s->b, 'user-b', 'another_bot');

        expect($message->exists)->toBeTrue()
            ->and(DB::table('conversations')->where('id', $message->conversation_id)->value('customer_id'))->toBeIn([$s->a, $s->b]);
    } finally {
        endScene($s);
    }
});

it('a message in a chat that exists reads no profile and locks none', function (): void {
    $s = oneMergeScene();
    try {
        $statements = [];
        DB::listen(function ($query) use (&$statements): void {
            $statements[] = $query->sql;
        });
        oneMessage($s->b, 'user-b', 'fixture_bot');

        expect(array_values(array_filter($statements, fn (string $sql): bool => str_contains($sql, '"customers"') || str_contains($sql, 'for share'))))->toBe([])
            ->and($statements)->not->toBe([]);
    } finally {
        endScene($s);
    }
});

it('a deadlock while a message is stored: it is tried again, and there is one message, one chat and one set of events', function (): void {
    $s = oneMergeScene();
    try {
        deadlocksAt('insert into "messages"', 2);
        $message = oneMessage($s->b, 'user-b', 'another_bot');

        expect(DB::table('messages')->pluck('id')->all())->toBe([$message->identifier()])
            ->and(DB::table('conversations')->count())->toBe(2)
            ->and(DB::table('outbox')->where('tenant_id', $s->tenant)->orderBy('id')->pluck('name')->all())->toBe(['conversation.created', 'message.received']);
    } finally {
        endScene($s);
    }
});

/**
 * ADR 0044 — what holds for the merge holds for its undo and for an unlink.
 *
 * @return array{0: Closure(): mixed, 1: Closure(): bool} the act, and whether somebody else sees it done
 */
function separation(object $s, string $act): array
{
    $look = DB::connection('pgsql_platform');
    if ($act === 'undo') {
        $snapshot = oneMerge($s);

        return [fn () => app(UnmergeCustomer::class)->undo($snapshot, 'fixture: two people', $s->actor),
            fn (): bool => $look->table('customer_merge_snapshots')->where('id', $snapshot)->value('undone_at') !== null];
    }
    $identity = (string) $look->table('customer_identities')->where('tenant_id', $s->tenant)->value('id');

    return [fn () => app(UnlinkIdentity::class)->unlink($identity, 'fixture: a shared account', $s->actor),
        fn (): bool => $look->table('customer_identities')->where('id', $identity)->value('customer_id') !== $s->b];
}

/** End our own session at the first COMMIT; with $saved the database has saved it before, and nobody tells us. */
function loseTheCommit(bool $saved, bool &$lost): void
{
    Event::listen(TransactionCommitting::class, function (TransactionCommitting $event) use ($saved, &$lost): void {
        if (! $lost && $event->connection->getName() === 'pgsql') {
            $lost = true;
            $pdo = DB::connection()->getPdo();
            $session = $pdo->query('SELECT pg_backend_pid()')->fetchColumn();
            if ($saved) {
                $pdo->commit();
            }
            DB::connection('pgsql_second')->select('SELECT pg_terminate_backend(?, 5000)', [$session]);
        }
    });
}

it('when the answer to the COMMIT of an undo or an unlink is lost, what is saved is reported as done, also after a deadlock at the look', function (string $act, int $deadlocks): void {
    $s = oneMergeScene();
    try {
        [$run, $done] = separation($s, $act);
        $lost = false;
        loseTheCommit(true, $lost);
        DB::connection()->beforeExecuting(function (string $sql) use (&$lost, &$deadlocks): void {
            if ($lost && $deadlocks > 0 && preg_match('/for share/i', $sql) === 1) {
                $deadlocks--;
                DB::unprepared("DO $$ BEGIN RAISE EXCEPTION 'deadlock detected' USING ERRCODE = '40P01'; END $$");
            }
        });

        $answer = $run();

        expect($lost)->toBeTrue()->and($deadlocks)->toBe(0)->and($done())->toBeTrue();
        if ($act === 'unlink') {
            expect($answer)->toMatchArray(['moved_conversations' => 1, 'moved_tickets' => 1])
                ->and(seenFromOutside($s)['chats'][$s->chat])->toBe($answer['new_customer_id']);
        }
    } finally {
        endScene($s);
    }
})->with(['undo', 'unlink'])->with([0, 2]);

it('when the connection ends just before the COMMIT of an undo or an unlink, nothing is saved and it says so', function (string $act): void {
    $s = oneMergeScene();
    try {
        [$run, $done] = separation($s, $act);
        $before = seenFromOutside($s);
        $lost = false;
        loseTheCommit(false, $lost);

        expect($run)->toThrow(MergeNotDone::class);
        expect($lost)->toBeTrue()->and($done())->toBeFalse()->and(seenFromOutside($s))->toBe($before);
    } finally {
        endScene($s);
    }
})->with(['undo', 'unlink']);

it('an undo and an unlink have the time limits of a merge, and the connection has its former ones afterwards', function (string $act): void {
    $s = oneMergeScene();
    try {
        [$run, $done] = separation($s, $act);
        $before = sessionLimits();
        $during = null;
        $looking = false;
        DB::connection()->beforeExecuting(function (string $sql) use (&$during, &$looking): void {
            if ($during === null && ! $looking && str_contains($sql, 'insert into "audit_log"')) {
                $looking = true;
                $during = sessionLimits();
            }
        });

        $run();

        expect($during)->toBe(['lock_timeout' => '500ms', 'statement_timeout' => '5s', 'transaction_timeout' => '5s'])
            ->and(sessionLimits())->toBe($before)->and($done())->toBeTrue();
    } finally {
        endScene($s);
    }
})->with(['undo', 'unlink']);

it('a chat that somebody holds for too long: the undo and the unlink give up, and nothing has changed', function (string $act): void {
    $s = oneMergeScene();
    try {
        [$run] = separation($s, $act);
        $before = seenFromOutside($s);
        config(['database.connections.pgsql_holder' => config('database.connections.pgsql_platform')]);
        DB::connection('pgsql_holder')->beginTransaction();
        DB::connection('pgsql_holder')->select('SELECT id FROM conversations WHERE id = ? FOR UPDATE', [$s->chat]);
        DB::statement("SET statement_timeout = '8s'"); // so that a wait without a limit ends the test and not the suite

        expect($run)->toThrow(MergeNotDone::class);

        DB::connection('pgsql_holder')->rollBack();
        expect(seenFromOutside($s))->toBe($before);
    } finally {
        DB::statement('RESET statement_timeout');
        DB::purge('pgsql_holder');
        endScene($s);
    }
})->with(['undo', 'unlink']);

it('somebody has the profile and then wants its chat: the undo and the unlink wait for them, no deadlock', function (string $act): void {
    $s = oneMergeScene();
    try {
        [$run, $done] = separation($s, $act);
        $holder = seenFromOutside($s)['chats'][$s->chat];
        $other = inAnotherProcess($s, 'profile then chat', ['customer' => $holder, 'chat' => $s->chat, 'stand_after_sql' => 'update "customers"', 'until' => 'somebody waits']);
        $other->waitUntil(fn (string $type, string $output): bool => str_contains($output, 'standing'));
        $taken = 0;
        Event::listen(TransactionRolledBack::class, function (TransactionRolledBack $event) use (&$taken): void {
            $taken += (int) ($event->connection->getName() === 'pgsql');
        });

        $run();

        expect(itsAnswer($other))->toBe(['id' => '1', 'waited' => true])
            ->and($taken)->toBe(0, 'the database had to end this one first')->and($done())->toBeTrue();
    } finally {
        endScene($s);
    }
})->with(['undo', 'unlink']);

it('Doc 08 AC-04: a ticket that is made while the chat moves goes to the new profile, and the answer counts what was moved', function (): void {
    $s = oneMergeScene();
    try {
        [$run] = separation($s, 'unlink');
        $ticket = null;
        $savedBefore = false;
        DB::connection()->beforeExecuting(function (string $sql) use ($s, &$ticket, &$savedBefore): void {
            if ($ticket === null && str_contains($sql, 'insert into "customers"')) {
                $ticket = inAnotherProcess($s, 'ticket', ['chat' => $s->chat]);
                while ($ticket->isRunning() && ! somebodyWaits()) {
                    // until it is saved, or waits for us
                }
                $savedBefore = ! $ticket->isRunning();
            }
        });

        $moved = $run();

        $made = itsAnswer($ticket);
        $new = $moved['new_customer_id'];
        $tickets = seenFromOutside($s)['tickets'];
        expect($made)->toHaveKey('id')
            ->and($tickets)->toHaveCount(2)
            ->and(array_values(array_unique($tickets)))->toBe([$new])
            ->and($moved['moved_tickets'])->toBe($savedBefore ? 2 : 1);
    } finally {
        endScene($s);
    }
});

it('Doc 08 AC-04 / FR-13: a first message in another bot that waits for an undo or an unlink opens its chat on the profile that has the account then', function (string $act): void {
    $s = oneMergeScene();
    try {
        [$run] = separation($s, $act);
        $other = null;
        $place = $act === 'undo' ? 'update "customer_merge_snapshots"' : 'insert into "customers"';
        DB::listen(function ($query) use ($s, $place, &$other): void {
            if ($other === null && str_contains($query->sql, $place)) {
                $other = inAnotherProcess($s, 'message', ['user' => 'user-b', 'bot' => 'another_bot']);
                expect(somebodyWaits())->toBeTrue('the message did not wait');
            }
        });
        $run();
        $answer = itsAnswer($other);

        $look = DB::connection('pgsql_platform');
        $owner = $look->table('customer_identities')->where('tenant_id', $s->tenant)->where('value', 'user-b')->value('customer_id');
        expect($answer)->toHaveKey('chat')
            ->and($owner)->not->toBe($act === 'undo' ? $s->a : $s->b)
            ->and($look->table('conversations')->where('id', $answer['chat'])->value('customer_id'))->toBe($owner, 'the chat is with the wrong profile')
            ->and($look->table('messages')->where('conversation_id', $answer['chat'])->count())->toBe(1)
            ->and(namedFor($answer))->toBe([$owner]);
    } finally {
        endScene($s);
    }
})->with(['undo', 'unlink']);

it('a second click on unlink, while the first one is being saved, makes no further profile', function (): void {
    legacyIdentityShapeEnforce();
    $tenant = createTenant();
    activateTenant($tenant);
    $a = enforcedCustomer($tenant->identifier(), '2026-05-01 10:00:00+00');
    $actor = ticketActor(['customers.identity.unlink']);
    DB::table('customer_identities')->insert([
        'id' => $identity = (string) new UuidV7, 'tenant_id' => $tenant->identifier(), 'customer_id' => $a, 'channel' => 'telegram', 'external_user_id' => 'user-a',
        'type' => 'telegram', 'value' => 'user-a', 'source' => 'channel_auto', 'metadata' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $first = null;
    $looks = 0;
    DB::connection()->beforeExecuting(function (string $sql) use ($identity, $actor, &$first, &$looks): void {
        // The door has looked once and found it here; before anything looks again, the first click is saved.
        $looks += (int) str_contains($sql, 'from "customer_identities" where "id"');
        if ($first === null && $looks > 0 && ($looks === 2 || str_contains($sql, 'pg_try_advisory_lock'))) {
            $first = [];
            $first = app(UnlinkIdentity::class)->unlink($identity, 'fixture: the first click', $actor->identifier());
        }
    });

    $this->actingAs($actor, 'staff')
        ->postJson("https://localhost/api/staff/customers/{$a}/identities/{$identity}/unlink", ['reason' => 'fixture: the second click', 'confirm' => 'UNLINK'])
        ->assertStatus(422)->assertJsonPath('detail', __('customers.merge.running'));

    bindTenant($tenant);
    expect($first)->toHaveKey('new_customer_id')
        ->and(DB::table('customers')->count())->toBe(2)
        ->and(DB::table('customer_identities')->where('id', $identity)->value('customer_id'))->toBe($first['new_customer_id']);
});
