<?php

declare(strict_types=1);

namespace App\Domain\Customers\Access;

use App\Domain\Customers\Search\CustomerScope;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Doc 03 FR-03 / T-03 (customers module scope), C-10, Doc 08 SEC-05 — THE ONE WAY a door reads a
 * customer BY ID: through CustomerScope, the same brain the directory and the search use
 * (All / Dept / Team / Own, derived from the customer's tickets).
 *
 * A miss — no such customer, another tenant's, or outside the viewer's scope — is ONE answer:
 * the framework's own "model not found" for that id, so the three cases cannot be told apart
 * (C-10), plus the log metric line the ticket doors write.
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

    /** @return ModelNotFoundException<Customer> the same exception findOrFail() throws for an unknown id */
    public function miss(string $customerId): ModelNotFoundException
    {
        Log::info('customer door 404-pattern served', ['metric' => 'security.cross_tenant_probe']);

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
        // BR-05: a tombstone answers for its survivor.
        $anchor = $customer->identifier();
        $next = $customer->getAttribute('merged_into_id');
        for ($hop = 0; is_string($next) && $hop < self::TOMBSTONE_HOPS; $hop++) {
            $anchor = $next;
            $next = DB::table('customers')->where('customers.id', $anchor)->value('merged_into_id');
        }

        return $this->scope->constrainQuery(DB::table('customers')->where('customers.id', $anchor), $signature)->exists();
    }
}
