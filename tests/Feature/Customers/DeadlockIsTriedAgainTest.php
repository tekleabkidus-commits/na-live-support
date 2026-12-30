<?php

declare(strict_types=1);

use App\Domain\Customers\Identity\UnlinkIdentity;
use App\Domain\Customers\Merge\CustomerMerge;
use App\Domain\Customers\Merge\MergeNotDone;
use App\Domain\Customers\Merge\UnmergeCustomer;
use App\Domain\Customers\Rg\RgFlagService;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Uid\UuidV7;

/*
| Doc 08 FR-13 to FR-15 (ADR 0044) — PostgreSQL ends one of two transactions that wait for each other. The
| flag, its clear, the undo of a merge and an unlink are tried again, three times in all, and write everything once.
*/

/** @return array<string, int> what the act has written, by name */
function writtenFor(string $tenantId, string $event): array
{
    return [
        'events' => DB::table('outbox')->where('tenant_id', $tenantId)->where('name', $event)->count(),
        'audit' => DB::connection('pgsql_platform')->table('audit_log')->where('tenant_id', $tenantId)->where('action_key', $event)->count(),
    ];
}

it('the act is done once, also when the database ended it two times before', function (string $act, int $deadlocks): void {
    legacyIdentityShapeEnforce();
    $tenantId = createTenant()->identifier();
    [$a, $b] = [enforcedCustomer($tenantId, '2026-05-01 10:00:00+00'), enforcedCustomer($tenantId, '2026-06-01 10:00:00+00')];
    $actor = User::factory()->create()->identifier();
    DB::table('customer_identities')->insert([
        'id' => $identity = (string) new UuidV7, 'tenant_id' => $tenantId, 'customer_id' => $a, 'channel' => 'telegram', 'external_user_id' => 'user-a',
        'type' => 'telegram', 'value' => 'user-a', 'source' => 'channel_auto', 'metadata' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);
    commitFixtures();
    try {
        $rg = app(RgFlagService::class);
        $flagged = fn (string $id): bool => (bool) DB::table('customers')->where('id', $id)->value('rg_flag');
        [$event, $run, $done] = match ($act) {
            'set' => ['customer.rg_flag.set', fn () => $rg->set($a, 'fixture: asked for a limit', 'staff', $actor), fn (): bool => $flagged($a)],
            'clear' => ['customer.rg_flag.cleared', fn () => $rg->clear($a, 'fixture: a mistake', $actor), fn (): bool => ! $flagged($a)],
            'unlink' => ['customer.identity.unlinked', fn () => app(UnlinkIdentity::class)->unlink($identity, 'fixture: a shared account', $actor),
                fn (): bool => DB::table('customer_identities')->where('id', $identity)->value('customer_id') !== $a],
            'undo' => ['customer.unmerged', null, fn (): bool => DB::table('customers')->where('id', $b)->value('merged_into_id') === null],
        };
        if ($act === 'clear') {
            $rg->set($a, 'fixture: asked for a limit', 'staff', $actor);
        }
        if ($act === 'undo') {
            $snapshot = app(CustomerMerge::class)->execute($a, $b, [], 'fixture: same player', $actor);
            $run = fn () => app(UnmergeCustomer::class)->undo($snapshot, 'fixture: two people', $actor);
        }

        deadlocksAt('insert into "audit_log"', $deadlocks); // the last thing each of them writes

        if ($deadlocks < 3) {
            $run();
            expect($done())->toBeTrue()->and(writtenFor($tenantId, $event))->toBe(['events' => 1, 'audit' => 1]);
        } else {
            $error = null;
            try {
                $run();
            } catch (QueryException|MergeNotDone $e) {
                $error = $e instanceof MergeNotDone ? $e->getPrevious() : $e; // the page gets a sentence, the log the cause
            }
            expect($error?->getMessage())->toContain('deadlock detected');
            expect($done())->toBeFalse()->and(writtenFor($tenantId, $event))->toBe(['events' => 0, 'audit' => 0]);
        }
    } finally {
        cleanupTenants([$tenantId]);
    }
})->with(['set', 'clear', 'undo', 'unlink'])->with([2, 3]);

it('ADR 0044: a clear holds the profiles it writes before its first write, the same as an undo: no merged one is taken later', function (): void {
    legacyIdentityShapeEnforce();
    $tenantId = createTenant()->identifier();
    // The merged profile is the older one: an undo locks it first, and the survivor after it.
    [$merged, $survivor] = [enforcedCustomer($tenantId, '2026-05-01 10:00:00+00'), enforcedCustomer($tenantId, '2026-06-01 10:00:00+00')];
    $actor = User::factory()->create()->identifier();
    app(RgFlagService::class)->set($merged, 'fixture: asked for a limit', 'staff', $actor);
    app(CustomerMerge::class)->execute($survivor, $merged, [], 'fixture: same player', $actor);
    commitFixtures();
    try {
        expect($merged < $survivor)->toBeTrue();
        $free = null;
        DB::connection()->beforeExecuting(function (string $sql) use (&$free, $merged): void {
            if ($free === null && str_contains($sql, 'INSERT INTO rg_flag_history')) {
                $free = DB::connection('pgsql_platform')
                    ->select('SELECT id FROM customers WHERE id = ? FOR NO KEY UPDATE SKIP LOCKED', [$merged]) !== [];
            }
        });

        expect(app(RgFlagService::class)->clear($survivor, 'fixture: reviewed, no risk', $actor))->not->toBeNull()
            ->and($free)->toBeFalse()
            ->and(DB::table('customers')->whereIn('id', [$merged, $survivor])->where('rg_flag', true)->count())->toBe(0);
    } finally {
        cleanupTenants([$tenantId]);
    }
});
