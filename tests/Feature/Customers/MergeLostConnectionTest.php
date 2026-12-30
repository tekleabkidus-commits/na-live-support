<?php

declare(strict_types=1);

use App\Domain\Customers\Merge\CustomerMerge;
use App\Domain\Customers\Merge\MergeLock;
use App\Domain\Customers\Merge\MergeNotDone;
use App\Domain\Customers\Rg\RgFlagService;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Uid\UuidV7;

/*
|--------------------------------------------------------------------------
| Doc 08 FS-02 / FR-11 — a merge that loses its database connection leaves nothing behind
|--------------------------------------------------------------------------
|
| The session is really ended (pg_terminate_backend), inside a chunk's transaction: what a restart of the
| database does. The fixtures are committed, because a rollback would take them away, and removed at the end.
*/

it('a merge whose connection ends inside a chunk leaves both profiles as they were', function (string $during, string $sql): void {
    legacyIdentityShapeEnforce();
    $tenantId = createTenant()->identifier();
    [$survivor, $merged] = [enforcedCustomer($tenantId, '2026-05-01 10:00:00+00'), enforcedCustomer($tenantId, '2026-06-01 10:00:00+00')];
    $actor = User::factory()->create()->identifier();
    $conversation = anchoredConversation($tenantId, $merged, 'chat-lost');
    $ticket = rollupTicket($tenantId, $conversation, $merged, 'open');
    $identity = (string) new UuidV7;
    DB::table('customer_identities')->insert([
        'id' => $identity, 'tenant_id' => $tenantId, 'customer_id' => $merged, 'channel' => 'telegram', 'external_user_id' => 'chat-lost',
        'type' => 'telegram', 'value' => 'chat-lost', 'source' => 'channel_auto', 'metadata' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);
    app(RgFlagService::class)->set($merged, 'fixture: asked for a limit', 'staff', $actor);
    commitFixtures();

    try {
        // A role may end its own sessions, so a second connection of the same role does it.
        config(['database.connections.pgsql_second' => config('database.connections.pgsql')]);
        $ended = false;
        DB::connection()->beforeExecuting(function (string $query) use ($sql, &$ended): void {
            if (! $ended && DB::transactionLevel() > 0 && str_contains($query, $sql)) {
                $session = DB::connection()->getPdo()->query('SELECT pg_backend_pid()')->fetchColumn();
                $ended = DB::connection('pgsql_second')->scalar('SELECT pg_terminate_backend(?, 5000)', [$session]);
            }
        });

        $error = null;
        try {
            app(CustomerMerge::class)->execute($survivor, $merged, [], 'fixture: same player', $actor);
        } catch (Throwable $e) {
            $error = $e;
        }

        expect($ended)->toBeTrue('the connection was never ended');

        $look = DB::connection('pgsql_platform');
        $owner = fn (string $table, string $id): string => (string) $look->table($table)->where('id', $id)->value('customer_id');
        expect($owner('conversations', $conversation))->toBe($merged)
            ->and($owner('tickets', $ticket))->toBe($merged)
            ->and($owner('customer_identities', $identity))->toBe($merged)
            ->and($look->table('customer_merge_snapshots')->where('merged_id', $merged)->count())->toBe(0)
            ->and($look->table('customers')->whereIn('id', [$survivor, $merged])->whereNotNull('merged_into_id')->count())->toBe(0)
            ->and($look->table('customers')->whereIn('id', [$survivor, $merged])->where('rg_flag', true)->pluck('id')->all())->toBe([$merged])
            ->and($look->table('audit_log')->where('entity_id', $survivor)->count())->toBe(0)
            ->and($error)->toBeInstanceOf(MergeNotDone::class)
            ->and($error?->getPrevious()?->getMessage())->toContain('no connection to the server'); // the real reason goes to the log

        // Nothing is held: the same two can be merged now.
        expect(app(MergeLock::class)->hold([$survivor, $merged], fn (): string => 'free'))->toBe('free');
        app(CustomerMerge::class)->execute($survivor, $merged, [], 'fixture: again', $actor);
        expect($owner('tickets', $ticket))->toBe($survivor);
    } finally {
        DB::purge('pgsql_second');
        cleanupTenants([$tenantId]);
    }
})->with([
    'conversations' => ['conversations', 'update "conversations" set "customer_id"'],
    'tickets' => ['tickets', 'update "tickets" set "customer_id"'],
    'identities' => ['identities', 'update "customer_identities" set "customer_id"'],
    'the last step' => ['finalize', 'update "customers" set "merged_into_id"'],
]);
