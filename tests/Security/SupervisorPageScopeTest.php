<?php

declare(strict_types=1);

use App\Domain\Ai\DecisionLog\WeeklyOutputs;
use App\Domain\Ai\Rg\RgCalibration;
use App\Domain\Ai\Supervisor\AnomalyScan;
use App\Domain\Ai\Supervisor\SupervisorLog;
use App\Domain\Customers\Merge\CustomerMerge;
use App\Domain\Org\Seeding\OrganizationSeeder;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Rbac\Scopes\MembershipSource;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| Doc 03 FR-03 (customers and tickets scope), Doc 15 SEC-05, Doc 09 FR-17/FR-20 — /admin/ai/supervisor
|--------------------------------------------------------------------------
| The review list and its numbers follow the viewer's customers scope, from one source. A sentiment
| alert about a conversation outside the tickets scope stays, without its details. Scope All sees
| everything, as before.
*/

/**
 * @param  list<string>  $drop  permission keys this viewer does NOT hold
 * @param  string|null  $tickets  the tickets level, when it is not the customers level
 */
function supervisorPageViewer(string $level, array $drop = [], ?string $tickets = null): User
{
    $keys = array_values(array_diff(['ai.decisions.view', 'customers.view', 'customers.rg_flag.view', 'tickets.view'], $drop));
    $role = Role::query()->firstOrCreate(['name' => 'Supervisor '.$level.' '.$tickets.' '.count($keys)], [
        'color' => 'role-agent', 'permissions' => $keys, 'scopes' => $level === 'none' ? [] : ['customers' => $level, 'tickets' => $tickets ?? $level],
    ]);
    $viewer = User::factory()->create();
    $viewer->forceFill(['role_id' => $role->getKey()])->save();
    app(App\Support\Rbac\CapabilityCacheInvalidator::class)->forgetUser($viewer);

    return $viewer;
}

/** @return array{tenant: Tenant, id: string, mine: string, other: string} "mine" is the department every viewer of this test reaches */
function supervisorPageScene(): array
{
    $tenant = createTenant();
    app(OrganizationSeeder::class)->seed();
    activateTenant($tenant);
    $mine = (string) DB::table('departments')->where('slug', 'payments')->value('id');
    app()->instance(MembershipSource::class, new class($mine) implements MembershipSource
    {
        public function __construct(private readonly string $department) {}

        public function teamIdsFor(User $user): array
        {
            return [];
        }

        public function departmentIdsFor(User $user): array
        {
            return [$this->department];
        }

        public function teamReachDepartmentIdsFor(User $user): array
        {
            return [$this->department];
        }
    });

    return ['tenant' => $tenant, 'id' => $tenant->identifier(), 'mine' => $mine, 'other' => (string) DB::table('departments')->where('slug', 'deposits')->value('id')];
}

/** @param array<string, mixed>|null $ticket null = a customer with no ticket */
function supervisorPageCustomer(string $tenantId, ?array $ticket): string
{
    $id = enforcedCustomer($tenantId, '2026-06-01 10:00:00+00');
    if ($ticket !== null) {
        inboxTicketRow($tenantId, anotherConversation($tenantId, 'sup-'.Str::random(8), $id), 'open', $ticket);
    }

    return $id;
}

/** The database gives the time (the app may not write it), so the fires are as old as their order here: first = oldest. */
function supervisorPageFire(string $tenantId, string $customerId, bool $cleared = false, ?string $decision = null): void
{
    $row = static fn (string $action, string $source, ?string $actor): array => [
        'id' => (string) Str::uuid7(), 'tenant_id' => $tenantId, 'customer_id' => $customerId, 'action' => $action, 'source' => $source, 'actor_id' => $actor, 'reason' => '[FIXTURE] reason',
        'excerpt_ref' => $decision === null ? null : json_encode(['decision_id' => $decision]),
    ];
    DB::table('rg_flag_history')->insert($row('set', 'ai', null));
    if ($cleared) {
        DB::table('rg_flag_history')->insert($row('cleared', 'staff', User::factory()->create()->identifier()));
    }
}

/** One very-negative alert about a new conversation that has these tickets, the oldest first. @param list<array<string, mixed>> $tickets */
function supervisorPageAlert(string $tenantId, array $tickets, ?string $intent = 'fixture_intent'): string
{
    $conversation = anotherConversation($tenantId, 'sup-'.Str::random(8), enforcedCustomer($tenantId, '2026-06-01 10:00:00+00'));
    foreach ($tickets as $i => $ticket) {
        $last = $i === count($tickets) - 1;
        inboxTicketRow($tenantId, $conversation, $last ? 'open' : 'closed', $ticket);
    }
    app(SupervisorLog::class)->write('anomaly_scan', 'sentiment_watch', ['sentiment' => -2, 'intent' => $intent], $conversation->identifier());

    return $conversation->identifier();
}

/** @param array{tenant: Tenant} $s @return array<string, mixed> the props of the page */
function supervisorPage(array $s, User $viewer): array
{
    $props = [];
    test()->actingAs($viewer, 'staff')->get('https://localhost/admin/ai/supervisor')->assertOk()
        ->assertInertia(function ($page) use (&$props) {
            $props = $page->toArray()['props'];

            return $page;
        });
    bindTenant($s['tenant']);

    return $props;
}

it('a viewer below scope All gets the customers of the own scope: the list and the numbers come from the same rows', function (string $level) {
    $s = supervisorPageScene();
    $viewer = supervisorPageViewer($level);
    $in = supervisorPageCustomer($s['id'], ['assignee_id' => $viewer->identifier(), 'department_id' => $s['mine']]);
    $out = supervisorPageCustomer($s['id'], ['department_id' => $s['other']]);
    $lonely = supervisorPageCustomer($s['id'], null);
    supervisorPageFire($s['id'], $in, cleared: true);
    supervisorPageFire($s['id'], $in, cleared: true);
    supervisorPageFire($s['id'], $out);
    supervisorPageFire($s['id'], $lonely);

    $props = supervisorPage($s, $viewer);

    expect(array_column($props['rg']['items'], 'customer_id'))->toBe([$in, $in])
        ->and($props['rg']['fires'])->toBe(2)->and($props['rg']['cleared'])->toBe(2)->and($props['rg']['kept'])->toBe(0)
        ->and((float) $props['rg']['precision'])->toBe(0.0)
        ->and($props['rg']['scoped'])->toBeTrue()
        ->and(json_encode($props['rg']))->not->toContain($out)->not->toContain($lonely);
})->with(['Own', 'Team', 'Dept']);

it('SAFETY: scope All keeps every flagged customer, also one with NO ticket, in the same order and with the same numbers as the company-wide source', function () {
    $s = supervisorPageScene();
    $viewer = supervisorPageViewer('All');
    $held = supervisorPageCustomer($s['id'], ['department_id' => $s['mine']]);
    $lonely = supervisorPageCustomer($s['id'], null);
    supervisorPageFire($s['id'], $held, cleared: true);
    supervisorPageFire($s['id'], $lonely);

    $rg = supervisorPage($s, $viewer)['rg'];

    expect(array_column($rg['items'], 'customer_id'))->toBe([$lonely, $held])
        ->and(array_column($rg['items'], 'customer_id'))->toBe(array_column(app(RgCalibration::class)->reviewQueue(), 'customer_id'))
        ->and([$rg['fires'], $rg['cleared'], $rg['kept'], $rg['precision'], $rg['scoped']])->toBe([2, 1, 1, 0.5, false])
        ->and(array_column(app(WeeklyOutputs::class)->rgPrecisionQueue(), 'customer_id'))->toBe([$lonely, $held]);   // the weekly output is company-wide
});

it('the scope is applied BEFORE the cut: newer fires outside the scope do not push the viewer\'s own customers off the list', function () {
    $s = supervisorPageScene();
    $viewer = supervisorPageViewer('Own');
    $in = supervisorPageCustomer($s['id'], ['assignee_id' => $viewer->identifier()]);
    supervisorPageFire($s['id'], $in);
    $out = supervisorPageCustomer($s['id'], ['department_id' => $s['other']]);
    for ($i = 0; $i < 101; $i++) {   // newer, and more than the 100 rows the source reads
        supervisorPageFire($s['id'], $out);
    }

    $rg = supervisorPage($s, $viewer)['rg'];

    expect(array_column($rg['items'], 'customer_id'))->toBe([$in])->and($rg['fires'])->toBe(1);
});

it('a merged customer is listed for a viewer who may see the survivor, as at the customer doors', function () {
    $s = supervisorPageScene();
    $viewer = supervisorPageViewer('Own');
    $survivor = supervisorPageCustomer($s['id'], ['assignee_id' => $viewer->identifier()]);
    $middle = supervisorPageCustomer($s['id'], null);
    $first = supervisorPageCustomer($s['id'], null);
    supervisorPageFire($s['id'], $first);
    expect(supervisorPage($s, $viewer)['rg']['items'])->toBe([]);

    $admin = grantAllPermissions(User::factory()->create());
    app(CustomerMerge::class)->execute($middle, $first, [], 'fixture merge one', $admin->identifier());
    app(CustomerMerge::class)->execute($survivor, $middle, [], 'fixture merge two', $admin->identifier());

    expect(supervisorPage($s, $viewer)['rg']['items'])->toHaveCount(1);
});

it('a role with no customers scope gets an empty list that says it is the scope; a person without the key gets no list at all', function () {
    $s = supervisorPageScene();
    supervisorPageFire($s['id'], supervisorPageCustomer($s['id'], null));

    $rg = supervisorPage($s, supervisorPageViewer('none'))['rg'];
    expect($rg['items'])->toBe([])->and($rg['fires'])->toBe(0)->and($rg['precision'])->toBeNull()->and($rg['scoped'])->toBeTrue()
        ->and(supervisorPage($s, supervisorPageViewer('All', drop: ['customers.rg_flag.view']))['rg'])->toBeNull();
});

it('the texts for a list that follows the scope exist in English and Amharic and are not the company-wide ones', function () {
    foreach (['en', 'am'] as $locale) {
        foreach (['rg_scoped', 'rg_empty_scoped', 'pending_n_scoped', 'sentiment_hidden', 'sentiment_hidden_plain', 'holder_hidden'] as $key) {
            expect(trans()->hasForLocale('ai.backoffice.'.$key, $locale))->toBeTrue("{$locale}: {$key}");
        }
        expect(__('ai.backoffice.rg_empty_scoped', [], $locale))->not->toBe(__('ai.backoffice.rg_empty', [], $locale))
            ->and(__('ai.backoffice.pending_n_scoped', [], $locale))->not->toBe(__('ai.backoffice.pending_n', [], $locale))->toContain(':n')
            ->and(__('ai.backoffice.holder_hidden', [], $locale))->not->toBe(__('ai.backoffice.holder_none', [], $locale));
    }
});

it('a sentiment alert outside the tickets scope stays, without holder, link and details; inside the scope and for scope All it is complete', function (string $level) {
    $s = supervisorPageScene();
    $viewer = supervisorPageViewer($level);
    $holder = User::factory()->create(['name' => 'Fixture Holder Person']);
    $alert = function (array $ticket) use ($s): string {
        $conversation = anotherConversation($s['id'], 'sup-'.Str::random(8), enforcedCustomer($s['id'], '2026-06-01 10:00:00+00'));
        inboxTicketRow($s['id'], $conversation, 'open', $ticket);
        app(SupervisorLog::class)->write('anomaly_scan', 'sentiment_watch', ['sentiment' => -2, 'intent' => 'fixture_intent'], $conversation->identifier());

        return $conversation->identifier();
    };
    $in = $alert(['assignee_id' => $viewer->identifier(), 'department_id' => $s['mine']]);
    $out = $alert(['assignee_id' => $holder->identifier(), 'department_id' => $s['other']]);

    [$hidden, $shown] = supervisorPage($s, $viewer)['feed'];
    expect($shown['conversation_id'])->toBe($in)->and($shown['holder'])->toBe($viewer->name)->and($shown['body'])->toContain('fixture_intent');
    expect($hidden['conversation_id'])->toBeNull()->and($hidden['holder'])->toBeNull()
        ->and($hidden['body'])->toBe(__('ai.backoffice.sentiment_hidden', ['department' => 'Deposits']))
        ->and($hidden['title'])->toBe($shown['title'])
        ->and(json_encode($hidden))->not->toContain($out)->not->toContain('Fixture Holder Person')->not->toContain('fixture_intent');

    [$all] = supervisorPage($s, supervisorPageViewer('All'))['feed'];
    expect($all['conversation_id'])->toBe($out)->and($all['holder'])->toBe('Fixture Holder Person')->and($all['body'])->toContain('fixture_intent');
})->with(['Own', 'Team', 'Dept']);

it('a QA pre-score row of a ticket outside the tickets scope is absent, and it is left out BEFORE the cut; scope All sees both', function (string $level) {
    $s = supervisorPageScene();
    $viewer = supervisorPageViewer($level);
    $score = function (array $ticket, int $times = 1) use ($s): string {
        $conversation = anotherConversation($s['id'], 'sup-'.Str::random(8), enforcedCustomer($s['id'], '2026-06-01 10:00:00+00'));
        [$row] = inboxTicketRow($s['id'], $conversation, 'resolved', $ticket);
        for ($i = 0; $i < $times; $i++) {
            app(SupervisorLog::class)->write('qa_prescore', 'qa_prescore', ['score' => 71, 'flags' => []], null, $row->identifier());
        }

        return $row->identifier();
    };
    $in = $score(['assignee_id' => $viewer->identifier(), 'department_id' => $s['mine']]);
    $out = $score(['department_id' => $s['other']], times: 61);   // newer, and more than the 60 rows the page reads

    $props = supervisorPage($s, $viewer);
    expect(array_column($props['qa'], 'ticket_id'))->toBe([$in])->and(json_encode($props))->not->toContain($out);
    expect(array_column(supervisorPage($s, supervisorPageViewer('All'))['qa'], 'ticket_id'))->toContain($out);
})->with(['Own', 'Team', 'Dept']);

it('the daily digest is the viewer\'s own, the newest one; the digest of another person is never shown', function () {
    $s = supervisorPageScene();
    [$viewer, $other, $without] = [supervisorPageViewer('Dept'), supervisorPageViewer('All'), supervisorPageViewer('Own')];
    $digest = static fn (User $for, string $line) => app(SupervisorLog::class)->write('daily_digest', 'daily_digest', ['recipient_id' => $for->identifier(), 'bullets' => ['- '.$line], 'source' => 'template'], language: 'en');
    $digest($viewer, 'old line of the viewer');
    $digest($viewer, 'new line of the viewer');
    $digest($other, 'line of another person');   // the newest digest of the company

    expect(supervisorPage($s, $viewer)['digest']['bullets'])->toBe(['- new line of the viewer'])
        ->and(supervisorPage($s, $other)['digest']['bullets'])->toBe(['- line of another person'])
        ->and(supervisorPage($s, $without)['digest'])->toBeNull();
});

it('the hidden alert names no department when the ticket has none, and never the department of the RG queue to a person without the RG key', function () {
    $s = supervisorPageScene();
    $rgDepartment = (string) DB::table('queues')->where('is_rg', true)->value('department_id');
    foreach ([null, $rgDepartment] as $department) {
        $conversation = anotherConversation($s['id'], 'sup-'.Str::random(8), enforcedCustomer($s['id'], '2026-06-01 10:00:00+00'));
        inboxTicketRow($s['id'], $conversation, 'open', ['department_id' => $department]);
        app(SupervisorLog::class)->write('anomaly_scan', 'sentiment_watch', ['sentiment' => -2, 'intent' => null], $conversation->identifier());
    }
    $plain = __('ai.backoffice.sentiment_hidden_plain');
    $rgName = json_decode((string) DB::table('departments')->where('id', $rgDepartment)->value('name'), true)['en'];

    expect($rgDepartment)->not->toBe('')
        ->and(array_column(supervisorPage($s, supervisorPageViewer('Own', drop: ['customers.rg_flag.view']))['feed'], 'body'))->toBe([$plain, $plain])
        ->and(array_column(supervisorPage($s, supervisorPageViewer('Own'))['feed'], 'body'))->toBe([__('ai.backoffice.sentiment_hidden', ['department' => $rgName]), $plain]);
});

it('the review list follows the CUSTOMERS scope and the alerts follow the TICKETS scope, when a role has two levels', function () {
    $s = supervisorPageScene();
    supervisorPageFire($s['id'], supervisorPageCustomer($s['id'], ['department_id' => $s['other']]));
    $conversation = supervisorPageAlert($s['id'], [['department_id' => $s['other']]]);

    $wideList = supervisorPage($s, supervisorPageViewer('All', tickets: 'Own'));
    expect($wideList['rg']['items'])->toHaveCount(1)->and($wideList['rg']['scoped'])->toBeFalse()->and($wideList['feed'][0]['conversation_id'])->toBeNull();

    $wideFeed = supervisorPage($s, supervisorPageViewer('Own', tickets: 'All'));
    expect($wideFeed['rg']['items'])->toBe([])->and($wideFeed['rg']['scoped'])->toBeTrue()->and($wideFeed['feed'][0]['conversation_id'])->toBe($conversation);
});

it('an alert about a conversation with NO ticket: hidden below scope All, complete for scope All', function (string $level) {
    $s = supervisorPageScene();
    $conversation = supervisorPageAlert($s['id'], []);

    [$hidden] = supervisorPage($s, supervisorPageViewer($level))['feed'];
    expect($hidden['conversation_id'])->toBeNull()->and($hidden['body'])->toBe(__('ai.backoffice.sentiment_hidden_plain'));
    [$all] = supervisorPage($s, supervisorPageViewer('All'))['feed'];
    expect($all['conversation_id'])->toBe($conversation)->and($all['body'])->toContain('fixture_intent')->toContain(__('ai.backoffice.holder_none'));
})->with(['Own', 'Team', 'Dept']);

it('an old ticket in scope opens the alert, but the holder is the holder of the NEWEST ticket: outside the scope the page says so and gives no name', function (string $level) {
    $s = supervisorPageScene();
    $viewer = supervisorPageViewer($level);
    $holder = User::factory()->create(['name' => 'Fixture Holder Person']);
    $conversation = supervisorPageAlert($s['id'], [
        ['assignee_id' => $viewer->identifier(), 'department_id' => $s['mine']],
        ['assignee_id' => $holder->identifier(), 'department_id' => $s['other']],
    ]);

    [$alert] = supervisorPage($s, $viewer)['feed'];
    expect($alert['conversation_id'])->toBe($conversation)->and($alert['holder'])->toBeNull()
        ->and($alert['body'])->toContain(__('ai.backoffice.holder_hidden'))->not->toContain($viewer->name)->not->toContain('Fixture Holder Person')->not->toContain(__('ai.backoffice.holder_none'));
    [$all] = supervisorPage($s, supervisorPageViewer('All'))['feed'];
    expect($all['holder'])->toBe('Fixture Holder Person');
})->with(['Own', 'Team', 'Dept']);

it('without the RG key an alert that a responsible-gaming message caused is absent; every other alert keeps its topic (Doc 08 BR-03)', function (string $level) {
    $s = supervisorPageScene();
    $viewer = supervisorPageViewer($level, drop: ['customers.rg_flag.view']);
    $ticket = ['department_id' => $s['mine'], 'assignee_id' => $viewer->identifier()];
    supervisorPageAlert($s['id'], [$ticket], intent: 'rg_risk');
    // The topic is another one, but the message behind the alert was one of these.
    $conversation = anotherConversation($s['id']);
    inboxTicketRow($s['id'], $conversation, 'open', $ticket);
    $chat = $conversation->identifier();
    $writer = app(App\Domain\Ai\DecisionLog\DecisionWriter::class);
    $writer->record(decisionFixture(['conversationId' => $chat, 'intent' => 'fixture_other', 'action' => 'rg_override', 'rgRisk' => 0.95, 'messageId' => $message = (string) Str::uuid7()]));
    $writer->flush();
    app(SupervisorLog::class)->write('anomaly_scan', 'sentiment_watch', ['sentiment' => -2, 'intent' => 'fixture_other'], $chat, messageId: $message);
    supervisorPageAlert($s['id'], [$ticket], intent: 'fixture_intent');

    $without = supervisorPage($s, $viewer)['feed'];
    expect($without)->toHaveCount(1)
        ->and($without[0]['body'])->toContain('fixture_intent')
        ->and($without[0]['conversation_id'])->not->toBeNull();

    $bodies = implode(' ', array_column(supervisorPage($s, supervisorPageViewer('All'))['feed'], 'body'));
    expect($bodies)->toContain('rg_risk')->toContain('fixture_other')->toContain('fixture_intent');
})->with(['All', 'Own']);

it('such an alert outside the tickets scope is absent too, not shown without details', function () {
    $s = supervisorPageScene();
    supervisorPageAlert($s['id'], [['department_id' => $s['other']]], intent: 'rg_risk');
    supervisorPageAlert($s['id'], [['department_id' => $s['other']]], intent: 'fixture_intent');

    expect(supervisorPage($s, supervisorPageViewer('Own', drop: ['customers.rg_flag.view']))['feed'])->toHaveCount(1)
        ->and(supervisorPage($s, supervisorPageViewer('Own'))['feed'])->toHaveCount(2);
});

it('such alerts are taken out BEFORE the cut: sixty newer ones do not empty the feed', function () {
    $s = supervisorPageScene();
    supervisorPageAlert($s['id'], [[]], intent: 'fixture_intent');
    for ($i = 0; $i < 61; $i++) {   // newer, and more than the 60 rows the feed reads
        app(SupervisorLog::class)->write('anomaly_scan', 'sentiment_watch', ['sentiment' => -2, 'intent' => 'rg_risk']);
    }

    expect(supervisorPage($s, supervisorPageViewer('All', drop: ['customers.rg_flag.view']))['feed'])->toHaveCount(1);
});

it('a listed customer keeps the row, but the link to a conversation outside the tickets scope is not given', function (string $level) {
    $s = supervisorPageScene();
    $viewer = supervisorPageViewer($level);
    $customer = supervisorPageCustomer($s['id'], ['assignee_id' => $viewer->identifier(), 'department_id' => $s['mine']]);
    $inside = (string) DB::table('tickets')->where('customer_id', $customer)->value('conversation_id');
    $outside = anotherConversation($s['id'], 'sup-'.Str::random(8), $customer);
    inboxTicketRow($s['id'], $outside, 'open', ['department_id' => $s['other']]);
    foreach ([$inside, $outside->identifier()] as $conversation) {
        supervisorPageFire($s['id'], $customer, decision: app(SupervisorLog::class)->write('anomaly_scan', 'fixture', [], $conversation));
    }

    expect(array_column(supervisorPage($s, $viewer)['rg']['items'], 'conversation_id', 'fired_at'))->toHaveCount(2)
        ->and(array_column(supervisorPage($s, $viewer)['rg']['items'], 'conversation_id'))->toBe([null, $inside])
        ->and(array_column(supervisorPage($s, supervisorPageViewer('All'))['rg']['items'], 'conversation_id'))->toBe([$outside->identifier(), $inside]);
})->with(['Own', 'Team', 'Dept']);

it('the page shows each viewer the own list of a scan, and an old digest that tells of it only with the key', function (): void {
    $s = supervisorPageScene();
    $log = app(SupervisorLog::class);
    $alert = static fn (string $intent): array => ['kind' => 'intent', 'intent' => $intent, 'current' => 9, 'baseline' => 0.0, 'delta_pct' => null, 'since' => '10:00'];
    $log->write('anomaly_scan', 'anomaly_scan', ['alerts' => [$alert('rg_risk'), $alert('deposits')], AnomalyScan::WITHOUT_RG => [$alert('withdrawals')]]);
    // A scan from before the second list: only its alerts about one ordinary topic are shown without the key.
    $log->write('anomaly_scan', 'anomaly_scan', ['alerts' => [$alert('rg_risk'), $alert('bonuses'), ['kind' => 'volume', 'intent' => null] + $alert('x')]]);
    [$with, $without] = [supervisorPageViewer('All'), supervisorPageViewer('All', ['customers.rg_flag.view'])];
    foreach ([$with, $without] as $viewer) {
        $log->write('daily_digest', 'daily_digest', ['recipient_id' => $viewer->identifier(), 'bullets' => ['- 3 flags'], 'source' => 'template', 'facts' => ['rg_fires' => 3]], language: 'en');
    }

    $shown = json_encode(supervisorPage($s, $with)['feed']);
    expect($shown)->toContain('rg_risk')->toContain('deposits')->toContain('bonuses')->not->toContain('withdrawals');
    $page = supervisorPage($s, $without);
    expect(json_encode($page['feed']))->toContain('withdrawals')->toContain('bonuses')->not->toContain('rg_risk')->not->toContain('deposits')
        ->and($page['feed'])->toHaveCount(2)
        ->and($page['digest'])->toBeNull()
        ->and($page['t']['digest_empty'])->toBe('There is no digest to show now. The next one comes in the morning.')
        ->and(supervisorPage($s, $with)['t']['digest_empty'])->not->toBe(__('ai.backoffice.digest_next'))
        ->and(supervisorPage($s, $with)['digest']['bullets'])->toBe(['- 3 flags']);

    $log->write('daily_digest', 'daily_digest', ['recipient_id' => $without->identifier(), 'bullets' => ['- 5 tickets'], 'source' => 'template', 'facts' => ['tickets_created' => 5]], language: 'en');
    expect(supervisorPage($s, $without)['digest']['bullets'])->toBe(['- 5 tickets']);
});
