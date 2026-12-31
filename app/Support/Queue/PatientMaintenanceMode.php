<?php

declare(strict_types=1);

namespace App\Support\Queue;

use App\Support\Database\DatabaseAway;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Throwable;

/**
 * A queue worker asks "is the application closed for maintenance?" before it asks the gate, outside every try. Where
 * that answer stands in the database, a database that is away ended the worker each time (ADR 0054). For a worker,
 * and only there, "cannot be asked" now means "take no job now".
 */
final class PatientMaintenanceMode implements MaintenanceMode
{
    public function __construct(private readonly MaintenanceMode $real, private readonly DatabaseGate $gate) {}

    public function active(): bool
    {
        $this->gate->leaveTheLastCompany();

        try {
            return $this->real->active();
        } catch (Throwable $e) {
            if (! DatabaseAway::isBehind($e)) {
                throw $e;
            }
            $this->gate->close();

            return true;
        }
    }

    /** @param  array<string, mixed>  $payload */
    public function activate(array $payload): void
    {
        $this->real->activate($payload);
    }

    public function deactivate(): void
    {
        $this->real->deactivate();
    }

    /** @return array<array-key, mixed> */
    public function data(): array
    {
        return $this->real->data();
    }
}
