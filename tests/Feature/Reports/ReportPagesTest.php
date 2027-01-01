<?php

declare(strict_types=1);

use App\Domain\Reports\Pages\ReportBook;
use App\Domain\Reports\Registry\Dimensions;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 | Doc 15 FR-07, FR-09, §8; design B5-S04, B5-S05: the report pages as a person gets them — which of them open, for whom,
 | with which menu, and what the page remembers. The numbers themselves are proved in the metric tests.
 */

/** @param list<string> $permissions */
function pagesPerson(string $level, array $permissions): User
{
    $role = Role::query()->create(['name' => 'Pages '.Str::random(6), 'color' => 'role-agent', 'permissions' => $permissions, 'scopes' => ['tickets' => $level, 'conversations' => $level, 'customers' => $level, 'reports' => $level]]);
    $user = User::factory()->create();
    $user->forceFill(['role_id' => $role->getKey()])->save();

    return $user;
}

/** @return array<string, mixed> */
function pagesProps(Tenant $tenant, User $user, string $path): array
{
    $props = test()->actingAs($user, 'staff')->get('https://localhost'.$path)->assertOk()->viewData('page')['props'];
    bindTenant($tenant);

    return $props;
}

/** @param array<string, mixed> $body */
function pagesKeep(Tenant $tenant, User $user, string $family, array $body): TestResponse
{
    $answer = test()->actingAs($user, 'staff')->putJson('https://localhost/reports/preferences/'.$family, $body);
    bindTenant($tenant);

    return $answer;
}

/** @return array<string, list<string>> group → the keys of its links */
function pagesMenu(array $props): array
{
    $out = [];
    foreach ($props['report_nav']['groups'] ?? [] as $group) {
        $out[$group['key']] = array_column($group['links'], 'key');
    }

    return $out;
}

test('a page offers only filters that at least one of its numbers can follow (B5-F02, B5-F03)', function (): void {
    $book = app(ReportBook::class);
    expect($book->bar('platform'))->toBe([])
        ->and($book->bar('agent'))->toBe(ReportBook::FILTERS)
        ->and($book->bar('sla'))->toBe([...ReportBook::FILTERS, 'policy', 'stage'])
        ->and(array_slice($book->bar('sms'), -4))->toBe(['template', 'gateway', 'country', 'campaign']);
});

test('every family opens, with its panels, its filters and a title for each panel in both languages', function (string $family): void {
    $tenant = createTenant();
    $user = asTenant($tenant, fn (): User => pagesPerson('All', ['reports.view', 'reports.agents.individual']));
    activateTenant($tenant);
    bindTenant($tenant);

    $props = pagesProps($tenant, $user, '/reports/'.$family);
    $book = app(ReportBook::class);

    expect($props['family'])->toBe($family)
        ->and(array_keys($props['kpis']))->toBe(array_keys($book->kpis($family)))
        ->and(array_keys($props['panels']))->toBe(array_keys($book->panels($family)))
        ->and($props['filters'])->toBe($book->bar($family))
        ->and($props['ask']['preset'])->toBe('last_30_days')->and($props['ask']['compare'])->toBe('previous')
        ->and($props['scope'])->toBe('All')->and($props['pinned'])->toBeFalse();
    foreach (['en', 'am'] as $language) {
        $words = trans('reports_pages', [], $language);
        expect(Arr::get($words, "family.{$family}.title"))->toBeString();
        foreach (array_keys($props['panels']) as $panel) {
            expect(Arr::get($words, "page.{$family}.{$panel}.title"))->toBeString("{$language}: page.{$family}.{$panel}.title");
        }
    }
})->with(ReportBook::families(...));

test('every filter a page can show has a name in both languages', function (): void {
    foreach (['en', 'am'] as $language) {
        foreach ([...array_keys(Dimensions::COLUMNS), ...array_keys(Dimensions::FAMILY)] as $dimension) {
            expect(trans("reports_pages.filter.dim.{$dimension}", [], $language))->not->toBe("reports_pages.filter.dim.{$dimension}");
        }
    }
});

test('a page belongs to people who may see reports; the page of the platform to those who see the whole company', function (): void {
    $tenant = createTenant();
    [$none, $lead, $boss] = asTenant($tenant, fn (): array => [pagesPerson('All', ['tickets.view']), pagesPerson('Dept', ['reports.view']), pagesPerson('All', ['reports.view'])]);
    activateTenant($tenant);

    $this->actingAs($none, 'staff')->get('https://localhost/reports')->assertForbidden();
    $this->actingAs($none, 'staff')->get('https://localhost/reports/agent')->assertForbidden();
    $this->actingAs($lead, 'staff')->get('https://localhost/reports/agent')->assertOk();
    $this->actingAs($lead, 'staff')->get('https://localhost/reports/platform')->assertNotFound();
    $this->actingAs($boss, 'staff')->get('https://localhost/reports/platform')->assertOk();
    $this->actingAs($boss, 'staff')->get('https://localhost/reports/nothing-of-the-kind')->assertNotFound();
});

test('without the right to people’s figures there is no filter for agents (BR-04)', function (): void {
    $tenant = createTenant();
    $user = asTenant($tenant, fn (): User => pagesPerson('All', ['reports.view']));
    activateTenant($tenant);
    bindTenant($tenant);

    expect(pagesProps($tenant, $user, '/reports/agent')['filters'])->not->toContain('agent')->toContain('team');
});

test('a family’s own filters stand on its own page only (B5-F03)', function (): void {
    $tenant = createTenant();
    $user = asTenant($tenant, fn (): User => pagesPerson('All', ['reports.view']));
    activateTenant($tenant);
    bindTenant($tenant);

    expect(pagesProps($tenant, $user, '/reports/sms')['own_filters'])->toBe(['template', 'gateway', 'country', 'campaign'])
        ->and(pagesProps($tenant, $user, '/reports/sla')['own_filters'])->toBe(['policy', 'stage'])
        ->and(pagesProps($tenant, $user, '/reports/agent')['own_filters'])->toBe([]);
});

test('the filters are remembered per person and per report, and Reset forgets them (B5-F09)', function (): void {
    $tenant = createTenant();
    [$marta, $solomon, $queue] = asTenant($tenant, function (): array {
        $department = departmentFixture('Payments');

        return [pagesPerson('All', ['reports.view']), pagesPerson('All', ['reports.view']), (string) DB::table('queues')->where('department_id', $department)->value('id')];
    });
    activateTenant($tenant);
    bindTenant($tenant);

    pagesKeep($tenant, $marta, 'team', ['ask' => ['preset' => 'last_week', 'compare' => 'year', 'filters' => ['queue' => [$queue]]]])->assertOk();

    $back = pagesProps($tenant, $marta, '/reports/team');
    expect($back['ask']['preset'])->toBe('last_week')->and($back['ask']['compare'])->toBe('year')
        ->and((array) $back['ask']['filters'])->toBe(['queue' => [$queue]])
        ->and($back['chosen'][0]['dimension'])->toBe('queue')->and($back['chosen'][0]['id'])->toBe($queue)->and($back['chosen'][0]['deleted'])->toBeFalse()
        ->and(pagesProps($tenant, $marta, '/reports/sla')['ask']['preset'])->toBe('last_30_days')
        ->and(pagesProps($tenant, $solomon, '/reports/team')['ask']['preset'])->toBe('last_30_days');

    pagesKeep($tenant, $marta, 'team', ['ask' => ['preset' => 'last_30_days', 'compare' => 'previous', 'filters' => []]])->assertOk();
    expect((array) pagesProps($tenant, $marta, '/reports/team')['ask']['filters'])->toBe([]);
});

test('an address opens the same view; a broken or outdated one still opens the report', function (): void {
    $tenant = createTenant();
    $user = asTenant($tenant, fn (): User => pagesPerson('All', ['reports.view']));
    activateTenant($tenant);
    bindTenant($tenant);
    $gone = (string) Str::uuid7();

    $fixed = pagesProps($tenant, $user, '/reports/sla?preset=custom&from=2026-11-01&to=2026-11-30&compare=none&filters[priority][]=urgent');
    expect($fixed['ask'])->toMatchArray(['preset' => 'custom', 'from' => '2026-11-01', 'to' => '2026-11-30', 'compare' => 'none'])
        ->and((array) $fixed['ask']['filters'])->toBe(['priority' => ['urgent']]);

    foreach (['?preset=custom&from=2026-11-30&to=2026-11-01', '?preset=someday', '?filters[nonsense][]=x', '?filters[queue][]=not-an-id', '?compare=tomorrow'] as $broken) {
        expect(pagesProps($tenant, $user, '/reports/sla'.$broken)['ask']['preset'])->toBe('last_30_days', $broken);
    }

    // EC-11: a queue that is gone stays in the bar, marked, and is never dropped in silence
    $old = pagesProps($tenant, $user, '/reports/sla?preset=last_7_days&filters[queue][]='.$gone);
    expect((array) $old['ask']['filters'])->toBe(['queue' => [$gone]])->and($old['chosen'][0]['deleted'])->toBeTrue()->and($old['chosen'][0]['label'])->not->toBe('');
});

test('the menu holds the links a person may use, and no others (B5-S04)', function (): void {
    $tenant = createTenant();
    [$viewer, $lead, $boss, $none] = asTenant($tenant, fn (): array => [
        pagesPerson('Own', ['reports.view', 'tickets.view']),
        pagesPerson('Dept', ['reports.view', 'reports.supervisor.live', 'reports.export']),
        pagesPerson('All', ['reports.view', 'reports.supervisor.live', 'reports.export', 'reports.schedule', 'tickets.view', 'org.queues.manage']),
        pagesPerson('All', ['tickets.view']),
    ]);
    activateTenant($tenant);
    bindTenant($tenant);
    $families = array_values(array_diff(ReportBook::families(), ['platform']));

    $props = pagesProps($tenant, $viewer, '/reports');
    expect(pagesMenu($props))->toBe(['supervision' => ['home', 'dashboards', 'exports'], 'families' => $families])
        ->and($props['report_nav']['back']['href'])->toBe('/inbox');

    $props = pagesProps($tenant, $lead, '/reports');
    expect(pagesMenu($props))->toBe(['supervision' => ['live', 'home', 'dashboards', 'exports'], 'families' => $families])
        ->and($props['report_nav']['back'])->toBeNull();

    // B5-S04: Rescue stands under the live floor and opens the view of the inbox; the structure of the company comes last.
    $props = pagesProps($tenant, $boss, '/reports');
    expect(pagesMenu($props))->toBe(['supervision' => ['live', 'rescue', 'home', 'dashboards', 'exports', 'schedules', 'organization'], 'families' => ReportBook::families()])
        ->and(array_column($props['report_nav']['groups'][0]['links'], 'href', 'key'))->toMatchArray(['rescue' => '/inbox?view=rescue', 'organization' => '/admin/organization']);

    // the way in, from the pages around the reports
    $entry = ['entry' => ['href' => '/reports', 'label' => 'Reports']];
    expect(pagesProps($tenant, $boss, '/inbox')['report_nav'])->toBe($entry)
        ->and(pagesProps($tenant, $boss, '/admin/organization')['report_nav'])->toBe($entry)
        ->and(pagesProps($tenant, $none, '/inbox')['report_nav'])->toBeNull();
});

test('the menu lists one’s own dashboards, not those of a colleague', function (): void {
    $tenant = createTenant();
    [$marta, $solomon] = asTenant($tenant, function (): array {
        $people = [pagesPerson('All', ['reports.view']), pagesPerson('All', ['reports.view'])];
        foreach ([['Payments weekly', $people[0], null], ['Old board', $people[0], now()], ['Night shift', $people[1], null]] as [$name, $owner, $deleted]) {
            DB::table('report_dashboards')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $owner->tenantId(), 'owner_id' => $owner->identifier(), 'name' => $name, 'deleted_at' => $deleted]);
        }

        return $people;
    });
    activateTenant($tenant);
    bindTenant($tenant);
    $saved = static fn (array $props): array => array_column(collect($props['report_nav']['groups'])->firstWhere('key', 'saved')['links'] ?? [], 'label');

    expect($saved(pagesProps($tenant, $marta, '/reports')))->toBe(['Payments weekly'])
        ->and($saved(pagesProps($tenant, $solomon, '/reports')))->toBe(['Night shift']);
});

test('the home of an empty company opens and says that nothing was checked; pinned and recent are the person’s own', function (): void {
    $tenant = createTenant();
    [$marta, $solomon] = asTenant($tenant, fn (): array => [pagesPerson('Dept', ['reports.view']), pagesPerson('All', ['reports.view'])]);
    activateTenant($tenant);
    bindTenant($tenant);

    $home = pagesProps($tenant, $marta, '/reports');
    expect($home['health']['state'])->toBe('unchecked')->and($home['kept'])->toBe(['pinned' => [], 'recent' => []])
        ->and($home['families'])->not->toContain('platform')
        ->and(pagesProps($tenant, $solomon, '/reports')['families'])->toContain('platform');

    pagesProps($tenant, $marta, '/reports/sla');
    pagesProps($tenant, $marta, '/reports/ai');
    pagesKeep($tenant, $marta, 'sla', ['pinned' => true])->assertOk();
    expect(pagesProps($tenant, $marta, '/reports')['kept'])->toBe(['pinned' => ['sla'], 'recent' => ['ai', 'sla']])
        ->and(pagesProps($tenant, $solomon, '/reports')['kept'])->toBe(['pinned' => [], 'recent' => []])
        ->and(pagesProps($tenant, $marta, '/reports/sla')['pinned'])->toBeTrue();
});

test('a person who may open nothing but the reports starts there', function (): void {
    $tenant = createTenant();
    $user = asTenant($tenant, fn (): User => pagesPerson('All', ['reports.view']));
    activateTenant($tenant);

    $this->actingAs($user, 'staff')->get('https://localhost/')->assertRedirect('https://localhost/reports');
});
