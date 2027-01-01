<?php

declare(strict_types=1);

use App\Domain\Reports\Dashboards\BoardOffers;
use App\Domain\Reports\Dashboards\BoardStarters;
use App\Domain\Reports\Dashboards\TvConfig;
use App\Domain\Reports\Query\PanelSpec;
use App\Domain\Reports\Query\ReportViewer;
use App\Domain\Reports\Registry\Measure;
use App\Domain\Reports\Registry\Metric;
use App\Domain\Reports\Registry\MetricRegistry;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 | Doc 15 FR-13, T-07, AC-05, AC-08, BR-03, BR-05, EC-11, H-29; design B5-H01 … H13: what can be built, what is refused at
 | save and again at render, and what every change leaves in the audit log.
 */

const BUILDER = ['reports.view', 'reports.dashboards.create', 'reports.dashboards.share', 'reports.agents.individual'];

/** @param array<string, mixed> $spec */
function boardWidget(array $spec, int $x = 0, int $y = 0, int $w = 6, int $h = 5, string $id = 'a'): array
{
    return ['id' => $id, 'x' => $x, 'y' => $y, 'w' => $w, 'h' => $h, 'spec' => $spec];
}

/** @param list<array<string, mixed>> $widgets */
function saveBoard(User $user, array $widgets, string $name = 'Night shift board'): Illuminate\Testing\TestResponse
{
    return test()->actingAs($user, 'staff')->postJson('https://localhost/reports/dashboards', ['name' => $name, 'widgets' => $widgets, 'ask' => ['preset' => 'last_7_days']]);
}

/** @return list<array{0: string, 1: array<string, mixed>}> */
function boardAudits(string $action): array
{
    return DB::table('audit_log')->where('action_key', $action)->orderBy('id')->get()->map(fn ($row) => [$row->entity_id, json_decode($row->payload, true)])->all();
}

/** The registry with one retired number, as a later version of the product would have it (FR-03). */
function retireMetric(): void
{
    app()->forgetInstance(MetricRegistry::class);
    $registry = new MetricRegistry;
    $registry->add('fixture.handling_time', fn () => new Metric('fixture.handling_time', 'fixture.handling_time', 'team', 'value', 'seconds', new Measure('ticket.created'), dimensions: ['queue'], replacedBy: 'tickets.resolution_time_bh.median'));
    app()->instance(MetricRegistry::class, $registry);
}

test('a board of every widget type is saved, read back the same, and written to the audit log', function (): void {
    $tenant = activateTenant(createTenant());
    $user = grantPermissions(User::factory()->create(), BUILDER);
    $widgets = [
        boardWidget(['type' => 'kpi_card', 'metrics' => ['tickets.frt_bh.median'], 'compare' => 'previous', 'options' => ['targets' => [['upto' => 240, 'tone' => 'good', 'text' => 'Target ≤ 4m'], ['upto' => 480, 'tone' => 'warning', 'text' => 'late'], ['upto' => null, 'tone' => 'bad', 'text' => 'missed']]]], 0, 0, 3, 2, 'kpi'),
        boardWidget(['type' => 'line', 'metrics' => ['queue.volume_in', 'queue.volume_out']], 3, 0, 9, 5, 'line'),
        boardWidget(['type' => 'bar', 'metrics' => ['sla.attainment'], 'by' => ['stage']], 0, 5, 6, 5, 'bar'),
        boardWidget(['type' => 'pie', 'metrics' => ['tickets.created'], 'by' => ['source']], 6, 5, 6, 5, 'pie'),
        boardWidget(['type' => 'heatmap', 'metrics' => ['queue.volume_in']], 0, 10, 12, 6, 'heat'),
        boardWidget(['type' => 'table', 'metrics' => ['agent.handled', 'agent.resolved'], 'by' => ['team']], 0, 16, 6, 5, 'table'),
        boardWidget(['type' => 'leaderboard', 'metrics' => ['agent.handled'], 'by' => ['agent']], 6, 16, 3, 6, 'board'),
        boardWidget(['type' => 'activity_feed'], 9, 16, 3, 6, 'feed'),
    ];
    $id = saveBoard($user, $widgets)->assertCreated()->json('id');

    test()->get('https://localhost/reports/dashboards/'.$id)->assertOk()->assertInertia(fn ($page) => $page->component('Reports/Dashboard', shouldExist: false)
        ->where('board.name', 'Night shift board')->where('board.version', 1)->where('board.mine', true)->where('board.sharing', 'private')
        ->has('board.widgets', 8)->where('board.widgets.0.spec.options.targets.0', ['upto' => 240, 'tone' => 'good', 'text' => 'Target ≤ 4m'])->where('opens.preset', 'last_7_days'));

    bindTenant($tenant);
    expect(boardAudits('report.dashboard.created'))->toEqual([[$id, ['name' => 'Night shift board', 'widgets' => 8, 'copied_from' => null]]]);
});

test('every rule of the registry refuses the save and names the widget', function (array $spec, string $code): void {
    activateTenant(createTenant());
    $user = grantPermissions(User::factory()->create(), BUILDER);

    $answer = saveBoard($user, [boardWidget(['type' => 'kpi_card', 'metrics' => ['tickets.created']], 0, 0, 6, 5, 'good'), boardWidget($spec, 6, 0, 6, 5, 'wrong')])->assertStatus(422);
    expect($answer->json('reason'))->toBe('widgets')
        ->and(array_keys($answer->json('widgets')))->toBe(['wrong'])
        ->and(array_column($answer->json('widgets.wrong'), 'code'))->toContain($code)
        ->and($answer->json('widgets.wrong.0.text'))->toBeString()->not->toBe('');
    test()->get('https://localhost/reports/dashboards')->assertInertia(fn ($page) => $page->has('boards', 0)); // nothing of it was kept
})->with([
    'an AI resolution rate alone (AC-08)' => [['type' => 'kpi_card', 'metrics' => ['ai.resolution_rate']], 'companions_missing'],
    'the rate with one companion only' => [['type' => 'line', 'metrics' => ['ai.resolution_rate', 'csat.ai.avg']], 'companions_missing'],
    'the rate in a pie, where no companion fits' => [['type' => 'pie', 'metrics' => ['ai.resolution_rate'], 'by' => ['queue']], 'companions_missing'],
    'live and counted in one card (AC-05)' => [['type' => 'kpi_card', 'metrics' => ['live.waiting', 'tickets.created']], 'tiers_mixed'],
    'a live number in a chart' => [['type' => 'line', 'metrics' => ['live.waiting']], 'live_in_history'],
    'a number in the activity feed' => [['type' => 'activity_feed', 'metrics' => ['tickets.created']], 'feed_takes_no_metric'],
    'a type nobody knows' => [['type' => 'gauge', 'metrics' => ['tickets.created']], 'type_unknown'],
    'no number' => [['type' => 'kpi_card'], 'metric_missing'],
    'a number nobody knows' => [['type' => 'kpi_card', 'metrics' => ['tickets.happiness']], 'metric_unknown'],
    'too many numbers' => [['type' => 'pie', 'metrics' => ['tickets.created', 'tickets.closed'], 'by' => ['queue']], 'too_many_metrics'],
    'a bar chart of nothing' => [['type' => 'bar', 'metrics' => ['tickets.created']], 'dimension_missing'],
    'a card with a breakdown' => [['type' => 'kpi_card', 'metrics' => ['tickets.created'], 'by' => ['queue']], 'too_many_dimensions'],
    'a breakdown the number does not have' => [['type' => 'bar', 'metrics' => ['tickets.created'], 'by' => ['campaign']], 'dimension_not_allowed'],
    'a filter the number does not have' => [['type' => 'kpi_card', 'metrics' => ['tickets.created'], 'filters' => ['country' => ['ET']]], 'dimension_not_allowed'],
    'two units on one axis' => [['type' => 'line', 'metrics' => ['tickets.created', 'sla.attainment']], 'units_mixed'],
    'hours of a number that is counted by day' => [['type' => 'heatmap', 'metrics' => ['tickets.backlog']], 'no_hours'],
    'a leaderboard of reasons' => [['type' => 'leaderboard', 'metrics' => ['tickets.created'], 'by' => ['source']], 'leaderboard_of_whom'],
    'a band without a meaning' => [['type' => 'kpi_card', 'metrics' => ['tickets.created'], 'options' => ['targets' => [['upto' => 1, 'tone' => 'purple', 'text' => 'x']]]], 'band_tone'],
    'a filter nobody knows' => [['type' => 'kpi_card', 'metrics' => ['tickets.created'], 'filters' => ['shoe_size' => ['42']]], 'filter_unknown'],
]);

test('what cannot be saved cannot be shown either, however it came into the store', function (): void {
    $tenant = activateTenant(createTenant());
    $user = grantPermissions(User::factory()->create(), BUILDER);
    $id = (string) Str::uuid7();
    // As if an older or broken version had written it: no rule was asked.
    DB::table('report_dashboards')->insert(['id' => $id, 'tenant_id' => $tenant->identifier(), 'owner_id' => $user->identifier(), 'name' => 'Old', 'widgets' => json_encode([
        boardWidget(['type' => 'kpi_card', 'metrics' => ['ai.resolution_rate']], id: 'alone'),
        boardWidget(['type' => 'kpi_card', 'metrics' => ['live.waiting', 'tickets.created']], id: 'mixed'),
        boardWidget(['type' => 'kpi_card', 'metrics' => ['tickets.created'], 'filters' => ['shoe_size' => ['42']]], id: 'filter'),
        boardWidget(['type' => 'kpi_card', 'metrics' => ['ai.resolution_rate', 'csat.ai.avg', 'ai.reopen_rate']], id: 'triad'),
    ])]);

    $panels = test()->actingAs($user, 'staff')->getJson('https://localhost/reports/dashboards/'.$id.'/panels')->assertOk()->json('panels');
    expect(array_map(fn (array $panel): string => $panel['state'], $panels))->toBe(['alone' => 'needs_update', 'mixed' => 'needs_update', 'filter' => 'needs_update', 'triad' => 'empty'])
        ->and($panels['alone'])->not->toHaveKey('metrics')
        ->and($panels['alone']['faults'][0]['code'])->toBe('companions_missing')
        ->and($panels['alone']['faults'][0]['needs'])->toBe(['csat.ai.avg', 'ai.reopen_rate'])
        ->and(array_column($panels['triad']['metrics'], 'key'))->toBe(['ai.resolution_rate', 'csat.ai.avg', 'ai.reopen_rate']);
});

test('a retired number says so and names its successor; the board can still be saved around it, not with it anew (T-07)', function (): void {
    $tenant = activateTenant(createTenant());
    $user = grantPermissions(User::factory()->create(), BUILDER);
    retireMetric();
    $old = boardWidget(['type' => 'kpi_card', 'metrics' => ['fixture.handling_time']], 0, 0, 3, 2, 'old');
    $id = (string) Str::uuid7();
    DB::table('report_dashboards')->insert(['id' => $id, 'tenant_id' => $tenant->identifier(), 'owner_id' => $user->identifier(), 'name' => 'Old', 'widgets' => json_encode([$old])]);

    $panel = test()->actingAs($user, 'staff')->getJson('https://localhost/reports/dashboards/'.$id.'/panels')->assertOk()->json('panels.old');
    expect($panel['state'])->toBe('needs_update')
        ->and($panel['faults'][0]['code'])->toBe('metric_deprecated')
        ->and($panel['faults'][0]['needs'])->toBe(['tickets.resolution_time_bh.median'])
        ->and($panel)->not->toHaveKey('metrics'); // the old figure is not shown

    $beside = boardWidget(['type' => 'kpi_card', 'metrics' => ['tickets.created']], 3, 0, 3, 2, 'new');
    test()->putJson('https://localhost/reports/dashboards/'.$id, ['version' => 1, 'name' => 'Old', 'widgets' => [$old, $beside], 'ask' => ['preset' => 'today']])->assertOk()->assertJson(['version' => 2]);
    $again = boardWidget(['type' => 'kpi_card', 'metrics' => ['fixture.handling_time']], 6, 0, 3, 2, 'again');
    test()->putJson('https://localhost/reports/dashboards/'.$id, ['version' => 2, 'name' => 'Old', 'widgets' => [$old, $beside, $again], 'ask' => ['preset' => 'today']])->assertStatus(422)->assertJsonPath('widgets.again.0.code', 'metric_deprecated');
});

test('the grid has twelve columns, no two widgets on one place, and at most twenty-four of them', function (array $widgets, string $reason): void {
    activateTenant(createTenant());
    $user = grantPermissions(User::factory()->create(), BUILDER);
    saveBoard($user, $widgets)->assertStatus(422)->assertJsonPath('reason', $reason);
})->with(function (): array {
    $card = ['type' => 'kpi_card', 'metrics' => ['tickets.created']];

    return [
        'beyond the last column' => [[boardWidget($card, 10, 0, 3, 2)], 'layout'],
        'before the first' => [[boardWidget($card, -1, 0, 3, 2)], 'layout'],
        'too small to read' => [[boardWidget(['type' => 'heatmap', 'metrics' => ['queue.volume_in']], 0, 0, 2, 2)], 'layout'],
        'without a size' => [[['id' => 'a', 'x' => 0, 'y' => 0, 'spec' => $card]], 'layout'],
        'a size in words' => [[['id' => 'a', 'x' => '0', 'y' => 0, 'w' => 'wide', 'h' => 2, 'spec' => $card]], 'layout'],
        'on top of each other' => [[boardWidget($card, 0, 0, 6, 2, 'a'), boardWidget($card, 5, 1, 6, 2, 'b')], 'layout'],
        'one name twice' => [[boardWidget($card, 0, 0, 3, 2, 'a'), boardWidget($card, 3, 0, 3, 2, 'a')], 'layout'],
        'twenty-five' => [array_map(fn (int $i): array => boardWidget($card, $i % 4 * 3, intdiv($i, 4) * 2, 3, 2, 'w'.$i), range(0, 24)), 'layout'],
    ];
});

test('a name is needed and a range must exist', function (): void {
    activateTenant(createTenant());
    $user = grantPermissions(User::factory()->create(), BUILDER);
    saveBoard($user, [], '   ')->assertStatus(422)->assertJsonPath('reason', 'name');
    saveBoard($user, [], str_repeat('ሰ', 121))->assertStatus(422)->assertJsonPath('reason', 'name');
    test()->postJson('https://localhost/reports/dashboards', ['name' => 'x', 'widgets' => [], 'ask' => ['preset' => 'since_ever']])->assertStatus(422)->assertJsonPath('reason', 'range');
    saveBoard($user, [], str_repeat('ሰ', 120))->assertCreated();
});

test('a save with an old version is refused and overwrites nothing', function (): void {
    $tenant = activateTenant(createTenant());
    $user = grantPermissions(User::factory()->create(), BUILDER);
    $id = saveBoard($user, [])->json('id');
    $save = fn (int $version, string $name) => test()->putJson('https://localhost/reports/dashboards/'.$id, ['version' => $version, 'name' => $name, 'widgets' => [], 'ask' => ['preset' => 'today']]);

    $save(1, 'First window')->assertOk()->assertJson(['id' => $id, 'version' => 2]);
    $save(1, 'Second window')->assertStatus(409)->assertJson(['reason' => 'conflict', 'version' => 2]);
    test()->putJson('https://localhost/reports/dashboards/'.$id.'/sharing', ['version' => 1, 'sharing' => 'tenant'])->assertStatus(409);

    bindTenant($tenant);
    expect(DB::table('report_dashboards')->where('id', $id)->first(['name', 'version', 'sharing']))->toEqual((object) ['name' => 'First window', 'version' => 2, 'sharing' => 'private'])
        ->and(boardAudits('report.dashboard.updated'))->toEqual([[$id, ['name' => 'First window', 'widgets' => 0, 'before' => ['name' => 'Night shift board', 'widgets' => 0], 'part' => 'widgets']]])
        ->and(boardAudits('report.dashboard.shared'))->toBe([]);
});

test('the inspector is offered only what the registry lets through, and all of it can be saved', function (): void {
    activateTenant(createTenant());
    $viewer = ReportViewer::of(grantPermissions(User::factory()->create(), BUILDER));
    $offers = app(BoardOffers::class);
    $registry = app(MetricRegistry::class);
    $keys = fn (string $type): array => array_column($offers->for(PanelSpec::read(['type' => $type]), $viewer)['first'], 'key');

    foreach (['kpi_card', 'line', 'bar', 'pie', 'table', 'heatmap', 'leaderboard'] as $type) {
        $offered = $keys($type);
        expect($offered)->not->toBeEmpty();
        foreach ($offered as $key) {
            $made = $offers->settle(PanelSpec::read(['type' => $type, 'metrics' => [$key]]), $viewer);
            expect($made->faults($registry))->toBe([], $type.' of '.$key);
        }
    }
    expect($keys('kpi_card'))->toContain('live.waiting', 'ai.resolution_rate')
        ->and($keys('line'))->toContain('ai.resolution_rate')->not->toContain('live.waiting')
        ->and($keys('pie'))->not->toContain('ai.resolution_rate') // no room for its companions
        ->and($keys('heatmap'))->not->toContain('tickets.backlog', 'ai.resolution_rate')
        ->and($offers->for(PanelSpec::read(['type' => 'activity_feed']), $viewer)['first'])->toBe([]);

    // A live card is offered no counted number beside it, a counted one no live number (AC-05).
    $more = fn (string $key): array => array_column($offers->for(PanelSpec::read(['type' => 'kpi_card', 'metrics' => [$key]]), $viewer)['more'], 'key');
    expect(array_filter($more('live.waiting'), fn (string $key): bool => ! str_starts_with($key, 'live.')))->toBe([])
        ->and($more('live.waiting'))->toContain('live.oldest_wait')
        ->and(array_filter($more('tickets.created'), fn (string $key): bool => str_starts_with($key, 'live.')))->toBe([]);
});

test('the inspector offers median and p90 for a time, its own breakdowns, and keeps the triad together', function (): void {
    activateTenant(createTenant());
    $user = grantPermissions(User::factory()->create(), BUILDER);
    $offer = fn (array $spec, bool $settle = false) => test()->actingAs($user, 'staff')->postJson('https://localhost/reports/dashboards/offer', ['spec' => $spec, 'settle' => $settle])->assertOk()->json();

    $time = $offer(['type' => 'line', 'metrics' => ['tickets.frt_bh.median']])['offer'];
    expect(array_column($time['ways'], 'key'))->toContain('tickets.frt_bh.median', 'tickets.frt_bh.p90')
        ->and(array_filter(array_column($time['ways'], 'key'), fn (string $key): bool => ! str_starts_with($key, 'tickets.frt')))->toBe([])
        ->and(array_unique(array_column($time['ways'], 'how')))->toHaveCount(count($time['ways'])) // two clocks, so the word alone would name two buttons alike
        ->and($time['by'])->toContain('queue', 'agent')->not->toContain('campaign', 'gateway')
        ->and($time['no_by'])->toBeTrue()
        ->and($time['compares'])->toBeTrue();
    expect($offer(['type' => 'pie', 'metrics' => ['tickets.created'], 'by' => ['queue']])['offer']['no_by'])->toBeFalse();
    expect($offer(['type' => 'kpi_card', 'metrics' => ['live.waiting']])['offer']['compares'])->toBeFalse();

    $triad = $offer(['type' => 'kpi_card', 'metrics' => ['ai.resolution_rate']], true);
    expect($triad['spec']['metrics'])->toBe(['ai.resolution_rate', 'csat.ai.avg', 'ai.reopen_rate'])
        ->and($triad['offer']['removable'])->toBe(['ai.resolution_rate']); // take the rate away and the others may stand alone

    // A change that leaves an old breakdown behind is made sound, not refused.
    $changed = $offer(['type' => 'bar', 'metrics' => ['tickets.created'], 'by' => ['campaign'], 'filters' => ['country' => ['ET'], 'channel' => ['telegram']]], true)['spec'];
    expect($changed['by'])->toBe(['source'])->and($changed['filters'])->toBe(['channel' => ['telegram']]);
});

test('a builder without the right to people’s figures is not offered them', function (): void {
    activateTenant(createTenant());
    $viewer = ReportViewer::of(grantPermissions(User::factory()->create(), ['reports.view', 'reports.dashboards.create'], 'No people'));
    $offers = app(BoardOffers::class);
    $registry = app(MetricRegistry::class);

    $table = $offers->for(PanelSpec::read(['type' => 'table', 'metrics' => ['tickets.created'], 'by' => ['queue']]), $viewer);
    expect($table['by'])->not->toContain('agent')->and($table['filters'])->not->toContain('agent');
    foreach ($table['first'] as $entry) {
        expect($registry->get($entry['key'])->privacy)->toBe('aggregate');
    }
    expect($offers->settle(PanelSpec::read(['type' => 'leaderboard', 'metrics' => ['tickets.created']]), $viewer)->by)->not->toBe(['agent']);
});

test('the ready-made boards can be saved as they are', function (): void {
    activateTenant(createTenant());
    $user = grantAllPermissions(User::factory()->create());
    foreach (['live_floor', 'service_review', 'customer_review'] as $key) {
        $starter = BoardStarters::get($key);
        expect($starter)->not->toBeNull();
        saveBoard($user, array_map(fn ($widget) => $widget->toArray(), $starter['widgets']), $starter['name'])->assertCreated();
        test()->get('https://localhost/reports/dashboards/new?from='.$key)->assertOk()->assertInertia(fn ($page) => $page->where('board.id', null)->has('board.widgets', count($starter['widgets'])));
    }
});

test('a copy is private and belongs to who made it; the owner deletes, nobody else', function (): void {
    $tenant = activateTenant(createTenant());
    $owner = grantPermissions(User::factory()->create(), BUILDER);
    $other = grantPermissions(User::factory()->create(), BUILDER);
    $id = saveBoard($owner, [boardWidget(['type' => 'kpi_card', 'metrics' => ['tickets.created']])])->json('id');
    test()->putJson("https://localhost/reports/dashboards/{$id}/sharing", ['version' => 1, 'sharing' => 'tenant'])->assertOk();

    $copy = test()->actingAs($other, 'staff')->postJson("https://localhost/reports/dashboards/{$id}/copy")->assertCreated()->json('id');
    test()->putJson("https://localhost/reports/dashboards/{$id}", ['version' => 2, 'name' => 'Mine now', 'widgets' => []])->assertStatus(403)->assertJsonPath('reason', 'not_yours');
    test()->putJson("https://localhost/reports/dashboards/{$id}/sharing", ['version' => 2, 'sharing' => 'private'])->assertStatus(403);
    test()->deleteJson("https://localhost/reports/dashboards/{$id}")->assertNotFound();
    test()->actingAs($owner, 'staff')->get("https://localhost/reports/dashboards/{$copy}")->assertNotFound();

    test()->deleteJson("https://localhost/reports/dashboards/{$id}")->assertOk();
    test()->get("https://localhost/reports/dashboards/{$id}")->assertNotFound();
    test()->deleteJson("https://localhost/reports/dashboards/{$id}")->assertNotFound();

    bindTenant($tenant);
    expect(DB::table('report_dashboards')->where('id', $id)->whereNotNull('deleted_at')->exists())->toBeTrue()
        ->and(boardAudits('report.dashboard.deleted'))->toEqual([[$id, ['name' => 'Night shift board', 'sharing' => 'tenant', 'screens' => 0]]])
        ->and(boardAudits('report.dashboard.shared'))->toEqual([[$id, ['from' => 'private', 'to' => 'tenant', 'from_teams' => [], 'team_ids' => []]]])
        ->and(boardAudits('report.dashboard.created')[1])->toEqual([$copy, ['name' => __('reports_builder.copy_name', ['name' => 'Night shift board']), 'widgets' => 1, 'copied_from' => $id]]);
});

test('building and sharing each need their own right', function (): void {
    $tenant = activateTenant(createTenant());
    $reader = grantPermissions(User::factory()->create(), ['reports.view'], 'Reader');
    saveBoard($reader, [])->assertStatus(403)->assertJsonPath('permission', 'reports.dashboards.create');
    bindTenant($tenant);
    $builder = grantPermissions(User::factory()->create(), ['reports.view', 'reports.dashboards.create'], 'Builder');
    $id = saveBoard($builder, [])->assertCreated()->json('id');
    test()->putJson("https://localhost/reports/dashboards/{$id}/sharing", ['version' => 1, 'sharing' => 'tenant'])->assertStatus(403)->assertJsonPath('permission', 'reports.dashboards.share');
});

test('a wall page keeps the widgets it was given; without own pages the board is cut to what a wall can show', function (): void {
    $widgets = array_map(fn (array $widget) => App\Domain\Reports\Dashboards\BoardWidget::from($widget), [
        boardWidget(['type' => 'line'], 0, 0, 12, 4, 'top'), boardWidget(['type' => 'line'], 0, 8, 12, 4, 'low'), boardWidget(['type' => 'line'], 0, 4, 12, 4, 'middle'), // two of them fill a wall of eight rows
    ]);
    $ids = fn (array $pages): array => array_map(fn (array $page): array => [$page['name'], array_map(fn ($widget) => $widget->id, $page['widgets'])], $pages);

    expect($ids(TvConfig::from([])->turn($widgets, 'Board')))->toBe([['Board', ['top', 'middle']], ['Board', ['low']]])
        ->and($ids(TvConfig::from(['pages' => [['name' => 'SLA today', 'widgets' => ['low', 'gone']], ['name' => '', 'widgets' => ['top']], ['name' => 'Empty', 'widgets' => ['gone']]]])->turn($widgets, 'Board')))
        ->toBe([['SLA today', ['low']], ['Board', ['top']]]);
});
