<?php

declare(strict_types=1);

namespace App\Console\Commands\Settings;

use App\Domain\Foundation\Tenancy\TenantState;
use App\Models\Tenant;
use App\Support\Tenancy\RunsWithinTenant;
use App\Support\Values\Scalar;
use Throwable;

/** One small piece of work for every active company, each in its own context. One that fails does not hold back the next. */
trait EachCompany
{
    use RunsWithinTenant;

    /** @param callable(): void $work */
    protected function eachCompany(callable $work): int
    {
        $failed = 0;
        foreach (Tenant::query()->where('state', TenantState::Active->value)->orderBy('id')->pluck('id')->all() as $id) {
            try {
                $this->withinTenant(Scalar::text($id), $work);
            } catch (Throwable $e) {
                report($e);
                $failed++;
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
