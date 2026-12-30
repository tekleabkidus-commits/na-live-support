<?php

declare(strict_types=1);

namespace App\Http\Controllers\Customers\Concerns;

use App\Domain\Customers\Access\ScopedCustomer;
use App\Models\Customer;

/** Every customer door reads its customer through the one resolver (Doc 03 FR-03, C-10). */
trait ResolvesCustomer
{
    private function customer(string $customerId): Customer
    {
        return app(ScopedCustomer::class)->current($customerId);
    }
}
