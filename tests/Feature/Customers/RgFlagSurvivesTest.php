<?php

declare(strict_types=1);

use App\Domain\Customers\Identity\UnlinkIdentity;
use App\Domain\Customers\Merge\CustomerMerge;
use App\Domain\Customers\Rg\RgFlagRepository;
use App\Domain\Customers\Rg\RgFlagService;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Uid\UuidV7;

/*
|--------------------------------------------------------------------------
| Doc 08 FR-14/FR-15 with FR-10..FR-13 — the RG flag stays with the person
|--------------------------------------------------------------------------
|
| Ruling 2026-12-29 (docs/ANSWERS-FROM-DOC-AUTHOR.md): only the clear action of a person with the
| permission takes a flag away. A merge, an unlink and the undo of a merge carry it along, and whoever
| does one of them without customers.rg_flag.view learns nothing about it (BR-03).
*/

beforeEach(function (): void {
    legacyIdentityShapeEnforce();
});

/** @return array{0: string, 1: string, 2: string} [survivor, merged, who merges] */
function rgPair(): array
{
    $tenantId = createTenant()->identifier();

    return [
        enforcedCustomer($tenantId, '2026-05-01 10:00:00+00'),
        enforcedCustomer($tenantId, '2026-06-01 10:00:00+00'),
        User::factory()->create()->identifier(),
    ];
}

function rgSet(string $customerId, string $reason = 'fixture: chasing losses'): string
{
    return app(RgFlagService::class)->set($customerId, $reason, 'staff', User::factory()->create()->identifier());
}

function rgIsSet(string $customerId): bool
{
    return (bool) DB::table('customers')->where('id', $customerId)->value('rg_flag');
}

function rgMerge(string $survivor, string $merged, string $actor, ?callable $onChunk = null): string
{
    return app(CustomerMerge::class)->execute($survivor, $merged, [], 'fixture: same player', $actor, $onChunk);
}

it('merge: a flag on the merged profile goes to the survivor, with a history row, the event and an audit entry', function (): void {
    [$survivor, $merged, $actor] = rgPair();
    $original = rgSet($merged, 'fixture: asked for a limit');

    rgMerge($survivor, $merged, $actor);

    expect(rgIsSet($survivor))->toBeTrue('the surviving profile lost the flag')
        ->and(rgIsSet($merged))->toBeTrue();

    $row = DB::table('rg_flag_history')->where('customer_id', $survivor)->sole();
    expect($row->action)->toBe('set')
        ->and($row->reason)->toBe('fixture: asked for a limit')
        ->and($row->actor_id)->toBe($actor)
        ->and(json_decode((string) $row->excerpt_ref, true))->toEqual(['via' => 'merge', 'from_customer_id' => $merged, 'from_history_id' => $original]);

    // The event is what stops waiting SMS and routes new tickets to the RG queue (FR-15).
    $events = DB::table('outbox')->where('name', 'customer.rg_flag.set')->pluck('payload')->map(fn ($p) => json_decode((string) $p, true)['customer_id'] ?? null);
    expect($events->all())->toContain($survivor)
        ->and(DB::table('audit_log')->where('action_key', 'customer.rg_flag.set')->where('entity_id', $survivor)->count())->toBe(1);

    // Whoever reviews the survivor sees both rows.
    expect(array_column(app(RgFlagRepository::class)->history($survivor), 'id'))->toBe([$original, $row->id]);
});

it('merge: a flag set by the assistant is carried too', function (): void {
    [$survivor, $merged, $actor] = rgPair();
    app(RgFlagService::class)->set($merged, 'fixture: detected', 'ai', null, ['message_id' => 'fixture-m1']);

    rgMerge($survivor, $merged, $actor);

    expect(rgIsSet($survivor))->toBeTrue();
});

it('merge: a flag that is set while the merge runs is carried as well', function (): void {
    [$survivor, $merged, $actor] = rgPair();

    rgMerge($survivor, $merged, $actor, function (string $chunk) use ($merged): void {
        if ($chunk === 'tickets') {
            rgSet($merged);
        }
    });

    expect(rgIsSet($survivor))->toBeTrue();
});

it('merge: the survivor keeps its own flag, both flags stay in the history, and two profiles without a flag stay without', function (): void {
    [$survivor, $merged, $actor] = rgPair();
    $own = rgSet($survivor, 'fixture: own reason');
    $before = DB::table('customers')->where('id', $survivor)->first(['rg_flag', 'rg_flag_set_by', 'rg_flag_set_at', 'rg_flag_reason']);
    $other = rgSet($merged, 'fixture: other reason');

    rgMerge($survivor, $merged, $actor);

    expect(DB::table('customers')->where('id', $survivor)->first(['rg_flag', 'rg_flag_set_by', 'rg_flag_set_at', 'rg_flag_reason']))->toEqual($before)
        ->and(array_column(app(RgFlagRepository::class)->history($survivor), 'id'))->toBe([$own, $other]);

    [$plainSurvivor, $plainMerged, $plainActor] = rgPair();
    rgMerge($plainSurvivor, $plainMerged, $plainActor);
    expect(rgIsSet($plainSurvivor))->toBeFalse()
        ->and(DB::table('rg_flag_history')->where('customer_id', $plainSurvivor)->count())->toBe(0);
});

it('merge: one that fails and is rolled back flags nobody new', function (): void {
    [$survivor, $merged, $actor] = rgPair();
    rgSet($merged);

    expect(fn () => rgMerge($survivor, $merged, $actor, fn (string $chunk) => $chunk === 'customer_identities' ? throw new RuntimeException('chaos') : null))
        ->toThrow(RuntimeException::class, 'chaos');

    expect(rgIsSet($survivor))->toBeFalse()->and(rgIsSet($merged))->toBeTrue();
});

it('merge: when it fails, a flag set on the survivor meanwhile is on both profiles, and an older one only on its own', function (string $when): void {
    [$survivor, $merged, $actor] = rgPair();
    if ($when === 'before') {
        rgSet($survivor);
    }

    expect(fn () => rgMerge($survivor, $merged, $actor, function (string $chunk) use ($survivor, $when): void {
        if ($chunk === 'conversations' && $when === 'meanwhile') {
            rgSet($survivor);
        }
        if ($chunk === 'customer_identities') {
            throw new RuntimeException('chaos');
        }
    }))->toThrow(RuntimeException::class, 'chaos');

    expect(rgIsSet($survivor))->toBeTrue()->and(rgIsSet($merged))->toBe($when === 'meanwhile');
})->with(['meanwhile', 'before']);

it('merge: ids in capital letters carry the flag too', function (): void {
    [$survivor, $merged, $actor] = rgPair();
    rgSet($merged);

    rgMerge(strtoupper($survivor), strtoupper($merged), $actor);

    expect(rgIsSet($survivor))->toBeTrue();
});

it('merge: a flag that is set on the merged profile afterwards lands on the survivor', function (): void {
    [$survivor, $merged, $actor] = rgPair();
    rgMerge($survivor, $merged, $actor);

    rgSet($merged);

    expect(rgIsSet($survivor))->toBeTrue()
        ->and(DB::table('rg_flag_history')->where('customer_id', $survivor)->count())->toBe(1);
});

it('a flag can still be set when two profiles were merged into each other', function (): void {
    [$one, $two] = rgPair();
    DB::table('customers')->where('id', $one)->update(['merged_into_id' => $two]);
    DB::table('customers')->where('id', $two)->update(['merged_into_id' => $one]);

    rgSet($one);

    expect(rgIsSet($one) || rgIsSet($two))->toBeTrue();
});

it('setting a flag through the old id never holds the merged profile while it waits for the survivor', function (): void {
    [$survivor, $merged, $actor] = rgPair();
    rgMerge($survivor, $merged, $actor);
    $locked = [];
    DB::listen(function ($query) use (&$locked): void {
        if (str_contains($query->sql, 'for no key update')) {
            $locked[] = $query->bindings[0];
        }
    });

    rgSet($merged);

    expect($locked)->toBe([$survivor]);
});

it('merge: a clear on the survivor also answers the assistant\'s flag on the merged profile in the precision figures (EC-06)', function (): void {
    [$survivor, $merged, $actor] = rgPair();
    app(RgFlagService::class)->set($merged, 'fixture: detected', 'ai', null, ['message_id' => 'fixture-m1']);
    rgMerge($survivor, $merged, $actor);

    app(RgFlagService::class)->clear($survivor, 'fixture: false positive', $actor);

    $queue = app(App\Domain\Ai\Rg\RgCalibration::class)->reviewQueue();
    expect($queue)->toHaveCount(1)
        ->and($queue[0]['cleared_at'])->not->toBeNull()
        ->and($queue[0]['clear_reason'])->toBe('fixture: false positive');
});

function rgIdentity(string $customerId): string
{
    $id = (string) new UuidV7;
    $value = 'tg-'.$id;
    DB::table('customer_identities')->insert([
        'id' => $id, 'tenant_id' => DB::table('customers')->where('id', $customerId)->value('tenant_id'), 'customer_id' => $customerId,
        'channel' => 'telegram', 'external_user_id' => $value, 'type' => 'telegram', 'value' => $value,
        'source' => 'channel_auto', 'metadata' => '{}', 'created_at' => now(), 'updated_at' => now(),
    ]);

    return $id;
}

it('unlink: the new profile has the flag of the profile the identity came from, and none when there was none', function (): void {
    [$flagged, $plain, $actor] = rgPair();
    $original = rgSet($flagged, 'fixture: asked for a limit');

    $moved = app(UnlinkIdentity::class)->unlink(rgIdentity($flagged), 'fixture: shared account', $actor);
    $other = app(UnlinkIdentity::class)->unlink(rgIdentity($plain), 'fixture: shared account', $actor);

    expect(rgIsSet($moved['new_customer_id']))->toBeTrue('the new profile lost the flag')
        ->and(rgIsSet($flagged))->toBeTrue()
        ->and(rgIsSet($other['new_customer_id']))->toBeFalse();

    $row = DB::table('rg_flag_history')->where('customer_id', $moved['new_customer_id'])->sole();
    expect($row->reason)->toBe('fixture: asked for a limit')
        ->and(json_decode((string) $row->excerpt_ref, true))->toEqual(['via' => 'unlink', 'from_customer_id' => $flagged, 'from_history_id' => $original])
        ->and(DB::table('audit_log')->where('action_key', 'customer.rg_flag.set')->where('entity_id', $moved['new_customer_id'])->count())->toBe(1);
});
