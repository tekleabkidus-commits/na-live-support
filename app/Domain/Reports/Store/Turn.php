<?php

declare(strict_types=1);

namespace App\Domain\Reports\Store;

use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/** One writer at a time in a company's report store. The turn ends with the transaction it was taken in. */
final class Turn
{
    private const LOCK = "hashtextextended('reports:' || ?, 0)";

    public function __construct(private readonly TenantContext $context) {}

    /** The turn, if nobody has it. */
    public function taken(): bool
    {
        /** @var object{mine: bool} $lock */
        $lock = DB::selectOne('SELECT pg_try_advisory_xact_lock('.self::LOCK.') AS mine', [$this->context->tenantId()]);

        return $lock->mine;
    }

    /** The turn, as soon as the one before has ended. */
    public function take(): void
    {
        DB::select('SELECT pg_advisory_xact_lock('.self::LOCK.')', [$this->context->tenantId()]);
    }
}
