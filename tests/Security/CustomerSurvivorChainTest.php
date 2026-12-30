<?php

declare(strict_types=1);

use App\Domain\Customers\Access\ScopedCustomer;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/*
|--------------------------------------------------------------------------
| Doc 08 BR-05, Doc 03 FR-03 — which profile answers for a merged one
|--------------------------------------------------------------------------
| The customer doors and the lists ask one SQL rule: follow the merges, at most five steps, and look
| at the tickets of the profile that is reached. A chain that is longer, goes round in a circle or
| ends at a profile that cannot be read shows nothing to a viewer below scope All.
*/

/** $merges profiles merged one into the next; the last one has the viewer's ticket. @return list<string> the first is the oldest profile */
function survivorChain(string $tenantId, User $viewer, int $merges): array
{
    $ids = [];
    for ($i = 0; $i <= $merges; $i++) {
        $ids[] = enforcedCustomer($tenantId, '2026-06-01 10:00:00+00');
    }
    inboxTicketRow($tenantId, anotherConversation($tenantId, 'chain', $ids[$merges]), 'open', ['assignee_id' => $viewer->identifier()]);
    foreach (array_slice($ids, 0, -1) as $i => $id) {
        DB::table('customers')->where('id', $id)->update(['merged_into_id' => $ids[$i + 1]]);
    }

    return $ids;
}

/** The answer of the doors. The list condition must give the same one. */
function survivorSeen(User $viewer, string $customerId): bool
{
    $door = app(ScopedCustomer::class)->visible($viewer, $customerId);
    $condition = app(ScopedCustomer::class)->condition($viewer, 'listed.id');
    $list = DB::select("SELECT listed.id FROM customers listed WHERE listed.id = ? AND {$condition['sql']}", [$customerId, ...$condition['bindings']]);
    expect($list !== [])->toBe($door, 'the list and the door disagree');

    return $door;
}

it('five merges are followed, six are not', function (int $merges, bool $seen) {
    $tenant = createTenant();
    $viewer = customersScopedActor('Own', 'Survivor Chain Own');
    [$first] = survivorChain($tenant->identifier(), $viewer, $merges);

    expect(survivorSeen($viewer, $first))->toBe($seen)
        ->and(survivorSeen(customersScopedActor('All', 'Survivor Chain All'), $first))->toBeTrue();
})->with([[0, true], [1, true], [3, true], [5, true], [6, false]]);

it('two profiles merged into each other give an answer and do not hang', function () {
    $tenant = createTenant();
    $viewer = customersScopedActor('Own', 'Survivor Chain Own');
    [$first, $second] = survivorChain($tenant->identifier(), $viewer, 1);
    DB::table('customers')->where('id', $second)->update(['merged_into_id' => $first]);

    // Five steps from the first profile end at the second one, which has the ticket; from the second at the first.
    expect(survivorSeen($viewer, $first))->toBeTrue()->and(survivorSeen($viewer, $second))->toBeFalse();
});

it('a profile merged into one that cannot be read shows nothing below scope All, also with an own ticket', function () {
    $other = createTenant();
    $foreign = enforcedCustomer($other->identifier(), '2026-06-01 10:00:00+00');
    $tenant = createTenant();
    bindTenant($tenant);
    $viewer = customersScopedActor('Own', 'Survivor Chain Own');
    [$first] = survivorChain($tenant->identifier(), $viewer, 0);
    expect(survivorSeen($viewer, $first))->toBeTrue();
    DB::table('customers')->where('id', $first)->update(['merged_into_id' => $foreign]);

    expect(Customer::query()->whereKey($foreign)->exists())->toBeFalse()->and(survivorSeen($viewer, $first))->toBeFalse();
});
