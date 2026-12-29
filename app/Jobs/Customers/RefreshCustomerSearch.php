<?php

declare(strict_types=1);

namespace App\Jobs\Customers;

use App\Domain\Customers\Search\CustomerSearchDocuments;
use App\Support\Tenancy\RunsWithinTenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * One customer's search document, rewritten from truth, for work that has no event
 * (tickets:repair-departments). CustomerSearchIndexer is the event-driven half; the document, the
 * queue and the retries are the same (C-09: writing it twice writes the same document).
 */
final class RefreshCustomerSearch implements ShouldQueue
{
    use Queueable, RunsWithinTenant;

    public int $tries = 3;

    public function __construct(public readonly string $tenantId, public readonly string $customerId)
    {
        $this->onQueue('search'); // ADR 0034
    }

    public function handle(CustomerSearchDocuments $documents): void
    {
        $this->withinTenant($this->tenantId, fn () => $documents->writeFor($this->customerId));
    }
}
