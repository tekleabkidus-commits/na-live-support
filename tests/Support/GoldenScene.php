<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Reports\Exports\ExportMaker;
use App\Domain\Reports\Exports\ExportStore;
use App\Domain\Reports\Exports\ExportTarget;
use App\Domain\Reports\Query\MetricQuery;
use App\Domain\Reports\Query\ReportAsk;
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
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

/** Doc 15 AC-01, T-08: the golden week in a company of its own, counted and ready to be asked. */
final class GoldenScene
{
    private function __construct(public readonly Tenant $tenant, public readonly User $boss, public readonly GoldenWeek $week) {}

    /** @param Closure(self): void $test  with `lived: false` the same company with nothing in its past */
    public static function run(Closure $test, bool $counted = true, bool $lived = true): void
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
            $week = new GoldenWeek(new ReportWorld($tenant->identifier()), $abeba->identifier(), $biruk->identifier());
            if ($lived) {
                $week->live();
            }
            bindTenant($tenant);
            app(TenantCache::class)->put('metrics:rbac_denied:'.$week->deniedOn(), 7, 3600, 'fixture');
            $scene = new self($tenant, $boss, $week);
            if ($counted) {
                $scene->fillAndCount();
            }
            $test($scene);
        } finally {
            cleanupTenants([$tenant->identifier()]);
        }
    }

    /**
     * An API key of the boss that may read reports, as the settings page makes one.
     *
     * @param  list<string>  $abilities  by default every right that changes a number: the key then sees what its owner sees
     */
    public function apiKey(?User $user = null, array $abilities = ['reports.view', 'reports.agents.individual', 'customers.rg_flag.view']): string
    {
        $key = test()->actingAs($user ?? $this->boss, 'staff')->postJson('https://localhost/api/staff/security/tokens', ['name' => 'Golden key', 'abilities' => $abilities, 'expiry' => '90'])->assertCreated()->json('plaintext');

        return is_string($key) ? $key : '';
    }

    /** @param array<string, mixed> $ask */
    public function api(string $apiKey, string $metric, array $ask): TestResponse
    {
        app('auth')->forgetGuards(); // the real server begins each request afresh

        return test()->getJson('https://localhost/api/v1/reports/'.$metric.'?'.http_build_query($ask), ['Authorization' => 'Bearer '.$apiKey]);
    }

    /**
     * The numbers of an exported file, by key: the CSV carries the keys beside the words (R-05).
     *
     * @param  array{kind: string, key: string}  $target
     * @param  array<string, mixed>  $ask
     * @return array<string, string>
     */
    public function fileOf(array $target, array $ask, ?User $user = null): array
    {
        bindTenant($this->tenant);
        $store = app(ExportStore::class);
        $id = $store->request($user ?? $this->boss, ExportTarget::from($target), 'csv', ReportAsk::from($ask), $this->viewer($user), 'en');
        app(ExportMaker::class)->run($id);

        return $this->numbersIn($id);
    }

    /** @return array<string, string> the numbers of a finished CSV, by key */
    public function numbersIn(string $exportId): array
    {
        $row = app(ExportStore::class)->find($exportId);
        expect($row?->state)->toBe('done');
        $out = [];
        $lines = array_map(static fn (string $line): array => array_map(strval(...), str_getcsv($line, ',', '"', '')), explode("\r\n", substr((string) Storage::disk('media')->get((string) $row?->path), 3)));
        foreach ($lines as $i => $line) {
            if ($line[0] === 'period') { // keys, words, numbers
                $out = array_combine($line, $lines[$i + 2]) + $out;
            }
        }

        return $out;
    }

    public function fillAndCount(): void
    {
        bindTenant($this->tenant);
        app(Filler::class)->fill();
        $this->count();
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
