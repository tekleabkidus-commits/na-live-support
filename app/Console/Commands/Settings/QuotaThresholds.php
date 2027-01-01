<?php

declare(strict_types=1);

namespace App\Console\Commands\Settings;

use App\Domain\Settings\QuotaBars;
use App\Support\Events\EventPublisher;
use App\Support\Operations\RunsAlone;
use App\Support\Tenancy\TenantContext;
use App\Support\Tenancy\VisitsActiveTenants;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Doc 01 NFR-06, Doc 16 FR-08: when usage passes the company's alert mark the admins are told
 * once, before the limit stops anything. The limits that count a minute are not in here: they
 * are over before anybody could read about them.
 */
final class QuotaThresholds extends Command
{
    use RunsAlone;
    use VisitsActiveTenants;

    /** Quota => how long one crossing counts as told: the date format of its window in the company's zone. */
    private const WATCHED = ['ai_tokens_per_day' => 'Y-m-d', 'sms_segments_per_month' => 'Y-m', 'storage_gb' => 'Y-m'];

    protected $signature = 'quota:thresholds';

    protected $description = 'Tell the admins once when a quota passes the alert mark (Doc 01 NFR-06)';

    public function handle(QuotaBars $bars, EventPublisher $events, TenantContext $context): int
    {
        $failed = $this->visitActiveTenants(
            'Doc 01 NFR-06: companies near a quota',
            'SELECT id FROM tenants',
            function () use ($bars, $events, $context): void {
                foreach ($bars->all() as $bar) {
                    $window = self::WATCHED[$bar['key']] ?? null;
                    if ($window === null || ! in_array($bar['state'], ['past', 'full'], true)) {
                        continue;
                    }
                    $zone = DB::table('tenants')->where('id', $context->tenantId())->value('timezone_name');
                    $at = CarbonImmutable::now(is_string($zone) ? $zone : 'UTC')->format($window);
                    DB::transaction(function () use ($bars, $events, $context, $bar, $at): void {
                        // The events themselves remember: the same crossing is published once.
                        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['quota:'.$context->tenantId()]);
                        $told = static fn (string $table): bool => DB::table($table)->where('name', 'tenant.quota_threshold_reached')
                            ->where('payload->quota', $bar['key'])->where('payload->window', $at)->exists();
                        if (! $told('outbox') && ! $told('events')) {
                            $events->publish('tenant.quota_threshold_reached', [
                                'tenant_id' => $context->tenantId(), 'quota' => $bar['key'], 'threshold_percent' => $bars->mark(), 'window' => $at,
                            ]);
                        }
                    });
                }
            },
            $this->stillAlone(...),
        );

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
