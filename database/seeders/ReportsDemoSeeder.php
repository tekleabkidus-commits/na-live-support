<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Reports\Query\MetricQuery;
use App\Domain\Reports\Query\MetricRow;
use App\Domain\Reports\Query\ReportFilters;
use App\Domain\Reports\Query\ReportRange;
use App\Domain\Reports\Query\ReportViewer;
use App\Domain\Reports\Store\Aggregator;
use App\Domain\Reports\Store\Filler;
use App\Domain\Reports\Store\Projector;
use App\Domain\Reports\Store\ReportClock;
use App\Domain\Reports\Store\ReportState;
use App\Domain\Reports\Store\Sampler;
use App\Domain\Reports\Store\Touches;
use App\Models\Role;
use App\Models\User;
use App\Support\Cache\TenantCache;
use App\Support\Settings\SettingsRepository;
use App\Support\Tenancy\ResolutionSource;
use App\Support\Tenancy\RlsSession;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\Support\DemoCompany;
use Database\Seeders\Support\ReportWorld;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Doc 15: a company to look at. "Demo Support PLC" does not exist; its three months are invented by DemoCompany, and its
 * reports are counted from them like any other company's. One sign-in for each kind of reader, with the password of the
 * browser fixtures. Refuses to run outside local/testing/ci (the base seeder).
 *
 * The past ends at the moment of seeding. DEMO_AGAIN=1 puts the company aside under another name and builds a new one.
 */
final class ReportsDemoSeeder extends Seeder
{
    public const TENANT = 'Demo Support PLC';

    public const ADMIN = 'demo-admin@fixture.example';

    public const SUPERVISOR = 'demo-supervisor@fixture.example';

    public const LEAD = 'demo-lead@fixture.example';

    public const AGENT = 'demo-agent@fixture.example';

    /** Invented names; nobody of them can sign in but the one with an address in self::AGENT. */
    private const PEOPLE = [
        'payments' => ['Hana Girma', 'Dawit Alemu', 'ሳራ በቀለ', 'Yonas Tadesse', 'Meron Haile', 'Abel Worku'],
        'verification' => ['Lidya Mekonnen', 'Bereket Assefa', 'ሰላም ተስፋዬ'],
        'bets' => ['Kaleb Desta', 'Rahel Negash', 'Nahom Fikru', 'ትዕግስት ሙሉጌታ'],
        'technical' => ['Samuel Getachew', 'Bethel Abebe', 'Eyob Tilahun'],
    ];

    public function run(): void
    {
        $accounts = new BrowserFixtureSeeder;
        $admin = $accounts->authorizedScenarioAgent(self::TENANT, self::ADMIN);
        $tenant = $admin->tenantId();
        $this->enter($tenant);
        $begun = DB::table('departments')->exists();
        $state = app(ReportState::class)->get('demo');
        $again = filter_var(getenv('DEMO_AGAIN'), FILTER_VALIDATE_BOOL);
        if (! $again && ($state['written'] ?? false) === true) {
            if (($state['built'] ?? false) !== true) { // stopped while it was being counted: go on from there
                $this->count(new ReportWorld($tenant), $admin);

                return;
            }
            $this->command->info(self::TENANT.' stands there already (DEMO_AGAIN=1 builds a new one).');

            return;
        }
        if ($begun) { // an unfinished company is never mistaken for a finished one
            $this->putAside($tenant);
            $admin = $accounts->authorizedScenarioAgent(self::TENANT, self::ADMIN);
            $tenant = $admin->tenantId();
            $this->enter($tenant);
        }

        $admin->forceFill(['name' => 'Almaz Kebede'])->save();
        $people = $this->people($accounts, $tenant);
        DB::connection('pgsql_platform')->table('tenants')->where('id', $tenant)->update(['created_at' => gmdate('Y-m-d H:i:sP', intdiv(app(ReportClock::class)->nowUs(), 1_000_000) - (DemoCompany::DAYS + 30) * 86_400)]);
        app(SettingsRepository::class)->set('ai.rate_card', ['addis' => ['input_per_1k' => 0.28, 'output_per_1k' => 1.10, 'currency' => 'ETB']], tenantSurface: false);

        $world = new ReportWorld($tenant);
        $began = hrtime(true);
        $departments = [];
        $world->atOnce(function () use ($world, $people, $admin, &$departments): void {
            $departments = (new DemoCompany($world, $people, $admin->identifier(), intdiv(app(ReportClock::class)->nowUs(), 1_000_000)))->build();
        });
        $world->insert('user_departments', ['user_id' => $this->login($accounts, self::SUPERVISOR, 'Tigist Wolde', 'Manager'), 'department_id' => $departments['deposits'], 'kind' => 'direct']);
        $world->insert('user_departments', ['user_id' => $this->login($accounts, self::LEAD, 'Mulugeta Tefera', 'Senior Agent'), 'department_id' => $departments['deposits'], 'kind' => 'direct']);
        $crew = DB::table('teams')->where('name', 'Payments crew')->value('id');
        $world->insert('team_members', ['team_id' => $crew, 'user_id' => User::query()->where('email', self::LEAD)->sole()->identifier()]);
        $this->command->info(sprintf('The past is written (%d s). Now it is counted.', $this->since($began)));

        $this->enter($tenant);
        DB::connection('pgsql_migrator')->statement('ANALYZE events, messages, tickets, conversations, customers, ai_decisions, surveys, sms_messages'); // the planner has not seen them yet
        app(Filler::class)->fill();
        app(ReportState::class)->put('demo', ['written' => true]);
        $this->count($world, $admin);
    }

    /** Everything that waits is counted, then the nightly check looks for a difference. Can be stopped and started again. */
    private function count(ReportWorld $world, User $admin): void
    {
        $began = hrtime(true);
        $this->refused();
        $waiting = app(Touches::class)->waiting();
        $done = 0;
        // Tens of thousands of objects at once: the platform's connection reads the history by its index, which row security
        // hides from the application's (`->>` is not leakproof). What was counted this way is checked below as the app sees it.
        $usual = DB::getDefaultConnection();
        try {
            DB::setDefaultConnection('pgsql_platform');
            while (DB::table('report_touches')->where('tenant_id', $world->tenantId)->whereIn('source_type', ['ticket', 'ai_contact'])->exists() && ($some = app(Projector::class)->drain(10)) > 0) {
                $this->command->info(sprintf('  %d of %d (%d s)', $done += $some, $waiting, $this->since($began)));
            }
        } finally {
            DB::setDefaultConnection($usual);
        }
        while (($some = app(Projector::class)->drain(20)) > 0) {
            $this->command->info(sprintf('  %d of %d (%d s)', $done += $some, $waiting, $this->since($began)));
        }
        app(Aggregator::class)->closeMonths();
        $this->digest($world, $admin);
        $check = app(Sampler::class)->check();
        if ($check['drifted'] > 0) {
            throw new RuntimeException('The numbers of the demo company differ from its history: '.implode(', ', $check['families']));
        }
        app(ReportState::class)->put('demo', ['written' => true, 'built' => true]);
        $this->command->info(sprintf('%s is ready after %d s: %s, %s, %s, %s (password: %s).', self::TENANT, $this->since($began), self::ADMIN, self::SUPERVISOR, self::LEAD, self::AGENT, BrowserFixtureSeeder::PASSWORD));
        app(RlsSession::class)->clear();
        app(TenantContext::class)->clear();
    }

    /** Yesterday's digest and the one unusual hour of the week, said with the numbers the reports have for them. */
    private function digest(ReportWorld $world, User $reader): void
    {
        $query = app(MetricQuery::class);
        $viewer = ReportViewer::of($reader);
        $now = $query->now();
        $zone = app(ReportClock::class)->timezone();
        $day = ReportRange::preset('yesterday', $zone, $now);
        $number = static fn (string $key): float => $query->total($key, $day, ReportFilters::none(), $viewer)->value ?? 0.0;
        $today = $now->setTimezone(new \DateTimeZone($zone))->setTime(0, 0);
        $world->insert('ai_decisions', [
            'surface' => 'supervisor', 'task' => 'daily_digest', 'action' => 'daily_digest', 'provider' => 'template', 'model' => 'template', 'layer_hashes' => '{}', 'created_at' => $today->modify('+2 minutes')->format('Y-m-d H:i:sP'),
            'response_payload' => ['recipient_id' => $reader->identifier(), 'source' => 'ai', 'bullets' => [
                sprintf('%d tickets were created and %d were solved.', $number('tickets.created'), $number('tickets.resolved')),
                sprintf('The median first reply took %d minutes; %.1f%% of the SLA promises were kept and %d were broken.', round($number('tickets.frt.median') / 60), $number('sla.attainment'), $number('sla.breaches')),
                sprintf('The assistant solved %.0f%% of its conversations on its own and handed %d over to a person.', $number('ai.resolution_rate'), $number('ai.handoffs')),
            ]],
        ]);

        $week = ReportRange::preset('last_7_days', $zone, $now);
        $best = null;
        foreach ($query->seriesBy('customers.intents', $week, 'hour', 'intent', ReportFilters::none(), $viewer) as $intent => $rows) {
            $values = array_map(static fn (MetricRow $row): float => $row->value ?? 0.0, $rows);
            foreach ($values as $i => $value) {
                $usual = (array_sum(array_filter($values, static fn (int $j): bool => $j % 24 === $i % 24 && $j !== $i, ARRAY_FILTER_USE_KEY))) / 6;
                if ($usual >= 1 && $value / $usual > ($best['ratio'] ?? 1.5)) {
                    $best = ['ratio' => $value / $usual, 'intent' => $intent, 'current' => $value, 'baseline' => round($usual, 1), 'at' => $rows[$i]->at];
                }
            }
        }
        if ($best !== null) {
            $world->insert('ai_decisions', ['surface' => 'supervisor', 'task' => 'anomaly_scan', 'action' => 'anomaly_scan', 'provider' => 'rules', 'model' => 'rules', 'layer_hashes' => '{}', 'created_at' => (new \DateTimeImmutable((string) $best['at']))->modify('+62 minutes')->format('Y-m-d H:i:sP'),
                'response_payload' => ['alerts' => [['kind' => 'intent', 'intent' => $best['intent'], 'current' => $best['current'], 'baseline' => $best['baseline'], 'delta_pct' => (int) round(($best['ratio'] - 1) * 100)]]]]);
        }
    }

    /** @return array<string, list<string>> */
    private function people(BrowserFixtureSeeder $accounts, string $tenant): array
    {
        $out = [];
        foreach (self::PEOPLE as $desk => $names) {
            foreach ($names as $n => $name) {
                $out[$desk][] = $desk === 'payments' && $n === 0
                    ? $this->login($accounts, self::AGENT, $name, 'Agent')
                    : User::query()->firstOrCreate(['email' => "demo-{$desk}-{$n}@fixture.example"], ['tenant_id' => $tenant, 'name' => $name, 'password' => 'not-a-login', 'password_set_at' => null])->identifier();
            }
        }

        return $out;
    }

    private function login(BrowserFixtureSeeder $accounts, string $email, string $name, string $role): string
    {
        $user = $accounts->authorizedScenarioAgent(self::TENANT, $email);
        $user->forceFill(['name' => $name, 'role_id' => Role::query()->where('name', $role)->sole()->getKey()])->save();

        return $user->identifier();
    }

    /** What was refused is counted in the cache of the day, as RequirePermission does. */
    private function refused(): void
    {
        for ($day = 0; $day < DemoCompany::DAYS; $day++) {
            app(TenantCache::class)->put('metrics:rbac_denied:'.gmdate('Y-m-d', intdiv(app(ReportClock::class)->nowUs(), 1_000_000) - $day * 86_400), 1 + $day * 7 % 5, 3600, 'demo');
        }
    }

    private function putAside(string $tenant): void
    {
        $aside = substr(str_replace('-', '', $tenant), -8);
        $db = DB::connection('pgsql_platform');
        $db->update("UPDATE users SET email = ? || '-' || email WHERE tenant_id = ?", [$aside, $tenant]);
        $db->table('tenants')->where('id', $tenant)->update(['name' => self::TENANT.' '.$aside, 'slug' => 'demo-aside-'.$aside]);
    }

    private function enter(string $tenant): void
    {
        app(TenantContext::class)->clear();
        app(TenantContext::class)->bind($tenant, ResolutionSource::Console);
        app(RlsSession::class)->set($tenant);
    }

    private function since(int $began): int
    {
        return intdiv(hrtime(true) - $began, 1_000_000_000);
    }
}
