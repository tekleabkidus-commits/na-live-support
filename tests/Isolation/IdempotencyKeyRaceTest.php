<?php

declare(strict_types=1);

use App\Domain\Conversations\Notes\NotesWriter;
use App\Domain\Conversations\Outbound\ComposeOutbound;
use App\Domain\Conversations\Storage\MessageRepository;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/*
 * Doc 04 T-03, Doc 07 FR-29: one idempotency key is one message — also when two requests
 * with that key arrive at the same moment (two inbox tabs sending the same waiting reply).
 *
 * Two real PostgreSQL sessions in one process, the pattern of
 * TicketNumberingConcurrencyTest: the first session writes under the key and does not
 * commit yet; the second must WAIT for it, and is then answered with the first row.
 */

/** @return array{0: string, 1: App\Models\Conversation, 2: Illuminate\Database\Connection} */
function idempotencyRaceScene(): array
{
    Queue::fake();
    $tenant = createTenant();
    $tenantId = $tenant->identifier();
    bindTenant($tenant);
    registerFakeChannel();
    [, $conversation] = conversationFixture();
    commitFixtures(); // the second session must see the fixtures

    config(['database.connections.pgsql_holder' => config('database.connections.pgsql')]);
    $holder = DB::connection('pgsql_holder');
    $holder->statement("SELECT set_config('app.tenant_id', ?, false)", [$tenantId]);

    return [$tenantId, $conversation, $holder];
}

function idempotencyRaceCleanup(string $tenantId): void
{
    $holder = DB::connection('pgsql_holder');
    if ($holder->transactionLevel() > 0) {
        $holder->rollBack();
    }
    DB::purge('pgsql_holder');
    DB::setDefaultConnection('pgsql');
    DB::connection('pgsql')->statement("SET lock_timeout = '5s'"); // TestCase's own value
    cleanupTenants([$tenantId]);
}

it('two sessions composing under ONE key: the second WAITS for the first and is then answered with the first row — one row, one message.queued (Doc 04 T-03)', function (): void {
    [$tenantId, $conversation, $holder] = idempotencyRaceScene();
    $platform = DB::connection('pgsql_platform');

    try {
        // Session one writes under the key and has not committed yet.
        $holder->beginTransaction();
        DB::setDefaultConnection('pgsql_holder');
        $first = app(ComposeOutbound::class)->compose($conversation, 'agent', null, 'text', 'once', 'fixture-race-key');
        DB::setDefaultConnection('pgsql');

        // Session two, the same key at the same moment: it must wait, not write.
        DB::connection('pgsql')->statement("SET lock_timeout = '300ms'");
        $waited = null;
        try {
            app(ComposeOutbound::class)->compose($conversation, 'agent', null, 'text', 'once', 'fixture-race-key');
        } catch (QueryException $e) {
            $waited = $e;
        }

        expect($waited)->not->toBeNull('the second request did not wait for the first — it wrote its own row')
            ->and($waited?->getCode())->toBe('55P03');

        // The key is held in the single-number advisory space, apart from the lane worker's.
        expect($platform->table('pg_locks')->where('locktype', 'advisory')->where('objsubid', 1)->count())
            ->toBeGreaterThanOrEqual(1, 'nothing holds the key while the first send is still open');

        $holder->commit();
        DB::connection('pgsql')->statement("SET lock_timeout = '5s'");
        $again = app(ComposeOutbound::class)->compose($conversation, 'agent', null, 'text', 'once', 'fixture-race-key');

        expect($again->identifier())->toBe($first->identifier())
            ->and($platform->table('messages')->where('tenant_id', $tenantId)->where('client_idempotency_key', 'fixture-race-key')->count())->toBe(1)
            ->and($platform->table('outbox')->where('tenant_id', $tenantId)->where('name', 'message.queued')->count())->toBe(1);
    } finally {
        idempotencyRaceCleanup($tenantId);
    }
});

it('two sessions saving a note under ONE key: the second WAITS while the first holds the key — never a second note (Doc 07 FR-29)', function (): void {
    [$tenantId, $conversation, $holder] = idempotencyRaceScene();
    $platform = DB::connection('pgsql_platform');

    try {
        $author = User::factory()->create(['tenant_id' => $tenantId]);
        commitFixtures();

        // Session one holds the key (a note save that has not committed yet).
        $holder->beginTransaction();
        DB::setDefaultConnection('pgsql_holder');
        app(MessageRepository::class)->lockIdempotencyKey($conversation, 'fixture-note-race');
        DB::setDefaultConnection('pgsql');

        DB::connection('pgsql')->statement("SET lock_timeout = '300ms'");
        $waited = null;
        try {
            app(NotesWriter::class)->addNoteOnce($conversation, $author, 'internal', 'fixture-note-race');
        } catch (QueryException $e) {
            $waited = $e;
        }

        expect($waited)->not->toBeNull('the second note save did not wait for the first')
            ->and($waited?->getCode())->toBe('55P03')
            ->and($platform->table('messages')->where('tenant_id', $tenantId)->where('kind', 'note')->count())->toBe(0);

        $holder->rollBack();
        DB::connection('pgsql')->statement("SET lock_timeout = '5s'");
        bindTenant($tenantId);
        $one = app(NotesWriter::class)->addNoteOnce($conversation, $author, 'internal', 'fixture-note-race');
        $two = app(NotesWriter::class)->addNoteOnce($conversation, $author, 'internal', 'fixture-note-race');

        expect($one->created)->toBeTrue()
            ->and($two->created)->toBeFalse()
            ->and($two->note->identifier())->toBe($one->note->identifier())
            ->and($platform->table('messages')->where('tenant_id', $tenantId)->where('kind', 'note')->count())->toBe(1);
    } finally {
        idempotencyRaceCleanup($tenantId);
    }
});
