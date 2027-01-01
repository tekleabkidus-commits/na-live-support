<?php

declare(strict_types=1);

namespace App\Domain\Customers\Access;

use App\Domain\Customers\Search\CustomerScope;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Doc 03 FR-03 / T-03 (customers module scope), C-10, Doc 08 SEC-05 — THE ONE WAY a door reads a
 * customer BY ID: through CustomerScope, the same brain the directory and the search use
 * (All / Dept / Team / Own, derived from the customer's tickets).
 *
 * A miss — no such customer, another tenant's, or outside the viewer's scope — is ONE answer:
 * the framework's own "model not found" for that id, so the three cases cannot be told apart
 * (C-10). The security metric's line for it is written once, by NotFoundCounter.
 *
 * A MERGED customer (Doc 08 BR-05: the old address never dies) is in scope when its SURVIVOR is
 * in scope — its tickets moved there (advisor ruling, docs/ANSWERS-FROM-DOC-AUTHOR.md).
 * A customer with NO ticket is visible to scope All only (same ruling; strict).
 *
 * CustomerDoorsUseResolverTest keeps every customer door on this class.
 */
final class ScopedCustomer
{
    private const TOMBSTONE_HOPS = 5;

    public function __construct(private readonly CustomerScope $scope) {}

    /** @throws ModelNotFoundException<Customer> the one neutral miss */
    public function find(User $viewer, string $customerId): Customer
    {
        $customer = Customer::query()->find($customerId);
        if ($customer instanceof Customer && $this->inScope($viewer, $customer)) {
            return $customer;
        }

        throw $this->miss($customerId);
    }

    /** The customer for the signed-in staff member of this request. */
    public function current(string $customerId): Customer
    {
        $viewer = Auth::user();
        if (! $viewer instanceof User) {
            throw $this->miss($customerId);
        }

        return $this->find($viewer, $customerId);
    }

    /** A yes/no for places that must stay silent instead of answering 404 (a link, a badge). */
    public function visible(User $viewer, string $customerId): bool
    {
        $customer = Customer::query()->find($customerId);

        return $customer instanceof Customer && $this->inScope($viewer, $customer);
    }

    /** Does this viewer see every customer of the company, with or without a ticket? */
    public function seesAll(User $viewer): bool
    {
        return $this->scope->signature($viewer) === 'all';
    }

    /**
     * For a LIST that names customers: the same rule as the doors, as one SQL condition on the list's own query, so it
     * works before any LIMIT. Scope All has no condition at all: it also keeps a customer with no ticket.
     *
     * @param  literal-string  $column  the column of the list that holds the customer id
     * @return array{sql: string, bindings: list<mixed>}
     */
    public function condition(User $viewer, string $column): array
    {
        $signature = $this->scope->signature($viewer);
        if ($signature === 'all') {
            return ['sql' => 'TRUE', 'bindings' => []];
        }
        $query = $this->survivorInScope($signature, $column);

        return ['sql' => 'EXISTS ('.$query->toSql().')', 'bindings' => $query->getBindings()];
    }

    /**
     * The same for a list that is built with the query builder.
     *
     * @param  literal-string  $column
     */
    public function narrow(Builder $query, User $viewer, string $column): Builder
    {
        $signature = $this->scope->signature($viewer);

        return $signature === 'all' ? $query : $query->whereExists($this->survivorInScope($signature, $column));
    }

    /** @return ModelNotFoundException<Customer> the same exception findOrFail() throws for an unknown id */
    public function miss(string $customerId): ModelNotFoundException
    {
        /** @var ModelNotFoundException<Customer> $miss */
        $miss = new ModelNotFoundException;

        return $miss->setModel(Customer::class, [$customerId]);
    }

    private function inScope(User $viewer, Customer $customer): bool
    {
        $signature = $this->scope->signature($viewer);
        if ($signature === 'all') {
            return true;
        }

        return $this->survivorInScope($signature, '?::uuid', [$customer->identifier()])->exists();
    }

    /**
     * BR-05: a tombstone answers for its survivor. A chain whose next profile cannot be read has no survivor: nobody
     * below scope All sees it.
     *
     * @param  literal-string  $customer  an SQL expression for the customer id
     * @param  list<string>  $bindings
     */
    private function survivorInScope(string $signature, string $customer, array $bindings = []): Builder
    {
        $survivor = <<<'SQL'
            (WITH RECURSIVE chain (id, next, hop) AS (
                SELECT c.id, c.merged_into_id, 0 FROM customers c WHERE c.id =
            SQL.' '.$customer.<<<'SQL'

                UNION ALL
                SELECT c.id, c.merged_into_id, chain.hop + 1 FROM chain JOIN customers c ON c.id = chain.next WHERE chain.hop < ?
            ) SELECT CASE WHEN chain.next IS NULL OR chain.hop = ? THEN chain.id END FROM chain ORDER BY chain.hop DESC LIMIT 1)
            SQL;

        return $this->scope->constrainQuery(
            DB::table('customers')->whereRaw('customers.id = '.$survivor, [...$bindings, self::TOMBSTONE_HOPS, self::TOMBSTONE_HOPS]),
            $signature,
        );
    }
}
