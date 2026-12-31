<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Reports\Query\MetricQuery;
use App\Domain\Reports\Query\ReportRange;
use App\Domain\Reports\Query\ReportViewer;
use App\Domain\Reports\Store\Filler;
use App\Domain\Reports\Store\Projector;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Cache\TenantCache;
use App\Support\Settings\SettingsRepository;
use Closure;
use Database\Seeders\Support\GoldenWeek;
use Database\Seeders\Support\ReportWorld;
use Illuminate\Support\Facades\Queue;

/** Doc 15 AC-01, T-08: the golden week in a company of its own, counted and ready to be asked. */
final class GoldenScene
{
    private function __construct(public readonly Tenant $tenant, public readonly User $boss, public readonly GoldenWeek $week) {}

    /** @param Closure(self): void $test */
    public static function run(Closure $test, bool $counted = true): void
    {
        $tenant = createTenant(['created_at' => now()->subDays(200)]);
        activateTenant($tenant);
        bindTenant($tenant);
        Queue::fake(); // the tests start the counting themselves
        $boss = grantAllPermissions(User::factory()->create(['name' => 'Golden Boss']));
        $abeba = User::factory()->create(['name' => 'Abeba Golden']);
        $biruk = User::factory()->create(['name' => 'Biruk Golden']);
        app(SettingsRepository::class)->set('ai.rate_card', GoldenWeek::RATE_CARD, tenantSurface: false);
        commitFixtures();
        try {
            $week = (new GoldenWeek(new ReportWorld($tenant->identifier()), $abeba->identifier(), $biruk->identifier()))->live();
            bindTenant($tenant);
            app(TenantCache::class)->put('metrics:rbac_denied:'.$week->deniedOn(), 7, 3600, 'fixture');
            $scene = new self($tenant, $boss, $week);
            if ($counted) {
                app(Filler::class)->fill();
                $scene->count();
            }
            $test($scene);
        } finally {
            cleanupTenants([$tenant->identifier()]);
        }
    }

    public function count(): void
    {
        app(Projector::class)->drain();
    }

    /** Monday to Sunday of the golden week. */
    public function range(): ReportRange
    {
        return ReportRange::preset('custom', $this->week->world->zone, app(MetricQuery::class)->now(), $this->week->world->day(0, ''), $this->week->world->day(6, ''));
    }

    public function viewer(?User $user = null): ReportViewer
    {
        return ReportViewer::of($user ?? $this->boss);
    }
}
