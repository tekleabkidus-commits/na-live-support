<?php

declare(strict_types=1);

use App\Domain\Automation\Webhooks\WebhookDeliveries;
use App\Domain\Automation\Webhooks\WebhookDestinations;
use App\Domain\Automation\Webhooks\WebhookFailure;
use App\Jobs\Automation\WebhookDeliveryJob;
use App\Models\User;
use App\Support\Rbac\CapabilityCacheInvalidator;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| Doc 12 SEC-02 / EC-13 / FR-03 — the webhook destinations screen: an admin adds, tests, pauses, renames
| and removes an allowed address, changes its secret, and reads what became of each delivery.
|--------------------------------------------------------------------------
*/

const WEBHOOKS_DOOR = 'https://localhost/admin/workflow/webhook-destinations';

/** @return array{0: User, 1: object, 2: Closure} an admin, the company, and "bind it again" for direct reads */
function webhooksScene(): array
{
    [$tenant] = ticketFixture('open');
    activateTenant($tenant);
    $admin = grantAllPermissions(ticketActor([], 'Webhooks Admin'));
    app(CapabilityCacheInvalidator::class)->forgetUser($admin);
    Queue::fake();

    return [$admin, $tenant, static function () use ($tenant): void {
        app(TenantContext::class)->clear();
        bindTenant($tenant);
    }];
}

function webhooksPage(User $viewer): array
{
    return test()->actingAs($viewer, 'staff')->get(WEBHOOKS_DOOR)->assertOk()->viewData('page')['props'];
}

it('an admin adds a destination: the secret is in that one answer and in no other place, and the page knows the rest', function (): void {
    [$admin, , $db] = webhooksScene();
    $made = $this->actingAs($admin, 'staff')->postJson(WEBHOOKS_DOOR, ['name' => '  Payments ledger ', 'url' => ' https://hooks.example.test/na-live '])->assertOk();
    expect($made->json('secret'))->toMatch('/^whs_[0-9a-f]{64}$/')
        ->and($made->headers->get('Cache-Control'))->toContain('no-store');
    $secret = $made->json('secret');

    $db();
    $row = DB::table('automation_webhook_destinations')->where('id', $made->json('id'))->first();
    $audit = DB::table('audit_log')->where('action_key', 'automation.webhook_destination.changed')->get();
    expect($row->secret_ref)->toBe('vault://webhook/'.$row->id.'/v1')
        ->and(DB::table('vault_secrets')->where('ref', $row->secret_ref)->value('ciphertext'))->not->toContain($secret)
        ->and($audit)->toHaveCount(1)
        ->and(json_decode((string) $audit[0]->payload, true))->toEqual(['destination_id' => $row->id, 'kind' => 'created']);

    $props = webhooksPage($admin);
    expect($props['destinations'])->toHaveCount(1)
        ->and($props['destinations'][0])->toMatchArray(['name' => 'Payments ledger', 'url' => 'https://hooks.example.test/na-live', 'state' => 'active', 'own_secret' => true, 'rules' => [], 'old_secret_until' => null, 'allowed_out' => null])
        ->and($props['can'])->toBe(['automation.rules.view' => true, 'settings.edit' => true])
        ->and($props['destinations'][0]['own_secret'])->toBeTrue()
        ->and(json_encode($props))->not->toContain($secret)->not->toContain('vault:');
});

it('a refused destination says which field and why, and writes nothing', function (string $name, string $url, array $errors): void {
    [$admin, , $db] = webhooksScene();
    $this->actingAs($admin, 'staff')->postJson(WEBHOOKS_DOOR, ['name' => 'First', 'url' => 'https://hooks.example.test/first'])->assertOk();
    $this->actingAs($admin, 'staff')->postJson(WEBHOOKS_DOOR, ['name' => $name, 'url' => $url])->assertStatus(422)->assertJsonPath('errors', $errors);
    $db();
    expect(DB::table('automation_webhook_destinations')->count())->toBe(1)
        ->and(DB::table('vault_secrets')->where('ref', 'like', 'vault://webhook/%')->count())->toBe(1);
    foreach (['en', 'am'] as $lang) {
        expect(__('workflow.ui.webhooks.refused.'.array_key_first($errors).'_'.last($errors[array_key_first($errors)]), [], $lang))->not->toStartWith('workflow.');
    }
})->with([
    'no name' => [' ', 'https://hooks.example.test/x', ['name' => ['missing']]],
    'a name that is too long' => [str_repeat('n', 121), 'https://hooks.example.test/x', ['name' => ['too_long']]],
    'the same address again' => ['Again', 'https://hooks.example.test/first', ['url' => ['already_listed']]],
    'an address that is too long' => ['Long', 'https://hooks.example.test/'.str_repeat('a', 2048), ['url' => ['too_long']]],
    'http' => ['Plain', 'http://hooks.example.test/x', ['url' => ['ssrf_refused', 'not_https']]],
    'an IP address' => ['Inside', 'https://10.0.0.1/hook', ['url' => ['ssrf_refused', 'ip_address']]],
    'an internal name' => ['Inside', 'https://postgres/hook', ['url' => ['ssrf_refused', 'internal_name']]],
    'another port' => ['Port', 'https://hooks.example.test:8443/x', ['url' => ['ssrf_refused', 'port']]],
    'a login in the address' => ['Login', 'https://user:pw@hooks.example.test/x', ['url' => ['ssrf_refused', 'user_info']]],
]);

it('the list is managed by admins: who writes rules reads it and picks from it, and changes nothing', function (): void {
    [$admin, , $db] = webhooksScene();
    $id = $this->actingAs($admin, 'staff')->postJson(WEBHOOKS_DOOR, ['name' => 'CRM', 'url' => 'https://hooks.example.test/crm'])->json('id');
    $db();
    $author = ticketActor(['automation.rules.view', 'automation.rules.edit'], 'Rule Author');
    $stranger = ticketActor(['tickets.view'], 'No Rules');

    expect(webhooksPage($author)['can'])->toBe(['automation.rules.view' => true, 'settings.edit' => false]);
    foreach (['', '/'.$id, '/'.$id.'/secret/rotate', '/'.$id.'/test', '/'.$id.'/remove'] as $door) {
        $this->actingAs($author, 'staff')->postJson(WEBHOOKS_DOOR.$door, ['name' => 'Mine', 'url' => 'https://hooks.example.test/mine', 'active' => false])->assertForbidden();
    }
    $this->actingAs($author, 'staff')->getJson(WEBHOOKS_DOOR.'/'.$id.'/deliveries')->assertOk();
    $this->actingAs($stranger, 'staff')->get(WEBHOOKS_DOOR)->assertForbidden();
    $this->actingAs($stranger, 'staff')->getJson(WEBHOOKS_DOOR.'/'.$id.'/deliveries')->assertForbidden();
    $db();
    expect(DB::table('automation_webhook_destinations')->count())->toBe(1)
        ->and(DB::table('automation_webhook_destinations')->value('name'))->toBe('CRM')
        ->and(DB::table('automation_webhook_deliveries')->count())->toBe(0);
});

it('pause, rename and switch on again are told once each; a press that changes nothing leaves no entry', function (): void {
    [$admin, , $db] = webhooksScene();
    $post = fn (string $door, array $body = []) => $this->actingAs($admin, 'staff')->postJson(WEBHOOKS_DOOR.$door, $body)->assertOk();
    $id = $post('', ['name' => 'CRM', 'url' => 'https://hooks.example.test/crm'])->json('id');
    $post('/'.$id, ['active' => false]);
    $post('/'.$id, ['active' => false]);
    expect(webhooksPage($admin)['destinations'][0]['state'])->toBe('paused');
    $post('/'.$id, ['name' => 'CRM two']);
    $post('/'.$id, ['name' => 'CRM two']);
    $post('/'.$id, []);
    $post('/'.$id, ['active' => true]);

    $db();
    $kinds = DB::table('audit_log')->where('action_key', 'automation.webhook_destination.changed')->orderBy('id')->pluck('payload')->map(fn ($p): string => json_decode((string) $p, true)['kind'])->all();
    expect($kinds)->toBe(['created', 'deactivated', 'updated', 'activated'])
        ->and(webhooksPage($admin)['destinations'][0])->toMatchArray(['name' => 'CRM two', 'state' => 'active']);
});

it('EC-13: a destination that switched itself off says why and who waits for it, and an admin switches it on again', function (): void {
    [$admin, $tenant, $db] = webhooksScene();
    Http::fake(['hooks.example.test/*' => Http::response('no', 502)]);
    $id = app(WebhookDestinations::class)->create('CRM sync', 'https://hooks.example.test/crm', $admin->identifier())['id'];
    $rule = $this->actingAs($admin, 'staff')->postJson('https://localhost/admin/workflow/rules', ['name' => 'Tell the CRM', 'trigger' => 'ticket.created', 'conditions' => ['all' => []], 'actions' => [['type' => 'webhook_out', 'destination_id' => $id]]])->assertOk()->json('rule_id');
    $db();
    $deliveries = app(WebhookDeliveries::class);
    $delivery = $deliveries->enqueue($id, null, $rule, 'automation.rule.fired', ['n' => 1]);
    for ($i = 0; $i < WebhookDeliveries::MAX_ATTEMPTS; $i++) {
        $deliveries->attempt($delivery);
    }

    $shown = webhooksPage($admin)['destinations'][0];
    expect($shown)->toMatchArray(['state' => 'auto_disabled', 'last_error' => 'http_502', 'failure_streak' => 8, 'rules' => [['id' => $rule, 'name' => 'Tell the CRM', 'active' => false]]])
        ->and($shown['last_failed_at'])->not->toBeNull();

    $this->actingAs($admin, 'staff')->postJson(WEBHOOKS_DOOR.'/'.$id, ['active' => true])->assertOk();
    expect(webhooksPage($admin)['destinations'][0])->toMatchArray(['state' => 'active', 'failure_streak' => 0]);
});

it('a test is one signed message without a second try; it works while paused and never counts as a failure', function (): void {
    [$admin, , $db] = webhooksScene();
    Http::fakeSequence('hooks.example.test/*')->push('no', 500)->push('', 204);
    $id = app(WebhookDestinations::class)->create('CRM', 'https://hooks.example.test/crm', $admin->identifier())['id'];
    app(WebhookDestinations::class)->update($id, ['active' => false], $admin->identifier());
    $press = fn () => $this->actingAs($admin, 'staff')->postJson(WEBHOOKS_DOOR.'/'.$id.'/test');

    $first = $press()->assertOk()->json('delivery_id');
    $press()->assertStatus(422)->assertJsonPath('errors', ['test' => ['test_waiting']]);
    Queue::assertPushed(WebhookDeliveryJob::class, 1);
    $db();
    (new WebhookDeliveryJob($first))->handle(app(WebhookDeliveries::class));
    Queue::assertPushed(WebhookDeliveryJob::class, 1); // no second try
    $second = $press()->assertOk()->json('delivery_id');
    $db();
    (new WebhookDeliveryJob($second))->handle(app(WebhookDeliveries::class));

    $log = $this->actingAs($admin, 'staff')->getJson(WEBHOOKS_DOOR.'/'.$id.'/deliveries')->assertOk()->json('data');
    expect(array_column($log, 'id'))->toBe([$second, $first])
        ->and($log[0])->toMatchArray(['test' => true, 'state' => 'delivered', 'attempts' => 1, 'status_code' => 204, 'error' => null])
        ->and($log[1])->toMatchArray(['test' => true, 'state' => 'abandoned', 'attempts' => 1, 'status_code' => 500, 'error' => 'http_500', 'next_attempt_at' => null]);
    Http::assertSent(fn ($request): bool => json_decode($request->body(), true)['event'] === 'automation.webhook.test' && array_keys(json_decode($request->body(), true)) !== [] && $request->hasHeader('X-Webhook-Signature'));
    expect(webhooksPage($admin)['destinations'][0])->toMatchArray(['state' => 'paused', 'failure_streak' => 0, 'last_error' => null, 'last_delivered_at' => null]);
});

it('a changed secret is shown once and the page names the hour until which the old one counts', function (): void {
    [$admin, , $db] = webhooksScene();
    $first = $this->actingAs($admin, 'staff')->postJson(WEBHOOKS_DOOR, ['name' => 'CRM', 'url' => 'https://hooks.example.test/crm']);
    $second = $this->actingAs($admin, 'staff')->postJson(WEBHOOKS_DOOR.'/'.$first->json('id').'/secret/rotate')->assertOk()->json('secret');
    expect($second)->toMatch('/^whs_[0-9a-f]{64}$/')->not->toBe($first->json('secret'));
    $props = webhooksPage($admin);
    expect($props['destinations'][0]['old_secret_until'])->not->toBeNull()
        ->and($props['limits']['overlap_hours'])->toBe(24)
        ->and(json_encode($props))->not->toContain($second);
    $db();
    expect(json_encode(DB::table('audit_log')->pluck('payload')))->not->toContain($second)->not->toContain('vault:');
});

it('a removed destination is gone from every door, its secrets are retired, what waited is given up, and its address may be added again', function (): void {
    [$admin, , $db] = webhooksScene();
    Http::fake();
    $make = fn () => $this->actingAs($admin, 'staff')->postJson(WEBHOOKS_DOOR, ['name' => 'CRM', 'url' => 'https://hooks.example.test/crm'])->assertOk()->json('id');
    $id = $make();
    $ruleBody = ['name' => 'Tell the CRM', 'trigger' => 'ticket.created', 'conditions' => ['all' => []], 'actions' => [['type' => 'webhook_out', 'destination_id' => $id]]];
    $rule = $this->actingAs($admin, 'staff')->postJson('https://localhost/admin/workflow/rules', $ruleBody)->assertOk()->json('rule_id');
    $db();
    $waiting = app(WebhookDeliveries::class)->enqueue($id, null, $rule, 'automation.rule.fired', ['n' => 1]);
    $test = app(WebhookDeliveries::class)->test($id, $admin->identifier());

    $this->actingAs($admin, 'staff')->postJson(WEBHOOKS_DOOR.'/'.$id.'/remove')->assertOk();
    $db();
    expect(app(WebhookDeliveries::class)->attempt($waiting))->toBe('abandoned')
        ->and(app(WebhookDeliveries::class)->attempt($test))->toBe('abandoned')
        ->and(DB::table('automation_webhook_deliveries')->where('id', $waiting)->value('last_error'))->toBe('destination_inactive')
        ->and(DB::table('vault_secrets')->where('ref', 'like', 'vault://webhook/'.$id.'/%')->whereNull('retired_at')->count())->toBe(0);
    Http::assertNothingSent();
    foreach (['', '/secret/rotate', '/test', '/remove'] as $door) {
        $this->actingAs($admin, 'staff')->postJson(WEBHOOKS_DOOR.'/'.$id.$door)->assertNotFound();
    }
    $this->actingAs($admin, 'staff')->getJson(WEBHOOKS_DOOR.'/'.$id.'/deliveries')->assertNotFound();

    // No new rule can name it; the one that did stays editable.
    $this->actingAs($admin, 'staff')->postJson('https://localhost/admin/workflow/rules', $ruleBody)->assertStatus(422)->assertJsonPath('errors', ['actions.0.destination_id' => ['unknown_target']]);
    $this->actingAs($admin, 'staff')->postJson('https://localhost/admin/workflow/rules/'.$rule, ['name' => 'Renamed'] + $ruleBody)->assertOk();
    expect($this->actingAs($admin, 'staff')->get('https://localhost/admin/workflow/rules/'.$rule)->viewData('page')['props']['destinations'])->toBe([]);

    expect($make())->not->toBe($id)->and(webhooksPage($admin)['destinations'])->toHaveCount(1);
});

it('C-10: a destination of another company is not there for any door, and its deliveries are never shown', function (): void {
    [$admin, , $db] = webhooksScene();
    $foreign = asTenant(activateTenant(createTenant())->identifier(), static fn (): string => app(WebhookDestinations::class)->create('Theirs', 'https://hooks.example.test/theirs', User::factory()->create()->identifier())['id']);
    $db();
    foreach (['', '/secret/rotate', '/test', '/remove'] as $door) {
        $this->actingAs($admin, 'staff')->postJson(WEBHOOKS_DOOR.'/'.$foreign.$door, ['active' => false])->assertNotFound();
    }
    $this->actingAs($admin, 'staff')->getJson(WEBHOOKS_DOOR.'/'.$foreign.'/deliveries')->assertNotFound();
    expect(webhooksPage($admin)['destinations'])->toBe([]);
});

it('the log pages from the newest to the oldest, filters by what became of it, and names no ticket', function (): void {
    [$admin, , $db] = webhooksScene();
    Http::fake(['hooks.example.test/*' => Http::response('', 204)]);
    $id = app(WebhookDestinations::class)->create('CRM', 'https://hooks.example.test/crm', $admin->identifier())['id'];
    $rule = $this->actingAs($admin, 'staff')->postJson('https://localhost/admin/workflow/rules', ['name' => 'Tell the CRM', 'trigger' => 'ticket.created', 'conditions' => ['all' => []], 'actions' => []])->json('rule_id');
    $db();
    $deliveries = app(WebhookDeliveries::class);
    $ticket = (string) Str::uuid7();
    $ids = array_map(fn (int $n): string => $deliveries->enqueue($id, (string) Str::uuid7(), $rule, 'automation.rule.fired', ['ticket' => ['id' => $ticket, 'number' => 4711]]), range(1, 5));
    $deliveries->attempt($ids[1]);
    $get = fn (string $query) => $this->actingAs($admin, 'staff')->getJson(WEBHOOKS_DOOR.'/'.$id.'/deliveries?'.$query);

    $page = $get('limit=2')->assertOk();
    $next = $get('limit=2&cursor='.$page->json('next_cursor'))->assertOk();
    $last = $get('limit=2&cursor='.$next->json('next_cursor'))->assertOk();
    expect(array_merge(...array_map(fn ($r) => array_column($r->json('data'), 'id'), [$page, $next, $last])))->toBe(array_reverse($ids))
        ->and($last->json('next_cursor'))->toBeNull()
        ->and($page->json('data.0'))->toMatchArray(['rule_name' => 'Tell the CRM', 'execution_id' => null, 'state' => 'queued', 'test' => false])
        ->and($page->getContent())->not->toContain($ticket)->not->toContain('4711')
        ->and(array_column($get('state=delivered')->json('data'), 'id'))->toBe([$ids[1]]);
    $get('page=2')->assertStatus(400);
    $get('limit=101')->assertStatus(400);
    $get('cursor=nonsense')->assertStatus(400);
});

it('on a managed host the page says which address the platform does not let out yet', function (): void {
    [$admin] = webhooksScene();
    config(['egress.hosts' => ['hooks.example.test' => 'webhook'], 'egress.mode' => 'app']);
    app(WebhookDestinations::class)->create('A listed one', 'https://hooks.example.test/a', $admin->identifier());
    app(WebhookDestinations::class)->create('B not listed', 'https://other.example.test/b', $admin->identifier());
    expect(array_column(webhooksPage($admin)['destinations'], 'allowed_out', 'name'))->toBe(['A listed one' => true, 'B not listed' => false]);
});

it('every word the log can hold has a sentence in both languages', function (): void {
    foreach (WebhookFailure::WORDS as $word) {
        foreach (['en', 'am'] as $lang) {
            expect(__('workflow.ui.webhooks.why.'.$word, [], $lang))->not->toStartWith('workflow.');
        }
    }
    expect(WebhookFailure::known('cURL error 7: https://hooks.example.test/key'))->toBe('not_reached')
        ->and(WebhookFailure::known('http_502'))->toBe('http_502')
        ->and(WebhookFailure::known(null))->toBeNull();
});

it('FR-06: finished deliveries end with the execution log after 90 days; one that waits stays', function (): void {
    [$admin, $tenant, $db] = webhooksScene();
    $id = app(WebhookDestinations::class)->create('CRM', 'https://hooks.example.test/crm', $admin->identifier())['id'];
    $deliveries = app(WebhookDeliveries::class);
    [$old, $oldWaiting, $new] = array_map(fn (): string => $deliveries->enqueue($id, null, null, 'automation.rule.fired', []), range(1, 3));
    DB::table('automation_webhook_deliveries')->whereIn('id', [$old, $new])->update(['state' => 'delivered']);
    commitFixtures();
    $platform = DB::connection('pgsql_platform');

    try {
        asPlatformWorker(fn () => $platform->table('automation_webhook_deliveries')->whereIn('id', [$old, $oldWaiting])->update(['created_at' => DB::raw("clock_timestamp() - interval '91 days'")]));
        expect(runScheduledCommand('automation:executions-prune'))->toBe(0);
        $db();
        expect(DB::table('automation_webhook_deliveries')->orderBy('id')->pluck('id')->all())->toBe([$oldWaiting, $new]);
    } finally {
        foreach (['automation_webhook_deliveries', 'automation_webhook_destinations'] as $table) {
            $platform->table($table)->where('tenant_id', $tenant->identifier())->delete();
        }
        cleanupTenants([$tenant->identifier()]);
    }
});
