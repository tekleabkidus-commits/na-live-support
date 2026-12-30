<?php

declare(strict_types=1);

use App\Domain\Customers\Merge\CustomerMerge;
use App\Domain\Customers\Merge\UnmergeCustomer;
use App\Domain\Customers\Rg\RgFlagService;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Doc 08 FR-13 to FR-15 (ADR 0044) — PostgreSQL ends one of two transactions that wait for each other. The
| flag, its clear and the undo of a merge are tried again, three times in all, and write everything once.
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
    commitFixtures();
    try {
        $rg = app(RgFlagService::class);
        $flagged = fn (string $id): bool => (bool) DB::table('customers')->where('id', $id)->value('rg_flag');
        [$event, $run, $done] = match ($act) {
            'set' => ['customer.rg_flag.set', fn () => $rg->set($a, 'fixture: asked for a limit', 'staff', $actor), fn (): bool => $flagged($a)],
            'clear' => ['customer.rg_flag.cleared', fn () => $rg->clear($a, 'fixture: a mistake', $actor), fn (): bool => ! $flagged($a)],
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
            expect($run)->toThrow(QueryException::class, 'deadlock');
            expect($done())->toBeFalse()->and(writtenFor($tenantId, $event))->toBe(['events' => 0, 'audit' => 0]);
        }
    } finally {
        cleanupTenants([$tenantId]);
    }
})->with(['set', 'clear', 'undo'])->with([2, 3]);
