<?php

declare(strict_types=1);

use App\Domain\Reports\Live\LiveNumbers;
use App\Domain\Reports\Pages\ReportBook;
use App\Domain\Reports\Query\DrillDown;
use App\Domain\Reports\Query\PanelReader;
use App\Domain\Reports\Query\PanelSpec;
use App\Domain\Reports\Query\ReportFilters;
use App\Domain\Reports\Query\ReportRange;
use App\Domain\Reports\Query\ReportViewer;
use App\Domain\Reports\Registry\MetricRegistry;
use App\Domain\Reports\Store\Filler;
use App\Domain\Reports\Store\Projector;
use App\Domain\Reports\Store\ReportHealth;
use App\Domain\Reports\Store\Sampler;
use App\Jobs\Reports\ReportTouchConsumer;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Settings\SettingsRepository;
use Database\Seeders\Support\ReportWorld;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\GoldenScene;

/*
|--------------------------------------------------------------------------
| Doc 15 §15, §16 — the edge cases and the failures that have no file of their own
|--------------------------------------------------------------------------
|
| EC-01 clock changes and half-hour zones · EC-04 a move between teams · EC-09 new opening hours · EC-12 equal places ·
| FS-01, FS-02 a counter that stands still · FS-05 one number that cannot be built · SS-02 the evening and the morning after ·
| BR-07 time at work.
|
*/

/** @param Closure(Tenant, User, ReportWorld): void $test a company in a zone of its own, with no past yet */
function companyIn(string $zone, Closure $test): void
{
    $tenant = createTenant(['created_at' => now()->subMonths(14)]);
    activateTenant($tenant);
    bindTenant($tenant);
    Queue::fake();
    $boss = grantAllPermissions(User::factory()->create(['name' => 'Zone Boss']));
    commitFixtures();
    // A zone is offered once the platform has it on its list; the list stands outside every company.
    $new = DB::connection('pgsql_migrator')->table('ref_timezones')->insertOrIgnore(['id' => (string) Str::uuid7(), 'code' => $zone, 'name_i18n_key' => 'fixture.'.$zone, 'created_at' => now(), 'updated_at' => now()]) === 1;
    app(SettingsRepository::class)->set('tenant.display_timezone', $zone);
    commitFixtures();
    try {
        $test($tenant, $boss, new ReportWorld($tenant->identifier(), $zone));
    } finally {
        cleanupTenants([$tenant->identifier()]);
        if ($new) {
            DB::connection('pgsql_migrator')->table('ref_timezones')->where('code', $zone)->delete();
        }
    }
}

function countAll(): void
{
    app(Filler::class)->fill();
    app(Projector::class)->drain();
}

function daysFrom(string $zone, string $from, string $to): ReportRange
{
    return ReportRange::preset('custom', $zone, new DateTimeImmutable, $from, $to);
}

/** @param array<string, mixed> $spec @return array<string, mixed> */
function panelOf(array $spec, ReportRange $range, User $who, array $filters = [], ?string $compare = null): array
{
    return app(PanelReader::class)->read(PanelSpec::read($spec), $range, ReportFilters::from($filters), ReportViewer::of($who), 'en', $compare);
}

/** The last finished day on which the clock of a zone moved this way: +3600 forward, −3600 back. */
function clockChange(string $zone, int $by): string
{
    $tz = new DateTimeZone($zone);
    $found = null;
    $moves = $tz->getTransitions(time() - 380 * 86_400, time() - 3 * 86_400);
    foreach ($moves as $i => $move) {
        if ($i > 0 && $by === $move['offset'] - $moves[$i - 1]['offset']) {
            $found = (new DateTimeImmutable('@'.$move['ts']))->setTimezone($tz)->format('Y-m-d');
        }
    }

    return $found ?? throw new LogicException('no clock change in '.$zone);
}

it('shows a day of 25, 23 or 24 hours as long as it was, each hour with its own work (EC-01, P15-4)', function (string $zone, ?int $change, int $hours, ?int $double, ?int $none): void {
    companyIn($zone, function (Tenant $tenant, User $boss, ReportWorld $world) use ($zone, $change, $hours, $double, $none): void {
        $tz = new DateTimeZone($zone);
        $day = $change === null ? $world->day(0, '') : clockChange($zone, $change);
        $start = new DateTimeImmutable($day, $tz);
        $end = $start->modify('+1 day');
        expect(($end->getTimestamp() - $start->getTimestamp()) / 3600)->toBe($hours);

        $world->atOnce(function () use ($world, $start, $end): void {
            $customer = $world->customer('Clock');
            // Two tickets in every hour that passed; one a minute before the day and one a minute after it.
            for ($at = $start->modify('+15 minutes'); $at < $end; $at = (new DateTimeImmutable('@'.($at->getTimestamp() + 1800)))->setTimezone($at->getTimezone())) {
                $world->ticket($at->format(DATE_ATOM), $world->chat($customer))->save();
            }
            $world->ticket($start->modify('-1 minute')->format(DATE_ATOM), $world->chat($customer))->save();
            $world->ticket($end->modify('+1 minute')->format(DATE_ATOM), $world->chat($customer))->save();
        });
        countAll();

        $one = daysFrom($zone, $day, $day);
        $line = panelOf(['type' => 'line', 'metrics' => ['tickets.created']], $one, $boss);
        expect($line['grain'])->toBe('hour')->and($line['buckets'])->toHaveCount($hours)
            ->and($line['series'][0]['values'])->toBe(array_fill(0, $hours, 2.0))
            ->and($line['metrics'][0]['total']['value'])->toBe($hours * 2.0)
            ->and($line['buckets'][0]['at'])->toBe($start->format(DATE_ATOM));

        // The hour that comes twice has a letter; its two lists are two different hours.
        $twice = array_values(array_filter($line['buckets'], static fn (array $bucket): bool => isset($bucket['twice'])));
        expect(array_column($twice, 'twice'))->toBe($double === null ? [] : ['a', 'b']);
        $lists = [];
        foreach ($twice as $bucket) {
            expect(substr($bucket['at'], 11, 5))->toBe(sprintf('%02d:00', $double));
            $list = app(DrillDown::class)->page('tickets.created', 'value', $one, ReportFilters::from(['moment' => [$bucket['at']]]), ReportViewer::of($boss), $boss, 'en');
            expect($list['total'])->toBe(2);
            $lists = [...$lists, ...array_column(array_column($list['rows'], 'ticket'), 'id')];
        }
        expect(array_unique($lists))->toHaveCount(count($twice) * 2);

        // By the clock on the wall: the doubled hour holds four, the one that was skipped is not there.
        $wall = array_column(panelOf(['type' => 'heatmap', 'metrics' => ['tickets.created']], $one, $boss)['cells'], 'value', 'hour');
        foreach (range(0, 23) as $hour) {
            expect($wall[$hour] ?? 0.0)->toBe(match ($hour) {
                $double => 4.0, $none => 0.0, default => 2.0
            }, "{$zone} {$hour}:00");
        }

        // Days: the neighbours keep their own, and the day before is not compared hour by hour with a longer one.
        $around = daysFrom($zone, $start->modify('-2 days')->format('Y-m-d'), $start->modify('+2 days')->format('Y-m-d'));
        $days = panelOf(['type' => 'line', 'metrics' => ['tickets.created']], $around, $boss);
        expect($days['grain'])->toBe('day')->and($days['series'][0]['values'])->toBe([0.0, 1.0, $hours * 2.0, 1.0, 0.0])
            ->and($around->calendarDays())->toBe(5);
        expect(app(Sampler::class)->check(1000, 100_000)['drifted'])->toBe(0);
    });
})->with([
    'the clock goes back in Berlin' => ['Europe/Berlin', -3600, 25, 2, null],
    'the clock goes forward in Berlin' => ['Europe/Berlin', 3600, 23, null, 2],
    'the clock goes back in New York' => ['America/New_York', -3600, 25, 1, null],
    'the clock goes forward in New York' => ['America/New_York', 3600, 23, null, 2],
    'half an hour beside everybody else' => ['Asia/Kolkata', null, 24, null, null],
]);

it('leaves work with the team the person was in that day, when they move in the middle of a period (EC-04)', function (): void {
    companyIn('Africa/Addis_Ababa', function (Tenant $tenant, User $boss, ReportWorld $world): void {
        [$department, $queue] = $world->department('Payments');
        $first = $world->team('First team');
        $second = $world->team('Second team');
        $mover = User::factory()->create(['name' => 'Mover Golden']);
        commitFixtures();
        $world->membership($first, $mover->identifier(), $world->day(0));
        $seat = $world->insert('team_members', ['team_id' => $first, 'user_id' => $mover->identifier()]);
        $customer = $world->customer('Move');
        $handle = static function (string $at) use ($world, $customer, $department, $queue, $mover): void {
            $chat = $world->chat($customer);
            $at = new DateTimeImmutable($at);
            $world->message($at->format('Y-m-d\TH:i:s.uP'), $chat, 'customer');
            $step = static fn (int $seconds): string => $at->modify("+{$seconds} seconds")->format('Y-m-d\TH:i:s.uP');
            $world->ticket($step(0), $chat, ['department_id' => $department])->waits($step(0), $queue)->assigned($step(1), $mover->identifier())
                ->reply($step(2), $mover->identifier())->resolved($step(3), $mover->identifier())->save();
        };
        $handle($world->at($world->day(1, '10:00')));
        $handle($world->at($world->day(2, '10:00')));
        countAll();
        $range = daysFrom($world->zone, $world->day(0, ''), (new DateTimeImmutable('now', new DateTimeZone($world->zone)))->format('Y-m-d'));
        $teams = static function () use ($range, $boss): array {
            $panel = panelOf(['type' => 'bar', 'metrics' => ['agent.resolved'], 'by' => ['team']], $range, $boss);
            $out = [];
            foreach ($panel['rows'] as $row) {
                $out[$row['group'][0]['label']] = $row['cells']['agent.resolved']['value'];
            }

            return $out;
        };
        expect($teams())->toBe(['First team' => 2.0]);

        // The move itself, as the structure page does it: the trigger on team_members writes the history.
        DB::table('team_members')->where('id', $seat)->delete();
        DB::table('team_members')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $tenant->identifier(), 'team_id' => $second, 'user_id' => $mover->identifier()]);
        commitFixtures();
        usleep(20_000);
        $now = DB::selectOne('SELECT clock_timestamp() AS t')->t;
        $handle($now);
        sleep(4); // the ticket above ends three seconds from its beginning, and a report never counts the future
        countAll();

        // The old work stays, the new work is the new team's; the same after everything is counted from nothing.
        expect($teams())->toBe(['First team' => 2.0, 'Second team' => 1.0]);
        DB::table('report_facts')->where('tenant_id', $tenant->identifier())->delete();
        countAll();
        expect($teams())->toBe(['First team' => 2.0, 'Second team' => 1.0]);
        $total = static fn (string $team): array => panelOf(['type' => 'kpi_card', 'metrics' => ['agent.resolved']], $range, $boss, ['team' => [$team]])['metrics'][0];
        expect($total($first)['total']['value'])->toBe(2.0)->and($total($second)['total']['value'])->toBe(1.0)
            // the hover says so
            ->and($total($first)['formula']['notes'])->toContain(__('reports.note.event_team'));
    });
});

it('measures each of two periods with the opening hours it had, and names both (EC-09)', function (): void {
    companyIn('Africa/Addis_Ababa', function (Tenant $tenant, User $boss, ReportWorld $world): void {
        $week = static fn (string $open, string $close): array => array_fill_keys(['1', '2', '3', '4', '5'], [['open' => $open, 'close' => $close]]);
        $calendar = $world->insert('business_calendars', ['name' => 'Office', 'timezone' => $world->zone, 'is_tenant_default' => true, 'created_at' => $world->at($world->day(-30)), 'weekdays' => $week('08:00', '18:00')]);
        [$department] = $world->department('Payments');
        $agent = User::factory()->create(['name' => 'Office Golden']);
        commitFixtures();
        $customer = $world->customer('Hours');
        $answer = static function (int $monday) use ($world, $customer, $department, $agent): void {
            $chat = $world->chat($customer);
            $world->message($world->day($monday, '16:50'), $chat, 'customer');
            $world->ticket($world->day($monday, '16:50'), $chat, ['department_id' => $department])->assigned($world->day($monday, '16:51'), $agent->identifier())->reply($world->day($monday + 1, '09:10'), $agent->identifier())->save();
        };
        $answer(0);
        countAll(); // the first version of the calendar is on record

        // Saturday: shorter hours from now on. The event is heard by the same consumer as in the living system.
        DB::connection('pgsql_platform')->table('business_calendars')->where('id', $calendar)->update(['weekdays' => json_encode($week('09:00', '17:00'))]);
        $changed = $world->event($world->day(5, '12:00'), 'hours.calendar.updated', ['calendar_id' => $calendar]);
        app()->call([new ReportTouchConsumer($changed), 'handle']);
        $answer(7);
        countAll();

        $now = daysFrom($world->zone, $world->day(7, ''), $world->day(13, ''));
        $head = panelOf(['type' => 'kpi_card', 'metrics' => ['tickets.frt_bh.median']], $now, $boss, compare: 'previous')['metrics'][0];
        // 16:50 to 18:00 and 08:00 to 09:10 · 16:50 to 17:00 and 09:00 to 09:10.
        expect($head['before']['value'])->toBe(8400.0)->and($head['total']['value'])->toBe(1200.0);
        $plain = panelOf(['type' => 'kpi_card', 'metrics' => ['tickets.frt.median']], $now, $boss, compare: 'previous')['metrics'][0];
        expect($plain['before']['value'])->toBe(58_800.0)->and($plain['total']['value'])->toBe(58_800.0)->and($plain['formula']['calendars'])->toBeNull();

        $said = $head['formula']['calendars'];
        expect($said['differ'])->toBeTrue()
            ->and($said['now'])->toHaveCount(1)->and($said['now'][0]['name'])->toBe('Office')->and($said['now'][0]['hours'])->toContain('09:00–17:00')
            ->and(array_column($said['before'], 'hours'))->sequence(static fn ($one) => $one->toContain('08:00–18:00'), static fn ($one) => $one->toContain('09:00–17:00')) // the change fell in that week
            ->and($said['changed']['at'])->toBe($world->day(5, ''))->and($said['changed']['from'])->toContain('08:00–18:00')->and($said['changed']['to'])->toContain('09:00–17:00');

        // A count from nothing gives the old week its old hours again.
        DB::table('report_facts')->where('tenant_id', $tenant->identifier())->delete();
        countAll();
        $again = panelOf(['type' => 'kpi_card', 'metrics' => ['tickets.frt_bh.median']], $now, $boss, compare: 'previous')['metrics'][0];
        expect([$again['before']['value'], $again['total']['value']])->toBe([8400.0, 1200.0]);
    });
});

it('puts people with the same result in the order of the alphabet, the same in every answer and file (EC-12)', function (): void {
    companyIn('Africa/Addis_Ababa', function (Tenant $tenant, User $boss, ReportWorld $world): void {
        $people = [];
        foreach (['Zewdu' => 1, 'Almaz' => 1, 'Kebede' => 2, 'Chaltu' => 1] as $name => $n) {
            $people[] = [User::factory()->create(['name' => $name.' Golden'])->identifier(), $n];
        }
        commitFixtures();
        $customer = $world->customer('Ties');
        foreach ($people as [$id, $n]) {
            for ($i = 0; $i < $n; $i++) {
                $chat = $world->chat($customer);
                $world->ticket($world->day($i, '10:00'), $chat)->assigned($world->day($i, '10:01'), $id)->reply($world->day($i, '10:02'), $id)->resolved($world->day($i, '10:03'), $id)->save();
            }
        }
        countAll();
        $range = daysFrom($world->zone, $world->day(0, ''), $world->day(6, ''));
        $board = static fn (array $options = []): array => array_map(static fn (array $row): array => [$row['group'][0]['label'], $row['cells']['agent.resolved']['value']],
            panelOf(['type' => 'leaderboard', 'metrics' => ['agent.resolved'], 'by' => ['agent'], 'options' => $options], $range, $boss)['rows']);
        $want = [['Kebede Golden', 2.0], ['Almaz Golden', 1.0], ['Chaltu Golden', 1.0], ['Zewdu Golden', 1.0]];
        expect($board())->toBe($want)->and($board())->toBe($want)
            ->and($board(['limit' => 3]))->toBe(array_slice($want, 0, 3)); // the third place is a decision, not luck
    });
});

it('serves the last good numbers and says that they are behind, until the counting has caught up (FS-01, FS-02)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $read = static fn (): array => test()->actingAs($scene->boss, 'staff')->postJson('https://localhost/reports/data/panel', ['spec' => ['type' => 'kpi_card', 'metrics' => ['tickets.created']], 'ask' => ['preset' => 'custom', 'from' => $scene->range()->firstDay(), 'to' => $scene->range()->lastDay()]])->assertOk()->json('panel');
        $behind = static fn (): bool => test()->actingAs($scene->boss, 'staff')->getJson('https://localhost/reports/data/health')->assertOk()->json('lagging');
        expect($read()['metrics'][0]['total']['value'])->toEqual(8)->and($behind())->toBeFalse();

        // A new ticket, heard three minutes ago; nobody counts.
        bindTenant($scene->tenant);
        $world = $scene->week->world;
        $ticket = $world->ticket($world->day(4, '15:00'), $world->chat($world->customer('Late')))->save();
        DB::table('report_touches')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $scene->tenant->identifier(), 'source_type' => 'ticket', 'source_id' => $ticket->id, 'seen_at' => DB::raw("clock_timestamp() - interval '3 minutes'")]);
        commitFixtures();
        $health = app(ReportHealth::class)->now();
        expect($health['lagging'])->toBeTrue()->and($health['lag_seconds'])->toBeGreaterThanOrEqual(180)->and($behind())->toBeTrue()
            ->and($read()['metrics'][0]['total']['value'])->toEqual(8);

        bindTenant($scene->tenant);
        $scene->count();
        expect($behind())->toBeFalse()
            ->and($read()['metrics'][0]['total']['value'])->toEqual(9);
    });
});

it('draws an error card for the number that cannot be built, and everything else as always (FS-05, T-01)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $ask = ['preset' => 'custom', 'from' => $scene->range()->firstDay(), 'to' => $scene->range()->lastDay()];
        $card = static fn (string $id, string $key, int $x): array => ['id' => $id, 'x' => $x, 'y' => 0, 'w' => 6, 'h' => 4, 'spec' => ['type' => 'kpi_card', 'metrics' => [$key]]];
        $board = test()->actingAs($scene->boss, 'staff')->postJson('https://localhost/reports/dashboards', ['name' => 'Two cards', 'ask' => $ask, 'widgets' => [$card('bad', 'tickets.created', 0), $card('good', 'agent.resolved', 6)]])->assertCreated()->json('id');
        bindTenant($scene->tenant);

        // A release in which the class of one number fails.
        $registry = app(MetricRegistry::class);
        $entries = (new ReflectionMethod($registry, 'entries'))->invoke($registry);
        $entries['tickets.created'] = static fn (): never => throw new RuntimeException('this class was deployed broken');
        (new ReflectionProperty($registry, 'entries'))->setValue($registry, $entries);
        app()->instance(MetricRegistry::class, $registry);
        $log = Log::spy();

        $panel = static fn (string $key): array => test()->actingAs($scene->boss, 'staff')->postJson('https://localhost/reports/data/panel', ['spec' => ['type' => 'kpi_card', 'metrics' => [$key]], 'ask' => $ask])->assertOk()->json('panel');
        expect($panel('tickets.created')['state'])->toBe('error')->and($panel('tickets.created')['keys'])->toBe(['tickets.created'])
            ->and($panel('agent.resolved')['state'])->toBe('ok');
        $log->shouldHaveReceived('error')->withArgs(static fn (string $text, array $with = []): bool => in_array('tickets.created', (array) ($with['keys'] ?? $with['key'] ?? []), true));

        // The pages, the dictionary, the builder and the files stand.
        $seen = 0;
        foreach (ReportBook::families() as $family) {
            $page = test()->getJson('https://localhost/reports/'.$family.'/panels?'.http_build_query($ask));
            $states = array_count_values(array_column($page->assertOk()->json('panels'), 'state'));
            $seen += $states['error'] ?? 0;
            expect(($states['ok'] ?? 0) + ($states['empty'] ?? 0))->toBeGreaterThan(0, $family);
        }
        expect($seen)->toBe(3); // the card and the two charts of the customers page
        $words = array_column(test()->getJson('https://localhost/reports/data/dictionary')->assertOk()->json('metrics'), 'key');
        expect($words)->not->toContain('tickets.created')->and(count($words))->toBeGreaterThan(100);
        test()->postJson('https://localhost/reports/dashboards/offer', ['spec' => ['type' => 'kpi_card', 'metrics' => ['agent.resolved']]])->assertOk();
        foreach (['', '/customer', '/data/cards', '/dashboards', '/dashboards/'.$board] as $door) {
            test()->get('https://localhost/reports'.$door)->assertOk();
        }
        $cards = test()->getJson('https://localhost/reports/dashboards/'.$board.'/panels?'.http_build_query($ask))->assertOk()->json('panels');
        expect($cards['bad']['state'])->toBe('error')->and($cards['good']['state'])->toBe('ok')->and($cards['good']['metrics'][0]['total']['value'])->toEqual($panel('agent.resolved')['metrics'][0]['total']['value']);
        test()->get('https://localhost/reports/dashboards/new')->assertOk();
        bindTenant($scene->tenant);
        expect(app(Sampler::class)->check(1000, 100_000)['drifted'])->toBe(0);

        $key = $scene->apiKey();
        $scene->api($key, 'tickets.created', $ask)->assertStatus(503);
        $scene->api($key, 'agent.resolved', $ask)->assertOk();
    });
});

it('tells the next morning what the floor showed in the evening (SS-02)', function (): void {
    // It is about noon there, whenever this runs: an hour ago is today.
    $east = 12 - (int) gmdate('G');
    companyIn('Etc/GMT'.($east === 0 ? '' : sprintf('%+d', -$east)), function (Tenant $tenant, User $boss, ReportWorld $world): void {
        [$department, $queue] = $world->department('Deposits', 4);
        $policy = $world->insert('sla_policies', ['name' => 'Match night', 'position' => 1, 'clock_mode' => 'calendar']);
        $sara = User::factory()->create(['name' => 'Sara Golden']);
        commitFixtures();
        $customer = $world->customer('Fan');
        $now = new DateTimeImmutable((string) DB::selectOne('SELECT clock_timestamp() AS t')->t);
        $ago = static fn (int $minutes): string => $now->modify("-{$minutes} minutes")->format('Y-m-d\TH:i:s.uP');
        $open = static fn (int $minutes) => $world->ticket($ago($minutes), $world->chat($customer), ['department_id' => $department])->waits($ago($minutes), $queue);

        $open(40)->sla($policy, 'Match night', 'first_response', $ago(40), 1800, breached: $ago(10), warned: $ago(16))->save(); // nobody came
        $open(40)->assigned($ago(18), $sara->identifier())->reply($ago(15), $sara->identifier())
            ->sla($policy, 'Match night', 'first_response', $ago(40), 1800, met: $ago(15), warned: $ago(20))->save(); // saved at the warning
        $open(30)->save();
        foreach ([6, 5, 4] as $minutes) { // the depth jumps
            $open($minutes)->save();
        }

        $live = static fn (string $key): mixed => app(LiveNumbers::class)->value($key, ReportViewer::of($boss))['value'];
        expect($live('live.waiting'))->toBe(5)->and($live('live.breaches_today'))->toBe(1);

        countAll();
        $day = $now->setTimezone(new DateTimeZone($world->zone))->format('Y-m-d');
        $told = [];
        foreach (['queue.volume_in', 'queue.volume_out', 'tickets.backlog', 'sla.breaches', 'sla.warnings', 'sla.save_rate'] as $key) {
            $told[$key] = panelOf(['type' => 'kpi_card', 'metrics' => [$key]], daysFrom($world->zone, $day, $day), $boss)['metrics'][0]['total']['value'];
        }
        expect($told)->toBe(['queue.volume_in' => 6.0, 'queue.volume_out' => 1.0, 'tickets.backlog' => 6.0, 'sla.breaches' => 1.0, 'sla.warnings' => 2.0, 'sla.save_rate' => 50.0])
            ->and($told['queue.volume_in'] - $told['queue.volume_out'])->toBe((float) $live('live.waiting'))
            ->and($told['sla.breaches'])->toBe((float) $live('live.breaches_today'));
    });
});

it('counts time at work from what somebody did, and never from the status they set (BR-07)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $active = static fn (): float => panelOf(['type' => 'kpi_card', 'metrics' => ['agent.active_time']], $scene->range(), $scene->boss, ['agent' => [$scene->week->abeba]])['metrics'][0]['total']['value'];
        $before = $active();
        expect($before)->toBeGreaterThan(0.0);

        $world = $scene->week->world;
        for ($hour = 8; $hour < 20; $hour++) { // online all Sunday, and away and back again, without a single act
            foreach (['online', 'away', 'online'] as $i => $status) {
                $world->event($world->day(6, sprintf('%02d:%02d', $hour, $i * 10)), 'agent.status_changed', ['user_id' => $scene->week->abeba, 'actor_id' => $scene->week->abeba, 'actor_type' => 'staff', 'status' => $status]);
            }
        }
        countAll();
        expect($active())->toBe($before);

        // One answer is five minutes; a second one in the same five minutes is the same five minutes.
        $chat = $world->chat($world->customer('Sunday'));
        $world->message($world->day(6, '10:01'), $chat, 'agent', $scene->week->abeba);
        $world->message($world->day(6, '10:03'), $chat, 'agent', $scene->week->abeba);
        countAll();
        expect($active())->toBe($before + 300.0);
    });
});
