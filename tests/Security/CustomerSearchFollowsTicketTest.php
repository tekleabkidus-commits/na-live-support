<?php

declare(strict_types=1);

use App\Domain\Customers\Search\CustomerSearch;
use App\Domain\Customers\Search\CustomerSearchIndex;
use App\Domain\Org\Seeding\OrganizationSeeder;
use App\Models\User;
use App\Support\Rbac\Scopes\MembershipSource;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| Doc 08 SEC-02 / AC-07, Doc 03 FR-03 — a search hit is confirmed by the ticket rows of NOW
|--------------------------------------------------------------------------
| The search index is a copy and follows by event. These tests write the index, change the truth,
| and do NOT write the index again: the answer must follow the truth. It never says how many hits
| were taken out: there is no total, no page count, only a shorter list.
*/

/** @param list<string> $departments the departments every viewer of this test belongs to */
function searchMembership(array $departments): void
{
    app()->instance(MembershipSource::class, new class($departments) implements MembershipSource
    {
        /** @param list<string> $departments */
        public function __construct(private readonly array $departments) {}

        public function teamIdsFor(User $user): array
        {
            return [];
        }

        public function departmentIdsFor(User $user): array
        {
            return $this->departments;
        }

        public function teamReachDepartmentIdsFor(User $user): array
        {
            return $this->departments;
        }
    });
}

/** @param array<string, mixed> $ticket */
function searchableCustomer(string $tenantId, string $name, array $ticket): string
{
    $id = enforcedCustomer($tenantId, '2026-06-01 10:00:00+00');
    DB::table('customers')->where('id', $id)->update(['display_name' => $name]);
    inboxTicketRow($tenantId, anotherConversation($tenantId, 'follow-'.Str::random(8), $id), 'open', $ticket);
    indexCustomer($id);

    return $id;
}

/** @return list<string> the ids the index itself gives, in its order, with no filter */
function searchIndexIds(string $query): array
{
    $index = app(CustomerSearchIndex::class);

    return array_column($index->client()->index($index->customersIndexName())->rawSearch($query, ['limit' => 20])['hits'], 'id');
}

it('a ticket that moved away takes the customer out of the search at once, also when the index has not followed; the new holder finds the customer', function (string $level) {
    $tenant = createTenant();
    $tenantId = $tenant->identifier();
    app(OrganizationSeeder::class)->seed();
    $before = (string) DB::table('departments')->where('slug', 'payments')->value('id');
    $after = (string) DB::table('departments')->where('slug', 'deposits')->value('id');
    searchMembership([$before]);
    $old = customersScopedActor($level, 'Search Follows '.$level);
    $new = customersScopedActor('Own', 'Search Follows New');
    $moved = searchableCustomer($tenantId, 'Quokka Moved', ['assignee_id' => $old->identifier(), 'department_id' => $before]);
    $kept = searchableCustomer($tenantId, 'Quokka Kept', ['assignee_id' => $old->identifier(), 'department_id' => $before]);

    try {
        $search = app(CustomerSearch::class);
        expect(array_column($search->search('Quokka', $old)['hits'], 'id'))->toEqualCanonicalizing([$moved, $kept], 'precondition: both are found before the move');

        DB::table('tickets')->where('customer_id', $moved)->update(['assignee_id' => $new->identifier(), 'department_id' => $after]);

        expect(searchIndexIds('Quokka'))->toContain($moved);   // precondition: the index still has it
        expect($search->search('Quokka', $old)['degraded'])->toBeFalse()
            ->and(array_column($search->search('Quokka', $old)['hits'], 'id'))->toBe([$kept], 'the search still answers from the old copy');

        indexCustomer($moved);
        expect(array_column($search->search('Quokka', $new)['hits'], 'id'))->toBe([$moved]);
    } finally {
        dropCustomersSearchIndex();
    }
})->with(['Own', 'Team', 'Dept']);

it('the answer does not tell that a hit was taken out: it is the same answer as for a word that nobody has, with no total and no count', function () {
    $tenant = createTenant();
    $tenantId = $tenant->identifier();
    activateTenant($tenant);
    $old = customersScopedActor('Own', 'Search Follows Silent');
    $moved = searchableCustomer($tenantId, 'Quokka Moved', ['assignee_id' => $old->identifier()]);
    DB::table('tickets')->where('customer_id', $moved)->update(['assignee_id' => null]);
    $ask = static fn (string $q) => test()->actingAs($old, 'staff')->getJson('https://localhost/api/staff/customers/search?q='.$q)->assertOk();

    try {
        $takenOut = $ask('Quokka');
        expect($takenOut->json())->toBe(['degraded' => false, 'hits' => []])
            ->and($takenOut->getContent())->toBe($ask('Nobodyhasthisword')->getContent());
    } finally {
        bindTenant($tenant);
        dropCustomersSearchIndex();
    }
});

it('a profile that was merged away is not a hit, for scope All too, when the index has not followed', function () {
    $tenant = createTenant();
    $tenantId = $tenant->identifier();
    $all = customersScopedActor('All', 'Search Follows All');
    $survivor = searchableCustomer($tenantId, 'Quokka Survivor', []);
    $merged = searchableCustomer($tenantId, 'Quokka Merged', []);
    DB::table('customers')->where('id', $merged)->update(['merged_into_id' => $survivor]);

    try {
        expect(searchIndexIds('Quokka'))->toContain($merged);
        expect(array_column(app(CustomerSearch::class)->search('Quokka', $all)['hits'], 'id'))->toBe([$survivor]);
    } finally {
        dropCustomersSearchIndex();
    }
});

it('the hits keep the order of the search engine, and the check is one query, however many hits there are', function (string $level) {
    $tenant = createTenant();
    $tenantId = $tenant->identifier();
    $viewer = customersScopedActor($level, 'Search Follows Order '.$level);
    // Made so that the engine's order is not the order of the ids: the best match is written last.
    foreach (['Bear Lion Quokka', 'Lion Quokka', 'Quokkas Lion', 'Quokka'] as $name) {
        searchableCustomer($tenantId, $name, ['assignee_id' => $viewer->identifier()]);
    }
    searchableCustomer($tenantId, 'Wallaby', ['assignee_id' => $viewer->identifier()]);

    try {
        $engine = searchIndexIds('Quokka');
        $sorted = $engine;
        sort($sorted);
        expect($engine)->toHaveCount(4)->and($engine)->not->toBe($sorted, 'precondition: the engine order differs from the id order');

        $queries = [];
        foreach (['Quokka' => 4, 'Wallaby' => 1] as $word => $hits) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $found = array_column(app(CustomerSearch::class)->search($word, $viewer)['hits'], 'id');
            $queries[$word] = count(array_filter(DB::getQueryLog(), static fn (array $q): bool => str_contains($q['query'], 'from "customers"')));
            DB::disableQueryLog();
            expect($found)->toHaveCount($hits);
            if ($word === 'Quokka') {
                expect($found)->toBe($engine);
            }
        }
        expect($queries)->toBe(['Quokka' => 1, 'Wallaby' => 1]);
    } finally {
        dropCustomersSearchIndex();
    }
})->with(['Own', 'All']);
