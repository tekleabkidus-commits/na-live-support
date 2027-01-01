<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\Audit\AuditOrigin;
use Illuminate\Support\ServiceProvider;

/** Doc 17: the audit engine and the privacy workflows. */
final class AuditServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        AuditOrigin::listen();
    }
}
