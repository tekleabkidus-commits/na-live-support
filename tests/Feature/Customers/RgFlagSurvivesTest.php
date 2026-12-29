<?php

declare(strict_types=1);

use App\Domain\Customers\Identity\UnlinkIdentity;
use App\Domain\Customers\Merge\CustomerMerge;
use App\Domain\Customers\Merge\UnmergeCustomer;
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
    // What others read is written the way the database writes it.
    $event = json_decode((string) DB::table('outbox')->where('name', 'customer.merged')->sole()->payload, true);
    expect([$event['survivor_id'], $event['merged_id']])->toBe([$survivor, $merged]);
});

it('merge: a flag that is set on the merged profile afterwards lands on the survivor', function (): void {
    [$survivor, $merged, $actor] = rgPair();
    rgMerge($survivor, $merged, $actor);

    rgSet($merged);

    expect(rgIsSet($survivor))->toBeTrue()
        ->and(DB::table('rg_flag_history')->where('customer_id', $survivor)->count())->toBe(1);
});

it('undo: a flag that waits for the undo to end lands on the profile it was meant for', function (): void {
    [$survivor, $merged, $actor] = rgPair();
    $snapshot = rgMerge($survivor, $merged, $actor);
    $undone = false;
    DB::connection()->beforeExecuting(function (string $sql) use ($snapshot, $actor, &$undone): void {
        if (! $undone && str_contains($sql, 'for no key update')) { // the wait for the survivor's row
            $undone = true;
            rgUndo($snapshot, $actor);
        }
    });

    rgSet($merged);

    expect($undone)->toBeTrue()
        ->and(rgIsSet($merged))->toBeTrue('the restored profile did not get its flag')
        ->and(rgIsSet($survivor))->toBeFalse();
});

it('merge: a clear through the old id of the merged profile is a clear for the person, and an undo brings nothing back', function (): void {
    [$survivor, $merged, $actor] = rgPair();
    rgSet($merged);
    $snapshot = rgMerge($survivor, $merged, $actor);

    expect(app(RgFlagService::class)->clear($merged, 'fixture: talked to the player', $actor))->not->toBeNull()
        ->and(rgIsSet($survivor))->toBeFalse('the surviving profile is still flagged')
        ->and(rgIsSet($merged))->toBeFalse();

    rgUndo($snapshot, $actor);
    expect(rgIsSet($survivor))->toBeFalse()->and(rgIsSet($merged))->toBeFalse();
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

function rgUndo(string $snapshotId, string $actor): void
{
    app(UnmergeCustomer::class)->undo($snapshotId, 'fixture: two people after all', $actor);
}

it('undo: a flag from before the merge is on the restored profile again, and the survivor keeps the one it got', function (): void {
    [$survivor, $merged, $actor] = rgPair();
    rgSet($merged);

    rgUndo(rgMerge($survivor, $merged, $actor), $actor);

    expect(rgIsSet($merged))->toBeTrue()->and(rgIsSet($survivor))->toBeTrue();
});

it('undo: a flag the survivor has at that moment goes to the restored profile too, whether it is older or newer than the merge', function (string $when): void {
    [$survivor, $merged, $actor] = rgPair();
    if ($when === 'before the merge') {
        rgSet($survivor);
    }
    $snapshot = rgMerge($survivor, $merged, $actor);
    if ($when === 'after the merge') {
        rgSet($survivor);
    }

    rgUndo($snapshot, $actor);

    expect(rgIsSet($survivor))->toBeTrue()
        ->and(rgIsSet($merged))->toBeTrue('the restored profile has no flag');
})->with(['before the merge', 'after the merge']);

it('undo: a flag that was cleared after the merge does not come back on either profile, and the history says who cleared it', function (string $flagged): void {
    [$survivor, $merged, $actor] = rgPair();
    rgSet($flagged === 'survivor' ? $survivor : $merged);
    $snapshot = rgMerge($survivor, $merged, $actor);
    $reviewer = User::factory()->create()->identifier();
    $clear = app(RgFlagService::class)->clear($survivor, 'fixture: reviewed, no risk', $reviewer);

    rgUndo($snapshot, $actor);

    expect(rgIsSet($survivor))->toBeFalse()->and(rgIsSet($merged))->toBeFalse('the cleared flag came back');

    if ($flagged === 'merged') {
        $last = DB::table('rg_flag_history')->where('customer_id', $merged)->orderByDesc('created_at')->first();
        expect($last->action)->toBe('cleared')
            ->and($last->actor_id)->toBe($reviewer)
            ->and($last->reason)->toBe('fixture: reviewed, no risk')
            ->and(json_decode((string) $last->excerpt_ref, true))->toEqual(['via' => 'merge', 'from_customer_id' => $survivor, 'from_history_id' => $clear])
            ->and(DB::table('audit_log')->where('action_key', 'customer.rg_flag.cleared')->where('entity_id', $merged)->value('actor_id'))->toBe($reviewer);
    }
})->with(['survivor', 'merged']);

it('undo: a flag that was cleared and then set again after the merge is on both profiles', function (): void {
    [$survivor, $merged, $actor] = rgPair();
    rgSet($merged);
    $snapshot = rgMerge($survivor, $merged, $actor);
    app(RgFlagService::class)->clear($survivor, 'fixture: reviewed, no risk', $actor);
    rgSet($survivor, 'fixture: new signs');

    rgUndo($snapshot, $actor);

    expect(rgIsSet($survivor))->toBeTrue()->and(rgIsSet($merged))->toBeTrue();
});

it('a merge that was cut off in the middle links nothing: the histories stay apart and a clear stays on its own profile', function (): void {
    [$survivor, $merged, $actor] = rgPair();
    rgSet($survivor);
    rgSet($merged);
    $snapshot = rgMerge($survivor, $merged, $actor);
    // What a killed process leaves: the snapshot is open, the merged profile is not a tombstone.
    DB::table('customers')->where('id', $merged)->update(['merged_into_id' => null]);

    app(RgFlagService::class)->clear($survivor, 'fixture: reviewed, no risk', $actor);
    expect(app(RgFlagRepository::class)->history($survivor))->toHaveCount(2);
    rgUndo($snapshot, $actor);

    expect(rgIsSet($survivor))->toBeFalse()->and(rgIsSet($merged))->toBeTrue();
});

it('undo: a clear from BEFORE the merge takes nothing away from the restored profile', function (): void {
    [$survivor, $merged, $actor] = rgPair();
    rgSet($survivor);
    app(RgFlagService::class)->clear($survivor, 'fixture: reviewed, no risk', $actor);
    rgSet($merged);
    $snapshot = rgMerge($survivor, $merged, $actor);
    // A merge from before this rule: the survivor never got the flag.
    DB::table('customers')->where('id', $survivor)->update(['rg_flag' => false]);

    rgUndo($snapshot, $actor);

    expect(rgIsSet($merged))->toBeTrue();
});

it('undo of a chain: a clear on the outermost survivor reaches every restored profile', function (): void {
    [$middle, $inner, $actor] = rgPair();
    $outer = enforcedCustomer((string) DB::table('customers')->where('id', $middle)->value('tenant_id'), '2026-04-01 10:00:00+00');
    rgSet($inner);
    $first = rgMerge($middle, $inner, $actor);
    $second = rgMerge($outer, $middle, $actor);
    expect(rgIsSet($outer))->toBeTrue()
        ->and(app(RgFlagRepository::class)->history($outer))->toHaveCount(3);
    app(RgFlagService::class)->clear($outer, 'fixture: reviewed, no risk', $actor);

    rgUndo($second, $actor);
    rgUndo($first, $actor);

    expect(rgIsSet($outer))->toBeFalse()->and(rgIsSet($middle))->toBeFalse()->and(rgIsSet($inner))->toBeFalse();
});

it('undo: when it fails, nothing is undone — so it can be tried again and the flag is not lost', function (): void {
    [$survivor, $merged, $actor] = rgPair();
    $snapshot = rgMerge($survivor, $merged, $actor);
    rgSet($survivor);

    expect(fn () => rgUndo($snapshot, 'not-a-person-id'))->toThrow(Illuminate\Database\QueryException::class);
    expect(DB::table('customer_merge_snapshots')->where('id', $snapshot)->value('undone_at'))->toBeNull();

    rgUndo($snapshot, $actor);
    expect(rgIsSet($merged))->toBeTrue();
});

/**
 * Every answer a person gets on the way through merge, undo and unlink; ids and times made equal.
 *
 * @param  'none'|'survivor'|'merged'  $flagged
 * @return array<string, array{status: int, body: string}>
 */
function rgAnswers(string $flagged): array
{
    $tenant = createTenant();
    activateTenant($tenant);
    $tenantId = $tenant->identifier();
    $survivor = enforcedCustomer($tenantId, '2026-05-01 10:00:00+00');
    $merged = enforcedCustomer($tenantId, '2026-06-01 10:00:00+00');
    DB::table('customers')->where('id', $survivor)->update(['display_name' => 'Fixture One']);
    DB::table('customers')->where('id', $merged)->update(['display_name' => 'Fixture Two']);
    $identity = rgIdentity($merged);
    match ($flagged) {
        'survivor' => rgSet($survivor),
        'merged' => rgSet($merged),
        'none' => null,
    };
    $viewer = grantPermissions(User::factory()->create(), ['customers.view', 'customers.merge', 'customers.identity.unlink'], 'Fixture Merger');

    $base = 'https://localhost/api/staff/customers/';
    $answers = [];
    $ask = function (string $name, string $method, string $path, array $body = []) use (&$answers, $viewer, $base, $tenant): array {
        $response = test()->actingAs($viewer, 'staff')->json($method, $base.$path, $body);
        bindTenant($tenant);
        $text = (string) preg_replace(['/[0-9a-f]{8}-[0-9a-f-]{27}/', '/\d{4}-\d\d-\d\d[ T][\d:.]+(\+\d\d(:?\d\d)?|Z)?/'], ['<id>', '<time>'], (string) $response->getContent());
        $answers[$name] = ['status' => $response->getStatusCode(), 'body' => $text];

        return (array) $response->json();
    };

    $ask('merge preview', 'POST', $survivor.'/merge-preview', ['merged_id' => $merged]);
    $snapshot = $ask('merge', 'POST', $survivor.'/merge', ['merged_id' => $merged, 'reason' => 'fixture: same player', 'confirm' => 'MERGE'])['snapshot_id'];
    $ask('undo preview', 'GET', $survivor.'/unmerge/'.$snapshot);
    $ask('undo', 'POST', $survivor.'/unmerge/'.$snapshot, ['reason' => 'fixture: two people']);
    $ask('unlink preview', 'GET', $merged.'/identities/'.$identity.'/unlink-preview');
    $ask('unlink', 'POST', $merged.'/identities/'.$identity.'/unlink', ['reason' => 'fixture: shared account', 'confirm' => 'UNLINK']);

    return $answers;
}

it('BR-03: without customers.rg_flag.view every answer of merge, undo and unlink is the same with and without a flag', function (): void {
    $plain = rgAnswers('none');
    expect(array_column($plain, 'status'))->toBe([200, 201, 200, 200, 200, 200]);

    foreach (['survivor', 'merged'] as $flagged) {
        $answers = rgAnswers($flagged);
        expect($answers)->toBe($plain);
        expect(implode(' ', array_column($answers, 'body')))->not->toContain('rg_');
    }
});
