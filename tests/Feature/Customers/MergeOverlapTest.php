<?php

declare(strict_types=1);

use App\Domain\Customers\Merge\CustomerMerge;
use App\Domain\Customers\Merge\MergeLock;
use App\Domain\Customers\Merge\UnmergeCustomer;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/*
|--------------------------------------------------------------------------
| Doc 08 FR-10/FR-11/FR-13/EC-04 — one merge, undo or unlink at a time for a profile
|--------------------------------------------------------------------------
|
| The second request runs on a second database connection, as it does in real life. It cannot see this
| test's rows (they are not committed), and does not need to: the lock is asked for before anything is read.
*/

beforeEach(function (): void {
    legacyIdentityShapeEnforce();
    config(['database.connections.pgsql_second' => config('database.connections.pgsql')]);
});

afterEach(function (): void {
    DB::purge('pgsql_second');
});

/** @return array{a: string, b: string, c: string, actor: string} three profiles with one conversation each */
function overlapScene(): array
{
    $tenantId = createTenant()->identifier();
    $ids = [];
    foreach (['a', 'b', 'c'] as $name) {
        $ids[$name] = enforcedCustomer($tenantId, '2026-05-01 10:00:00+00');
        anchoredConversation($tenantId, $ids[$name], 'chat-'.$name);
    }

    return $ids + ['actor' => User::factory()->create()->identifier()];
}

/** What another person's request does at this moment. Returns the refusal, or null when it went through. */
function secondRequest(callable $work): ?string
{
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_second');
    try {
        $work();

        return null;
    } catch (InvalidArgumentException $e) {
        return $e->getMessage();
    } finally {
        DB::setDefaultConnection($default);
    }
}

function mergedInto(string $id): ?string
{
    return DB::table('customers')->where('id', $id)->value('merged_into_id');
}

it('a profile is never merged into itself, however its id is written', function (): void {
    ['a' => $a, 'actor' => $actor] = overlapScene();

    expect(fn () => app(CustomerMerge::class)->execute($a, strtoupper($a), [], 'fixture: itself', $actor))
        ->toThrow(InvalidArgumentException::class, 'itself');

    expect(mergedInto($a))->toBeNull()
        ->and(DB::table('customer_merge_snapshots')->count())->toBe(0);
});

it('while a merge runs, a second one with either profile is refused, and the first one ends as if nothing happened', function (string $survivor, string $merged): void {
    $s = overlapScene();
    $refusal = null;

    app(CustomerMerge::class)->execute($s['a'], $s['b'], [], 'fixture: first', $s['actor'], function (string $chunk) use ($s, $survivor, $merged, &$refusal): void {
        if ($chunk === 'conversations') {
            $refusal = secondRequest(fn () => app(CustomerMerge::class)->execute(strtoupper($s[$survivor]), $s[$merged], [], 'fixture: second', $s['actor']));
        }
    });

    expect($refusal)->toBe(__('customers.merge.running'))
        ->and(mergedInto($s['b']))->toBe($s['a'])
        ->and(mergedInto($s['a']))->toBeNull()
        ->and(mergedInto($s['c']))->toBeNull()
        ->and(DB::table('conversations')->where('customer_id', $s['a'])->count())->toBe(2)
        ->and(DB::table('customer_merge_snapshots')->count())->toBe(1);
})->with([
    'the same again' => ['a', 'b'],
    'the opposite direction' => ['b', 'a'],
    'the merged profile into a third one' => ['c', 'b'],
    'the survivor into a third one' => ['c', 'a'],
    'a third one into the survivor' => ['a', 'c'],
]);

it('while somebody else merges one of the two profiles, a merge cannot be undone — and afterwards it can', function (string $busy): void {
    $s = overlapScene();
    $snapshot = app(CustomerMerge::class)->execute($s['a'], $s['b'], [], 'fixture: first', $s['actor']);
    $undo = fn () => app(UnmergeCustomer::class)->undo($snapshot, 'fixture: undo', $s['actor']);

    $refusal = secondRequest(fn () => app(MergeLock::class)->hold([$s[$busy]], function () use ($undo): void {
        DB::setDefaultConnection('pgsql');
        try {
            $undo();
        } finally {
            DB::setDefaultConnection('pgsql_second');
        }
    }));
    expect($refusal)->toBe(__('customers.merge.running'))->and(mergedInto($s['b']))->toBe($s['a']);

    $undo();
    expect(mergedInto($s['b']))->toBeNull();
})->with(['a', 'b']);

it('while somebody else merges a profile, its identity cannot be unlinked: the page gets the same sentence, nothing moves, and afterwards it works', function (): void {
    $s = overlapScene();
    $tenant = App\Models\Tenant::query()->findOrFail(DB::table('customers')->where('id', $s['a'])->value('tenant_id'));
    activateTenant($tenant);
    $actor = ticketActor(['customers.identity.unlink']);
    $identity = (string) new Symfony\Component\Uid\UuidV7;
    DB::table('customer_identities')->insert([
        'id' => $identity, 'tenant_id' => $actor->tenant_id, 'customer_id' => $s['a'], 'channel' => 'telegram', 'external_user_id' => 'chat-a',
        'type' => 'telegram', 'value' => 'chat-a', 'source' => 'channel_auto', 'metadata' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $unlink = fn () => $this->actingAs($actor, 'staff')->postJson('https://localhost/api/staff/customers/'.$s['a'].'/identities/'.$identity.'/unlink', ['reason' => 'fixture: shared account', 'confirm' => 'UNLINK']);

    $answer = null;
    secondRequest(function () use ($s, $unlink, &$answer): void {
        app(MergeLock::class)->hold([$s['a']], function () use ($unlink, &$answer): void {
            DB::setDefaultConnection('pgsql');
            try {
                $answer = $unlink();
            } finally {
                DB::setDefaultConnection('pgsql_second');
            }
        });
    });
    $answer->assertStatus(422)->assertJsonPath('detail', __('customers.merge.running'));

    bindTenant($tenant);
    $unlink()->assertOk()->assertJsonPath('moved_conversations', 1);
});

it('an identity that a merge moved just before the unlink got its turn is not unlinked from the wrong profile', function (): void {
    $s = overlapScene();
    $identity = (string) new Symfony\Component\Uid\UuidV7;
    DB::table('customer_identities')->insert([
        'id' => $identity, 'tenant_id' => DB::table('customers')->where('id', $s['a'])->value('tenant_id'), 'customer_id' => $s['a'], 'channel' => 'telegram', 'external_user_id' => 'chat-a',
        'type' => 'telegram', 'value' => 'chat-a', 'source' => 'channel_auto', 'metadata' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $moved = false;
    DB::connection()->beforeExecuting(function (string $sql) use ($s, $identity, &$moved): void {
        if (! $moved && str_contains($sql, 'pg_try_advisory_lock')) {
            $moved = true;
            DB::table('customer_identities')->where('id', $identity)->update(['customer_id' => $s['b']]);
        }
    });

    expect(fn () => app(App\Domain\Customers\Identity\UnlinkIdentity::class)->unlink($identity, 'fixture: shared account', $s['actor']))
        ->toThrow(App\Domain\Customers\Merge\MergeRunning::class);
    expect($moved)->toBeTrue()
        ->and(DB::table('customer_identities')->where('id', $identity)->value('customer_id'))->toBe($s['b']);
});

it('when the work breaks its own transaction, its error is the one that is shown', function (): void {
    ['a' => $a] = overlapScene();

    expect(fn () => app(MergeLock::class)->hold([$a], fn () => DB::select('SELECT 1/0')))
        ->toThrow(Illuminate\Database\QueryException::class, 'division by zero');
});

it('a merge that failed, was refused or has ended holds nothing any more', function (): void {
    $s = overlapScene();
    $free = fn (): ?string => secondRequest(fn () => app(MergeLock::class)->hold([$s['a'], $s['b'], $s['c']], fn () => null));
    $merge = fn (string $survivor, string $merged, ?callable $onChunk = null) => app(CustomerMerge::class)->execute($s[$survivor], $s[$merged], [], 'fixture', $s['actor'], $onChunk);

    expect(fn () => $merge('a', 'b', fn () => throw new RuntimeException('chaos')))->toThrow(RuntimeException::class, 'chaos');
    expect($free())->toBeNull();

    // Refused at its second profile: the first one is given back.
    $refused = secondRequest(fn () => app(MergeLock::class)->hold([$s['b']], function () use ($merge): void {
        DB::setDefaultConnection('pgsql');
        try {
            $merge('a', 'b');
        } finally {
            DB::setDefaultConnection('pgsql_second');
        }
    }));
    expect($refused)->toBe(__('customers.merge.running'))->and($free())->toBeNull();

    $merge('a', 'b');
    expect($free())->toBeNull();
});
