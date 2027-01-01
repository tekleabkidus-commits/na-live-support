<?php

declare(strict_types=1);

use App\Domain\Reports\Dashboards\TvToken;
use App\Domain\Reports\Store\Filler;
use App\Domain\Reports\Store\Projector;
use App\Models\Role;
use App\Models\User;
use App\Support\Rbac\CapabilityCacheInvalidator;
use Database\Seeders\Support\ReportWorld;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

/*
 | Doc 15 FR-12, SEC-04, US-05, BR-04, AC-04, H-29; design B5-D01 … D06: a wall is a link that only shows. These tests read
 | it as a stranger in the corridor would: nobody is signed in.
 */

const WALL = ['reports.view', 'reports.dashboards.create', 'reports.dashboards.share', 'reports.agents.individual', 'reports.supervisor.live'];

/** @param list<array<string, mixed>> $widgets */
function wallBoard(User $user, array $widgets = []): string
{
    return test()->actingAs($user, 'staff')->postJson('https://localhost/reports/dashboards', ['name' => 'Ops board', 'widgets' => $widgets, 'ask' => ['preset' => 'last_90_days']])->assertCreated()->json('id');
}

/** @return array{id: string, url: string, expires_at: string} */
function openWall(User $user, ?string $board, int $days = 7): array
{
    return test()->actingAs($user, 'staff')->postJson('https://localhost/reports/walls', ['dashboard_id' => $board, 'label' => 'Ops room', 'days' => $days])->assertCreated()->json();
}

/** A stranger: no session, no cookie, no company bound. */
function stranger(string $url): TestResponse
{
    auth('staff')->forgetUser();
    app('session')->flush();
    test()->flushSession();

    return test()->getJson($url);
}

/** What a dead link answers, without the parts that change with every request. */
function deadPage(TestResponse $response): array
{
    $page = json_decode((string) (str_contains((string) $response->getContent(), 'application/json">') ? str($response->getContent())->after('application/json">')->before('</script>') : $response->getContent()), true);
    expect($page)->toBeArray();

    return [$response->getStatusCode(), array_diff_key($page['props'] ?? $page, ['trace_id' => 1])];
}

test('a wall shows the board without anybody’s figures, though its maker may see them (US-05, AC-04)', function (): void {
    $tenant = activateTenant(createTenant());
    $w = new ReportWorld($tenant->identifier());
    $boss = grantPermissions(User::factory()->create(), WALL);
    commitFixtures();
    try {
        [$department, $queue] = $w->department('Payments', 4);
        $w->ticket($w->day(0, '09:00:00'), $w->chat($w->customer('One')), ['department_id' => $department])->waits($w->day(0, '09:00:00'), $queue)->assigned($w->day(0, '09:01:00'), $boss->identifier())->resolved($w->day(0, '09:30:00'), $boss->identifier())->save();
        bindTenant($tenant);
        app(Filler::class)->fill();
        app(Projector::class)->drain();
        $people = ['type' => 'leaderboard', 'metrics' => ['tickets.resolved'], 'by' => ['agent']];
        $board = wallBoard($boss, [
            ['id' => 'sum', 'x' => 0, 'y' => 0, 'w' => 3, 'h' => 2, 'spec' => ['type' => 'kpi_card', 'metrics' => ['tickets.resolved']]],
            ['id' => 'people', 'x' => 3, 'y' => 0, 'w' => 4, 'h' => 5, 'spec' => $people + ['title' => 'Agent leaderboard']],
            ['id' => 'one', 'x' => 7, 'y' => 0, 'w' => 3, 'h' => 2, 'spec' => ['type' => 'kpi_card', 'metrics' => ['tickets.resolved'], 'filters' => ['agent' => [$boss->identifier()]]]],
        ]);
        expect(test()->getJson("https://localhost/reports/dashboards/{$board}/panels")->json('panels.people.state'))->toBe('ok'); // signed in, the maker sees it

        $wall = openWall($boss, $board);
        $answer = stranger($wall['url'].'/numbers')->assertOk();
        expect($answer->json('state'))->toBe('on')
            ->and($answer->json('panels.sum.metrics.0.total.value'))->toEqual(1)
            ->and(array_map(fn (array $panel): string => $panel['state'], $answer->json('panels')))->toBe(['sum' => 'ok', 'people' => 'restricted', 'one' => 'restricted'])
            ->and($answer->json('wall.pages.0.name'))->toBe('Ops board')
            ->and($answer->getContent())->not->toContain($boss->identifier())->not->toContain($boss->name)->not->toContain($boss->email);
        expect(stranger($wall['url'])->assertOk()->getContent())->not->toContain($boss->identifier())->not->toContain(e($boss->name));
    } finally {
        cleanupTenants([$tenant->identifier()]);
    }
});

test('the wall has no session, no cookie and is kept in no cache', function (): void {
    activateTenant(createTenant());
    $boss = grantPermissions(User::factory()->create(), WALL);
    $wall = openWall($boss, wallBoard($boss));
    foreach ([$wall['url'], $wall['url'].'/numbers'] as $url) {
        $answer = stranger($url)->assertOk();
        expect($answer->headers->getCookies())->toBe([])
            ->and($answer->headers->get('Cache-Control'))->toContain('no-store')
            ->and($answer->headers->get('X-Robots-Tag'))->toContain('noindex')
            ->and($answer->headers->get('X-Frame-Options'))->toBe('DENY')
            ->and($answer->headers->get('Content-Security-Policy'))->toContain("default-src 'self'");
    }
});

test('only the hash of the link is stored, and the link is given once', function (): void {
    $tenant = activateTenant(createTenant());
    $boss = grantPermissions(User::factory()->create(), WALL);
    $board = wallBoard($boss);
    $wall = openWall($boss, $board);
    $token = basename($wall['url']);

    bindTenant($tenant);
    $row = DB::table('report_tv_screens')->where('id', $wall['id'])->first();
    expect($row->token_hash)->toBe(hash('sha256', $token))
        ->and(json_encode($row))->not->toContain($token)
        ->and((new DateTimeImmutable($row->expires_at))->getTimestamp() - (new DateTimeImmutable($row->created_at))->getTimestamp())->toBe(7 * 86400);
    $audit = DB::table('audit_log')->where('action_key', 'report.tv.opened')->sole();
    expect($audit->entity_id)->toBe($wall['id'])->and($audit->payload)->toContain($board)->not->toContain($token)->not->toContain($row->token_hash);
    expect(test()->actingAs($boss, 'staff')->getJson('https://localhost/reports/walls')->assertOk()->getContent())->toContain($wall['id'])->not->toContain($token)->not->toContain($row->token_hash);
});

test('an unknown, a forged, an ended and an expired link get one and the same answer', function (): void {
    $tenant = activateTenant(createTenant());
    $boss = grantPermissions(User::factory()->create(), WALL);
    $board = wallBoard($boss);
    [$ended, $old, $good] = [openWall($boss, $board), openWall($boss, $board), openWall($boss, $board)];
    test()->deleteJson('https://localhost/reports/walls/'.$ended['id'])->assertOk();
    test()->deleteJson('https://localhost/reports/walls/'.$ended['id'])->assertNotFound();
    commitFixtures(); // when a link runs out was settled when it was made: the application cannot change it, so the test asks the platform
    try {
        DB::connection('pgsql_platform')->table('report_tv_screens')->where('id', $old['id'])->update(['expires_at' => DB::raw("clock_timestamp() - interval '1 second'")]);

        $token = basename($good['url']);
        $dead = [
            'ended' => $ended['url'], 'expired' => $old['url'],
            'never made, well signed' => 'https://localhost/reports/tv/'.TvToken::mint($tenant->identifier()),
            'one letter changed' => 'https://localhost/reports/tv/'.($token[0] === 'A' ? 'B' : 'A').substr($token, 1),
            'the last letter changed' => 'https://localhost/reports/tv/'.substr($token, 0, 60).($token[60] === 'A' ? 'B' : 'A').substr($token, 61),
            'nonsense' => 'https://localhost/reports/tv/hello',
            'a company nobody has' => 'https://localhost/reports/tv/'.TvToken::mint('01900000-0000-7000-8000-000000000000'),
        ];
        // a link nobody here made does not even say which company to look in
        foreach (['one letter changed', 'the last letter changed', 'nonsense'] as $name) {
            expect(TvToken::tenant(basename($dead[$name])))->toBeNull($name);
        }
        expect(TvToken::tenant($token))->toBe($tenant->identifier());
        $counted = 0;
        Event::listen(MessageLogged::class, static function (MessageLogged $log) use (&$counted, $token): void {
            $counted += ($log->context['metric'] ?? null) === 'reports.tv.dead_link' && ! str_contains((string) json_encode($log->context), $token) ? 1 : 0;
        });
        $answers = [];
        foreach ($dead as $name => $url) {
            $answers[$name] = [deadPage(stranger($url)), deadPage(stranger($url.'/numbers'))];
        }
        foreach ($answers as $name => $answer) {
            expect($answer)->toBe($answers['ended'], $name)->and($answer[0][0])->toBe(404)->and($answer[1][0])->toBe(404);
        }
        expect($answers['ended'][0][1]['state'])->toBe('gone')->and($counted)->toBe(2 * count($dead));
        stranger($good['url'])->assertOk(); // the others did not take the good one with them

        bindTenant($tenant);
        expect(DB::table('audit_log')->where('action_key', 'report.tv.revoked')->pluck('entity_id')->all())->toBe([$ended['id']]);
    } finally {
        cleanupTenants([$tenant->identifier()]);
    }
});

test('the wall goes dark when its maker may not show it any more', function (Closure $change): void {
    $tenant = activateTenant(createTenant());
    $boss = grantPermissions(User::factory()->create(), WALL);
    $friend = grantPermissions(User::factory()->create(), WALL);
    $board = wallBoard($boss);
    test()->putJson("https://localhost/reports/dashboards/{$board}/sharing", ['version' => 1, 'sharing' => 'tenant'])->assertOk();
    $wall = openWall($friend, $board);
    expect(stranger($wall['url'].'/numbers')->json('state'))->toBe('on');

    bindTenant($tenant);
    $change($friend, $boss, $board);
    app(CapabilityCacheInvalidator::class)->forgetUser($friend);

    stranger($wall['url'].'/numbers')->assertOk()->assertExactJson(['state' => 'off']);
    stranger($wall['url'])->assertOk()->assertInertia(fn ($page) => $page->component('Reports/Tv', shouldExist: false)->where('state', 'off')->missing('wall'));
})->with([
    'disabled' => [fn (User $friend) => $friend->forceFill(['disabled_at' => '2026-01-01 00:00:00'])->save()],
    'no right to reports' => [fn (User $friend) => Role::query()->whereKey($friend->role_id)->firstOrFail()->forceFill(['permissions' => ['tickets.view']])->save()],
    'only their own numbers left' => [fn (User $friend) => Role::query()->whereKey($friend->role_id)->firstOrFail()->forceFill(['scopes' => ['reports' => 'Own']])->save()],
    'the board is no longer shared' => [fn (User $friend, User $boss, string $board) => DB::table('report_dashboards')->where('id', $board)->update(['sharing' => 'private'])],
]);

test('deleting the board ends its walls', function (): void {
    $tenant = activateTenant(createTenant());
    $boss = grantPermissions(User::factory()->create(), WALL);
    $board = wallBoard($boss);
    $wall = openWall($boss, $board);
    test()->deleteJson('https://localhost/reports/dashboards/'.$board)->assertOk();
    stranger($wall['url'])->assertNotFound();
    bindTenant($tenant);
    expect(json_decode(DB::table('audit_log')->where('action_key', 'report.dashboard.deleted')->value('payload'), true)['screens'])->toBe(1);
});

test('nothing in the product can be changed with a wall’s token', function (): void {
    activateTenant(createTenant());
    $boss = grantPermissions(User::factory()->create(), WALL);
    $board = wallBoard($boss);
    $wall = openWall($boss, $board);
    $token = basename($wall['url']);

    // The two doors that take the token only read, and no other route has a place for one.
    $doors = array_values(array_filter(iterator_to_array(Route::getRoutes()), fn ($route): bool => str_starts_with($route->uri(), 'reports/tv/')));
    expect(array_map(fn ($route): array => [$route->uri(), $route->methods()], $doors))->toBe([['reports/tv/{token}', ['GET', 'HEAD']], ['reports/tv/{token}/numbers', ['GET', 'HEAD']]]);
    foreach (['post', 'put', 'patch', 'delete'] as $method) {
        test()->{$method.'Json'}($wall['url'])->assertStatus(405);
        test()->{$method.'Json'}($wall['url'].'/numbers')->assertStatus(405);
    }
    // As a bearer token, a header or a cookie it opens nothing.
    foreach ([['Authorization' => 'Bearer '.$token], ['X-Tenant-Key' => $token], ['X-Tenant-Key' => 'tv.'.$token], ['Cookie' => 'na_tenant_hint='.$token]] as $headers) {
        stranger('https://localhost/reports/dashboards')->assertRedirect('/login');
        test()->withHeaders($headers)->deleteJson('https://localhost/reports/dashboards/'.$board)->assertRedirect('/login');
        test()->withHeaders($headers)->getJson('https://localhost/reports/dashboards/'.$board.'/panels')->assertRedirect('/login');
    }
});

test('one company’s link shows that company only, and the next request starts empty', function (): void {
    $first = activateTenant(createTenant());
    $a = grantPermissions(User::factory()->create(), WALL);
    $wallA = openWall($a, wallBoard($a));
    $second = activateTenant(createTenant());
    $b = grantPermissions(User::factory()->create(), WALL);
    $boardB = wallBoard($b);
    test()->putJson("https://localhost/reports/dashboards/{$boardB}", ['version' => 1, 'name' => 'Second company', 'widgets' => [], 'ask' => ['preset' => 'today']])->assertOk();
    $wallB = openWall($b, $boardB);

    expect(stranger($wallA['url'].'/numbers')->json('wall.name'))->toBe('Ops board')
        ->and(stranger($wallB['url'].'/numbers')->json('wall.name'))->toBe('Second company')
        ->and(app(App\Support\Tenancy\TenantContext::class)->tenantIdOrNull())->toBeNull()
        ->and(TvToken::tenant(basename($wallA['url'])))->toBe($first->identifier())
        ->and(TvToken::tenant(basename($wallB['url'])))->toBe($second->identifier());
});

test('a suspended company’s walls are dark', function (): void {
    $tenant = activateTenant(createTenant());
    $boss = grantPermissions(User::factory()->create(), WALL);
    $wall = openWall($boss, wallBoard($boss));
    commitFixtures();
    try {
        suspendTenant($tenant);
        stranger($wall['url'])->assertNotFound();
    } finally {
        cleanupTenants([$tenant->identifier()]);
    }
});

test('the settings of the wall travel with the numbers: pages, rotation, contrast', function (): void {
    $tenant = activateTenant(createTenant());
    $boss = grantPermissions(User::factory()->create(), WALL);
    $card = ['type' => 'kpi_card', 'metrics' => ['tickets.created']];
    $board = wallBoard($boss, [['id' => 'a', 'x' => 0, 'y' => 0, 'w' => 3, 'h' => 2, 'spec' => $card], ['id' => 'b', 'x' => 3, 'y' => 0, 'w' => 3, 'h' => 2, 'spec' => $card]]);
    $wall = openWall($boss, $board);
    $before = stranger($wall['url'].'/numbers')->json('wall');
    expect([$before['rotation_seconds'], $before['refresh_seconds'], $before['high_contrast'], $before['theme'], count($before['pages'])])->toBe([20, 30, false, 'dark', 1]);

    $tv = ['rotation_seconds' => 60, 'refresh_seconds' => 10, 'high_contrast' => true, 'reduce_motion' => true, 'theme' => 'light', 'pages' => [['name' => 'SLA today', 'widgets' => ['b']], ['name' => 'Tickets', 'widgets' => ['a']]]];
    test()->actingAs($boss, 'staff')->putJson("https://localhost/reports/dashboards/{$board}/tv", ['version' => 1, 'tv' => ['pages' => [['name' => 'x', 'widgets' => ['stranger']]]] + $tv])->assertStatus(422)->assertJsonPath('reason', 'tv');
    test()->putJson("https://localhost/reports/dashboards/{$board}/tv", ['version' => 1, 'tv' => $tv])->assertOk()->assertJson(['version' => 2]);

    $second = stranger($wall['url'].'/numbers?page=1');
    expect($second->json('page'))->toBe(1)->and(array_keys($second->json('panels')))->toBe(['a'])
        ->and($second->json('wall.rotation_seconds'))->toBe(60)->and($second->json('wall.high_contrast'))->toBeTrue()->and($second->json('wall.reduce_motion'))->toBeTrue()->and($second->json('wall.theme'))->toBe('light')
        ->and(array_column($second->json('wall.pages'), 'name'))->toBe(['SLA today', 'Tickets'])
        ->and($second->json('wall.range.preset'))->toBe('last_90_days'); // the opening range is not lost by it
    expect(stranger($wall['url'].'/numbers?page=99')->json('page'))->toBe(0);
    bindTenant($tenant);
    expect(json_decode(DB::table('audit_log')->where('action_key', 'report.dashboard.updated')->value('payload'), true)['part'])->toBe('tv')
        ->and(DB::table('report_tv_screens')->where('id', $wall['id'])->value('last_seen_at'))->not->toBeNull();
});

test('who sees only their own numbers opens no wall, and the live floor needs its own right', function (): void {
    $tenant = activateTenant(createTenant());
    $own = grantPermissions(User::factory()->create(), WALL, 'Own only');
    Role::query()->where('name', 'Own only')->firstOrFail()->forceFill(['scopes' => ['reports' => 'Own']])->save();
    app(CapabilityCacheInvalidator::class)->forgetUser($own);
    $board = wallBoard($own->fresh());
    test()->postJson('https://localhost/reports/walls', ['dashboard_id' => $board, 'label' => 'x', 'days' => 7])->assertStatus(422)->assertJsonPath('reason', 'tv');

    bindTenant($tenant);
    $plain = grantPermissions(User::factory()->create(), ['reports.view', 'reports.dashboards.create'], 'No floor');
    test()->actingAs($plain, 'staff')->postJson('https://localhost/reports/walls', ['label' => 'x', 'days' => 7])->assertStatus(403)->assertJsonPath('permission', 'reports.supervisor.live');
    test()->postJson('https://localhost/reports/walls', ['dashboard_id' => wallBoard($plain), 'label' => 'x', 'days' => 3650])->assertStatus(422);
    test()->postJson('https://localhost/reports/walls', ['dashboard_id' => wallBoard($plain), 'label' => ' ', 'days' => 7])->assertStatus(422);

    bindTenant($tenant);
    $boss = grantPermissions(User::factory()->create(), WALL);
    $floor = openWall($boss, null);
    $wall = stranger($floor['url'].'/numbers')->assertOk();
    expect($wall->json('wall.name'))->toBe(__('reports_builder.starter.live_floor.name'))->and($wall->json('wall.pages.0.widgets.0.type'))->toBe('kpi_card');
});
