<?php

declare(strict_types=1);

namespace Tests\Support\Database;

use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

/** A job without a company. It writes down which one it found: bound, and in the session of the database. */
final class TellsItsCompany implements ShouldQueue
{
    use Queueable;

    public function __construct(private readonly string $key) {}

    public function handle(TenantContext $context): void
    {
        Redis::connection('durable')->setex($this->key, 120, json_encode([
            'bound' => $context->tenantIdOrNull(),
            'session' => DB::scalar("SELECT current_setting('app.tenant_id', true)"),
        ], JSON_THROW_ON_ERROR));
    }
}
