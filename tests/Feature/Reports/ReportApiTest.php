<?php

declare(strict_types=1);

use App\Domain\Reports\Registry\MetricRegistry;
use App\Models\Role;
use App\Models\User;
use App\Support\Quota\QuotaMeter;
use App\Support\Rbac\CapabilityCacheInvalidator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\GoldenScene;

/*
|--------------------------------------------------------------------------
| Doc 15 FR-18, BR-05, NFR-07 · Doc 01 NFR-06, T-07 — GET /api/v1/reports/{key}
|--------------------------------------------------------------------------
|
| A consumer, never a way round: every refusal of the door, its shape, and that it says nothing a screen would not say.
| The values themselves are proven in FourSurfacesTest, the scopes in ScopeDualityTest.
|
*/

/** @param array<string, string> $scopes */
function apiPerson(GoldenScene $scene, string $name, array $rights, string $scope = 'All', array $in = []): User
{
    bindTenant($scene->tenant);
    $role = Role::query()->create(['name' => $name, 'color' => 'role-agent', 'permissions' => $rights, 'scopes' => array_fill_keys(['tickets', 'conversations', 'customers', 'reports'], $scope)]);
    $user = User::factory()->create(['name' => $name]);
    $user->forceFill(['role_id' => $role->getKey()])->save();
    app(CapabilityCacheInvalidator::class)->forgetUser($user);
    foreach ($in as $department) {
        $scene->week->world->insert('user_departments', ['user_id' => $user->identifier(), 'department_id' => $department, 'kind' => 'direct']);
    }

    return $user;
}

/** @return array<string, string> */
function goldenDays(GoldenScene $scene): array
{
    return ['from' => $scene->range()->firstDay(), 'to' => $scene->range()->lastDay()];
}

/** C-04: the one shape of every refusal; nothing of the numbers stands in it. */
function refusedWith(TestResponse $answer, int $status, string $code, string $case): TestResponse
{
    expect($answer->status())->toBe($status, $case.': '.$answer->getContent())
        ->and($answer->headers->get('Content-Type'))->toBe('application/problem+json')
        ->and(array_diff(['type', 'title', 'status', 'code', 'detail', 'errors', 'trace_id'], array_keys($answer->json())))->toBe([])
        ->and($answer->json('status'))->toBe($status)->and($answer->json('code'))->toBe($code, $case)->and($answer->json('type'))->toBe('/problems/'.$code)
        ->and($answer->json('detail'))->toBeString()->not->toBe('')
        ->and(Str::isUuid($answer->json('trace_id')))->toBeTrue()
        ->and(array_intersect(['metrics', 'rows', 'series', 'cells', 'total', 'health'], array_keys($answer->json())))->toBe([]);

    return $answer;
}

it('refuses in one shape whatever cannot be asked, and says why (FR-18, Doc 01 T-07)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $days = goldenDays($scene);
        $key = $scene->apiKey();
        $scene->api($key, 'tickets.created', $days)->assertOk()->assertJsonPath('metrics.0.total.value', 8);

        foreach ([
            'no such number' => ['tickets.invented', $days, 404, 'resource_not_found', null],
            'a number of now' => ['live.waiting', $days, 422, 'validation_failed', 'live_tier'],
            'a day that is none' => ['tickets.created', ['from' => '2026-02-30', 'to' => '2026-03-01'], 422, 'validation_failed', null],
            'a range with one end' => ['tickets.created', ['from' => $days['from']], 422, 'validation_failed', null],
            'a range turned round' => ['tickets.created', ['from' => $days['to'], 'to' => $days['from']], 422, 'validation_failed', null],
            'more than the history' => ['tickets.created', ['from' => '2020-01-01', 'to' => '2026-01-01'], 422, 'validation_failed', null],
            'a period with no such name' => ['tickets.created', ['preset' => 'forever'], 422, 'validation_failed', null],
            'a comparison with no such name' => ['tickets.created', $days + ['compare' => 'yesterday'], 422, 'validation_failed', null],
            'a filter with no such name' => ['tickets.created', $days + ['filters' => ['password' => ['x']]], 422, 'validation_failed', null],
            'a queue that is no id' => ['tickets.created', $days + ['filters' => ['queue' => ["' OR 1=1 --"]]], 422, 'validation_failed', null],
            'too many values' => ['tickets.created', $days + ['filters' => ['tag' => array_map(strval(...), range(1, 500))]], 422, 'validation_failed', null],
            'a cut this number does not have' => ['tokens.unused', $days + ['by' => 'queue'], 422, 'validation_failed', 'needs_update'],
            'a filter this number does not have' => ['signin.failures', $days + ['filters' => ['queue' => [$scene->week->paymentsQueue]]], 422, 'validation_failed', 'unavailable'],
            'a cut nobody knows' => ['tickets.created', $days + ['by' => 'customer'], 422, 'validation_failed', null],
            'three cuts' => ['tickets.created', $days + ['by' => 'queue,channel,language'], 422, 'validation_failed', null],
        ] as $case => [$metric, $ask, $status, $code, $reason]) {
            $answer = refusedWith($scene->api($key, $metric, $ask), $status, $code, $case);
            if ($reason !== null) {
                expect($answer->json('reason'))->toBe($reason, $case);
            }
        }
        // NFR-07: what never counts cannot be asked for here either.
        foreach (['spam', 'test', 'sandbox', 'rg', 'is_test', 'merged'] as $door) {
            refusedWith($scene->api($key, 'tickets.created', $days + ['filters' => [$door => ['true']]]), 422, 'validation_failed', $door);
            refusedWith($scene->api($key, 'tickets.created', $days + ['by' => $door]), 422, 'validation_failed', $door);
        }
    });
});

it('asks the person behind the key for the same rights as a screen does (FR-18, SEC-01, BR-04, P15-13)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $days = goldenDays($scene);
        $blind = $scene->apiKey(apiPerson($scene, 'No names', ['reports.view']));
        $scene->api($blind, 'agent.resolved', $days)->assertOk();
        foreach (['always personal' => ['agent.active_time', []], 'by person' => ['agent.resolved', ['by' => 'agent']], 'one person' => ['agent.resolved', ['filters' => ['agent' => [$scene->week->abeba]]]]] as $case => [$metric, $more]) {
            expect(refusedWith($scene->api($blind, $metric, $days + $more), 403, 'forbidden', $case)->json('reason'))->toBe('restricted');
        }
        $lead = $scene->apiKey(apiPerson($scene, 'One department', ['reports.view', 'reports.agents.individual'], 'Dept', [$scene->week->support]));
        expect(refusedWith($scene->api($lead, 'signin.failures', $days), 403, 'forbidden', 'the whole company')->json('reason'))->toBe('company_only');
        $nowhere = $scene->apiKey(apiPerson($scene, 'No department', ['reports.view'], 'Dept'));
        expect($scene->api($nowhere, 'tickets.created', $days)->assertOk()->json('metrics.0.total.value'))->toEqual(0); // nothing in reach is nothing, never all

        // The right is taken away while the key lives on: the next question is refused.
        $person = apiPerson($scene, 'For a while', ['reports.view']);
        $key = $scene->apiKey($person);
        $scene->api($key, 'tickets.created', $days)->assertOk();
        bindTenant($scene->tenant);
        Role::query()->whereKey($person->getAttribute('role_id'))->update(['permissions' => ['tickets.view']]);
        app(CapabilityCacheInvalidator::class)->forgetUser($person);
        refusedWith($scene->api($key, 'tickets.created', $days), 403, 'insufficient_scope', 'right taken away');
    });
});

it('gives a key no right that only its owner has (FR-18, BR-04, Doc 02 T-05)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $days = goldenDays($scene);
        $by = $days + ['by' => 'agent'];
        // The boss may see everybody's figures; a key that was made for reports alone may not.
        $scene->api($scene->apiKey(), 'agent.resolved', $by)->assertOk();
        $narrow = $scene->apiKey(abilities: ['reports.view']);
        foreach (['by person' => ['agent.resolved', $by], 'always personal' => ['agent.active_time', $days], 'one person' => ['agent.resolved', $days + ['filters' => ['agent' => [$scene->week->abeba]]]]] as $case => [$metric, $ask]) {
            expect(refusedWith($scene->api($narrow, $metric, $ask), 403, 'forbidden', $case)->json('reason'))->toBe('restricted');
        }
        $total = static fn (string $key): mixed => $scene->api($key, 'tickets.created', $days)->assertOk()->json('metrics.0.total.value');
        expect($total($narrow))->toBe($total($scene->apiKey()));

        // Responsible gaming is absent for the key as it is for a person without that right (Doc 08 BR-03).
        bindTenant($scene->tenant);
        DB::table('queues')->where('id', $scene->week->paymentsQueue)->update(['is_rg' => true]);
        commitFixtures();
        $scene->fillAndCount();
        expect($total($narrow))->toBeLessThan($total($scene->apiKey()));
    });
});

it('knows no key that is missing, made up, taken back or out of date (FR-18, Doc 02 FR-20)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $days = goldenDays($scene);
        $key = $scene->apiKey();
        $scene->api($key, 'tickets.created', $days)->assertOk();
        app('auth')->forgetGuards();
        refusedWith(test()->flushHeaders()->getJson('https://localhost/api/v1/reports/tickets.created'), 401, 'invalid_token', 'missing');
        refusedWith($scene->api('made-up', 'tickets.created', $days), 401, 'invalid_token', 'made up');
        // The same words for a number that exists and one that does not: who has no key learns nothing of the dictionary.
        expect($scene->api('made-up', 'tickets.invented', $days)->json('detail'))->toBe($scene->api('made-up', 'tickets.created', $days)->json('detail'));

        $token = DB::connection('pgsql_platform')->table('personal_access_tokens')->where('tenant_id', $scene->tenant->identifier());
        (clone $token)->update(['expires_at' => DB::raw("clock_timestamp() - interval '1 minute'")]);
        refusedWith($scene->api($key, 'tickets.created', $days), 401, 'token_expired', 'out of date');
        (clone $token)->update(['expires_at' => null, 'revoked_at' => DB::raw('clock_timestamp()')]);
        refusedWith($scene->api($key, 'tickets.created', $days), 401, 'invalid_token', 'taken back');
    });
});

it('stops at the minute’s quota before any work, and names it (Doc 01 NFR-06, SEC-05)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $days = goldenDays($scene);
        $key = $scene->apiKey();
        DB::connection('pgsql_platform')->table('tenants')->where('id', $scene->tenant->identifier())->update(['quota_overrides' => json_encode(['quota.api_requests_per_minute' => 3])]);
        // The minute may turn while we knock: within seven knocks the fourth of one minute is there.
        $answers = [];
        for ($i = 0; $i < 7; $i++) {
            $answers[] = $scene->api($key, 'tickets.created', $days);
        }
        $full = array_values(array_filter($answers, static fn (TestResponse $answer): bool => $answer->status() === 429));
        expect($full)->not->toBe([])->and($answers[0]->status())->toBe(200);
        refusedWith($full[0], 429, 'quota_exceeded', 'full');
        expect($full[0]->json('quota'))->toBe('api_requests_per_minute');
        // Full is full: also for a number that does not exist, so nothing was looked up first.
        expect(in_array($scene->api($key, 'tickets.invented', $days)->status(), [429, 404], true))->toBeTrue();
    });
});

it('answers 503 and no number while nobody can count the questions (Doc 01 FS-01)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $key = $scene->apiKey();
        // A connection that fails for real: the manager keeps the settings it was made with, so they are changed there.
        $redis = app('redis');
        $settings = new ReflectionProperty($redis, 'config');
        $good = $settings->getValue($redis);
        $down = false;
        app()->resolving(QuotaMeter::class, static function () use (&$down, $redis, $settings, $good): void {
            if ($down) { // the counter goes away when it is about to be asked
                $settings->setValue($redis, array_replace_recursive($good, ['volatile' => ['host' => '127.0.0.1', 'port' => 1]]));
                $redis->purge('volatile');
            }
        });
        $down = true;
        try {
            expect(refusedWith($scene->api($key, 'tickets.created', goldenDays($scene)), 503, 'operation_refused', 'nobody counts')->json('reason'))->toBe('not_counted');
        } finally {
            $down = false;
            $settings->setValue($redis, $good);
            $redis->purge('volatile');
        }
        $scene->api($key, 'tickets.created', goldenDays($scene))->assertOk();
    });
});

it('gives a program the triad, the words and the cuts of the screen, and nothing else (FR-18, BR-05)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $days = goldenDays($scene);
        $key = $scene->apiKey();
        $ai = $scene->api($key, 'ai.resolution_rate', $days)->assertOk();
        expect(array_column($ai->json('metrics'), 'key'))->toBe(['ai.resolution_rate', ...app(MetricRegistry::class)->get('ai.resolution_rate')->companions])
            ->and($ai->json('tier'))->toBe('historical')->and($ai->json('ask.from'))->toBe($days['from']);
        $by = $scene->api($key, 'tickets.created', $days + ['by' => 'department'])->assertOk();
        $rows = [];
        foreach ($by->json('rows') as $row) {
            $rows[$row['group'][0]['label']] = $row['cells']['tickets.created']['value'];
        }
        expect(array_sum($rows))->toEqual(8)->and($rows)->toHaveKeys(['Payments', 'Support']);
        $line = $scene->api($key, 'tickets.created', $days + ['over_time' => '1', 'compare' => 'previous'])->assertOk();
        expect($line->json('buckets'))->toHaveCount(7)->and(array_sum($line->json('series.0.values')))->toEqual(8)->and($line->json('series'))->toHaveCount(2);
        // Without dates: the last thirty days, as the documentation of the door says.
        expect($scene->api($key, 'tickets.created', [])->assertOk()->json('ask.preset'))->toBe('last_30_days');
    });
});

it('answers a key of one company with the numbers of that company alone (FR-18, N-01)', function (): void {
    GoldenScene::run(function (GoldenScene $mine): void {
        GoldenScene::run(function (GoldenScene $other) use ($mine): void {
            bindTenant($other->tenant);
            $world = $other->week->world;
            for ($i = 0; $i < 3; $i++) {
                $world->ticket($world->day($i, '10:00'), $world->chat($world->customer('More '.$i)), ['department_id' => $other->week->payments])->save();
            }
            app(App\Domain\Reports\Store\Filler::class)->fill();
            $other->count();
            $theirs = $other->apiKey();
            bindTenant($mine->tenant);
            $ours = $mine->apiKey();
            $days = goldenDays($mine);
            expect($mine->api($ours, 'tickets.created', $days)->assertOk()->json('metrics.0.total.value'))->toEqual(8)
                ->and($mine->api($theirs, 'tickets.created', $days)->assertOk()->json('metrics.0.total.value'))->toEqual(11);

            // An id of the other company is an id that does not exist: the same answer, word for word.
            $plain = static function (array $answer): array {
                unset($answer['trace_id'], $answer['ask'], $answer['as_of_us']);

                return $answer;
            };
            foreach (['queue' => $other->week->paymentsQueue, 'department' => $other->week->payments, 'agent' => $other->week->abeba, 'team' => $other->week->team] as $filter => $id) {
                $nobody = (string) Str::uuid7();
                $foreign = $mine->api($ours, 'agent.resolved', $days + ['filters' => [$filter => [$id]]])->assertOk()->json();
                $unknown = $mine->api($ours, 'agent.resolved', $days + ['filters' => [$filter => [$nobody]]])->assertOk()->json();
                expect(str_replace($id, $nobody, (string) json_encode($plain($foreign))))->toBe(json_encode($plain($unknown)), $filter)
                    ->and($foreign['metrics'][0]['total']['value'])->toEqual(0);
            }
            expect($mine->api($ours, 'tickets.created', $days + ['by' => 'department'])->getContent())->not->toContain($other->week->payments)->not->toContain($other->week->support);

            suspendTenant($mine->tenant);
            commitFixtures();
            expect($mine->api($ours, 'tickets.created', $days)->status())->toBe(403)
                ->and($mine->api($theirs, 'tickets.created', $days)->status())->toBe(200);
        });
    });
});
