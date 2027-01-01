<?php

declare(strict_types=1);

use App\Domain\Sms\Catalog\SendableEvent;
use App\Domain\Sms\Gateways\FixtureGatewaySeeder;
use App\Domain\Sms\Gateways\GatewayAvailability;
use App\Domain\Sms\Gateways\GatewayFigures;
use App\Domain\Sms\Gateways\GatewayPresets;
use App\Domain\Sms\Pipeline\EnqueueSms;
use App\Domain\Sms\Pipeline\SendRequest;
use App\Support\Settings\SettingsRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;

require_once __DIR__.'/PipelineSupport.php';
require_once __DIR__.'/SmsSupport.php';

/*
| Doc 14 FR-07 / FR-08 / §8 / SEC-01 / SEC-06 (ADR 0092) — what the Gateways screen needs from its doors to set up a
| gateway from nothing: added switched off, a mapping that cannot send is refused beside its field, the report address
| in the one answer that makes it, the prices kept by a person who may not see them, routes switched on again, and
| where a number without a route goes.
*/

const GATEWAY_KEYS = ['sms.gateways.view', 'sms.gateways.manage'];

function gatewayBody(array $config = [], array $extra = []): array
{
    return ['name' => 'Fixture gateway', 'driver' => 'http_generic', 'credential' => 'fixture-reference-token',
        'config' => array_replace_recursive(FixtureGatewaySeeder::referenceMapping('https://sms.fixture.example/v1'), $config), ...$extra];
}

it('§8: a gateway added switched off sends nothing and leaves SMS off; switching it on is a change of its own', function (): void {
    [, $user] = smsScene(GATEWAY_KEYS);
    $id = smsApi($user, 'POST', '/gateways', gatewayBody(extra: ['active' => false]))->assertStatus(201)->assertJsonPath('active', false)->json('id');
    smsApi($user, 'POST', '/routes', ['country_prefix' => '+251', 'primary_gateway_id' => $id])->assertStatus(201);

    expect(app(GatewayAvailability::class)->exists())->toBeFalse();
    smsApi($user, 'POST', '/gateways/resolve', ['phone' => '+251900001234'])->assertOk()->assertJsonPath('no_route', true);

    smsApi($user, 'PATCH', '/gateways/'.$id, ['active' => true])->assertOk()->assertJsonPath('active', true);
    expect(app(GatewayAvailability::class)->exists())->toBeTrue();
    smsApi($user, 'POST', '/gateways/resolve', ['phone' => '+251900001234'])->assertOk()->assertJsonPath('chain.0.gateway_id', $id);
});

it('FR-07: a mapping that could not send is refused at the door, beside its field', function (array $change, string $field, string $driver = 'http_generic'): void {
    [, $user] = smsScene(GATEWAY_KEYS);
    $config = FixtureGatewaySeeder::referenceMapping('https://sms.fixture.example/v1');
    foreach ($change as $path => $value) {
        data_set($config, $path, $value);
    }
    smsApi($user, 'POST', '/gateways', ['name' => 'x', 'driver' => $driver, 'config' => $config])
        ->assertStatus(422)->assertJsonPath('errors.refusal.0', 'config_invalid')->assertJsonPath('errors.field.0', $field);
    expect(DB::table('sms_gateways')->count())->toBe(0);
})->with([
    'no address' => [['base_url' => 'sms.fixture.example'], 'base_url'],
    'the sidecar over plain http (T-03)' => [['base_url' => 'http://sidecar:8443'], 'base_url', 'smpp_sidecar'],
    'the field for the number' => [['send.fields.to' => ''], 'send.fields.to'],
    'the field for the credential' => [['send.auth' => ['style' => 'form_field']], 'send.auth.field'],
    'the header for the credential' => [['send.auth' => ['style' => 'header', 'header' => '']], 'send.auth.header'],
    'a price with a comma' => [['rate_card' => [['country_prefix' => '+251', 'price_per_segment' => '0,75', 'currency' => 'ETB']]], 'rate_card'],
    'a currency by name' => [['rate_card' => [['country_prefix' => '+251', 'price_per_segment' => '0.75', 'currency' => 'birr']]], 'rate_card'],
    'a price without its country' => [['rate_card' => [['price_per_segment' => '0.75', 'currency' => 'ETB']]], 'rate_card'],
    'two prices for one country' => [['rate_card' => array_fill(0, 2, ['country_prefix' => '+251', 'price_per_segment' => '0.75', 'currency' => 'ETB'])], 'rate_card'],
    'a sender without a country' => [['sender.per_country' => ['251' => 'NABET']], 'sender.per_country'],
    'a carrier word that means nothing' => [['dlr.mapping' => ['DELIVRD' => 'arrived']], 'dlr.mapping'],
    'no throughput' => [['limits.throughput_per_second' => 0], 'limits.throughput_per_second'],
]);

it('SEC-06: a save by a person who may not see the prices keeps them, and no answer shows them', function (): void {
    [, $user] = smsScene(GATEWAY_KEYS);
    $created = smsApi($user, 'POST', '/gateways', gatewayBody())->assertStatus(201);
    expect($created->json('config'))->not->toHaveKey('rate_card');

    $config = $created->json('config');
    $config['limits']['throughput_per_second'] = 3;
    $saved = smsApi($user, 'PATCH', '/gateways/'.$created->json('id'), ['config' => $config])->assertOk()->assertJsonPath('throughput_per_second', 3);
    expect($saved->json('config'))->not->toHaveKey('rate_card')
        ->and(json_decode((string) DB::table('sms_gateways')->value('config'), true)['rate_card'])->toHaveCount(2);

    $reset = smsApi($user, 'POST', '/gateways/'.$created->json('id').'/circuit/reset', ['reason' => 'fixture'])->assertOk();
    expect($reset->json('config'))->not->toHaveKey('rate_card');
});

it('ADR 0092: the report address is in the one answer that makes it, and in no later one', function (): void {
    [, $user] = smsScene(GATEWAY_KEYS);
    $id = smsApi($user, 'POST', '/gateways', gatewayBody())->assertStatus(201)->json('id');

    $first = smsApi($user, 'POST', '/gateways/'.$id.'/dlr/rotate')->assertOk();
    $address = $first->json('report_address');
    expect($address)->toMatch('~/api/webhooks/sms/dlr/[a-z0-9]{12}\.[0-9a-f]{64}/[0-9a-f]{64}$~')
        ->and($first->json('stop_address'))->toBe(str_replace('/dlr/', '/mo/', $address))
        ->and($first->json('signing_key'))->toBeNull()
        ->and($first->headers->get('Cache-Control'))->toContain('no-store');

    $secret = substr($address, -64);
    foreach ([smsApi($user, 'GET', '/gateways'), smsApi($user, 'GET', '/gateways/'.$id), smsApi($user, 'PATCH', '/gateways/'.$id, ['name' => 'Renamed'])] as $later) {
        expect((string) $later->assertOk()->getContent())->not->toContain($secret)->not->toContain('vault:');
    }
    expect((string) DB::table('audit_log')->where('action_key', 'sms.gateway.updated')->pluck('payload')->implode(' '))->not->toContain($secret);

    expect(smsApi($user, 'POST', '/gateways/'.$id.'/dlr/rotate')->assertOk()->json('report_address'))->not->toBe($address);
});

it('P-DLR-AUTH: a gateway that signs its reports still signs them after a rotation, and gets its new key once', function (): void {
    [, $user] = smsScene(GATEWAY_KEYS);
    $created = smsApi($user, 'POST', '/gateways', gatewayBody(extra: ['signing_dlr' => true]))->assertStatus(201)->assertJsonPath('signs_reports', true);
    expect((string) $created->getContent())->not->toContain('signing_key');

    $rotated = smsApi($user, 'POST', '/gateways/'.$created->json('id').'/dlr/rotate')->assertOk();
    expect($rotated->json('report_address'))->toMatch('~/api/webhooks/sms/dlr/[a-z0-9]{12}\.[0-9a-f]{64}$~')
        ->and($rotated->json('signing_key'))->toMatch('/^[0-9a-f]{64}$/')
        ->and($rotated->json('stop_address'))->toBeNull();
    smsApi($user, 'GET', '/gateways/'.$created->json('id'))->assertOk()->assertJsonPath('signs_reports', true);
});

it('FR-08/FR-09: a route switched off is switched on again, and a gateway stands once in a chain', function (): void {
    [, $user] = smsScene(GATEWAY_KEYS);
    $a = smsApi($user, 'POST', '/gateways', gatewayBody())->json('id');
    $b = smsApi($user, 'POST', '/gateways', gatewayBody(extra: ['name' => 'Second']))->json('id');

    smsApi($user, 'POST', '/routes', ['country_prefix' => '+251', 'primary_gateway_id' => $a, 'fallback_gateway_ids' => [$a]])
        ->assertStatus(422)->assertJsonPath('errors.refusal.0', 'fallback_repeats');
    $route = smsApi($user, 'POST', '/routes', ['country_prefix' => '+251', 'primary_gateway_id' => $a, 'fallback_gateway_ids' => [$b]])->assertStatus(201)->json('id');
    smsApi($user, 'PATCH', '/routes/'.$route, ['primary_gateway_id' => $b])->assertStatus(422)->assertJsonPath('errors.refusal.0', 'fallback_repeats');

    smsApi($user, 'POST', '/routes', ['country_prefix' => '+251', 'primary_gateway_id' => $b])->assertStatus(422)->assertJsonPath('errors.refusal.0', 'prefix_taken');

    smsApi($user, 'POST', '/routes/'.$route.'/deactivate')->assertOk()->assertJsonPath('active', false);
    smsApi($user, 'POST', '/gateways/resolve', ['phone' => '+251900001234'])->assertJsonPath('no_route', true);
    smsApi($user, 'PATCH', '/routes/'.$route, ['active' => true])->assertOk()->assertJsonPath('active', true);
    smsApi($user, 'POST', '/gateways/resolve', ['phone' => '+251900001234'])->assertJsonPath('chain.0.gateway_id', $a)->assertJsonPath('chain.1.gateway_id', $b);
});

it('FR-08: a number without a route goes to the default gateway, or is not sent; the door wants the settings key and a gateway of this company', function (): void {
    [, $foreigner] = smsScene(GATEWAY_KEYS);
    $foreign = smsApi($foreigner, 'POST', '/gateways', gatewayBody())->json('id');

    [, $user] = smsScene([...GATEWAY_KEYS, 'settings.edit']);
    $id = smsApi($user, 'POST', '/gateways', gatewayBody())->json('id');
    smsApi($user, 'GET', '/gateways')->assertJsonPath('no_match', ['gateway_id' => null, 'sends' => false]);

    smsApi($user, 'PUT', '/routes/no-match', ['gateway_id' => $foreign])->assertStatus(422)->assertJsonPath('errors.refusal.0', 'gateway_not_found');
    smsApi($user, 'PUT', '/routes/no-match', [])->assertStatus(422);

    smsApi($user, 'PUT', '/routes/no-match', ['gateway_id' => $id])->assertOk()->assertJsonPath('gateway_id', $id)->assertJsonPath('sends', true);
    smsApi($user, 'POST', '/gateways/resolve', ['phone' => '+254900001234'])->assertJsonPath('chain.0.gateway_id', $id);

    smsApi($user, 'PUT', '/routes/no-match', ['gateway_id' => null])->assertOk()->assertJsonPath('gateway_id', null);
    smsApi($user, 'POST', '/gateways/resolve', ['phone' => '+254900001234'])->assertJsonPath('no_route', true);
    expect(app(SettingsRepository::class)->get('sms.route.no_match'))->toBe('skip')
        ->and(DB::table('audit_log')->where('action_key', 'tenant.setting_changed')->where('payload', 'like', '%sms.route.no_match%')->count())->toBeGreaterThan(0);

    [, $without] = smsScene(GATEWAY_KEYS);
    smsApi($without, 'PUT', '/routes/no-match', ['gateway_id' => null])->assertForbidden();
});

it('ADR 0030: each gateway says whether the platform lets its messages out', function (): void {
    [, $user] = smsScene(GATEWAY_KEYS);
    $id = smsApi($user, 'POST', '/gateways', gatewayBody())->json('id');
    $wayOut = fn (): mixed => smsApi($user, 'GET', '/gateways/'.$id)->assertOk()->json('way_out');

    config(['egress.mode' => 'proxy']);
    expect($wayOut())->toBe('unknown');
    config(['egress.mode' => 'app', 'egress.hosts' => [], 'egress.off' => []]);
    expect($wayOut())->toBe('not_listed');
    config(['egress.hosts' => ['sms.fixture.example' => 'sms'], 'egress.off' => ['sms']]);
    expect($wayOut())->toBe('switched_off');
    config(['egress.off' => []]);
    expect($wayOut())->toBe('open');
});

it('R-D14-1.2: a ready mapping is one the door accepts, with no price, no sender and no credential made up', function (): void {
    [, $user] = smsScene([...GATEWAY_KEYS, 'reports.view']);
    foreach (GatewayPresets::all() as $preset) {
        $saved = smsApi($user, 'POST', '/gateways', ['name' => $preset['name'], 'driver' => 'http_generic', 'config' => $preset['config'], 'active' => false])->assertStatus(201);
        expect($saved->json('config.rate_card'))->toBe([])->and($saved->json('config.sender.default'))->toBeNull()->and($saved->json('has_credential'))->toBeFalse();
    }
});

it('§8/N-14: the card counts today and the last minute without the tests, and shows cost only under reports.view', function (): void {
    $scene = smsPipeScene([...GATEWAY_KEYS, 'sms.send', 'tickets.view', 'reports.view']);
    $gateway = (string) DB::table('sms_gateways')->where('name', 'like', 'GeezSMS%')->value('id');
    // The times are the database's own, stamped at each change of state.
    $row = function (array $states, bool $test = false) use ($gateway): void {
        $id = (string) Illuminate\Support\Str::uuid7();
        DB::table('sms_messages')->insert(['id' => $id, 'tenant_id' => app(App\Support\Tenancy\TenantContext::class)->tenantId(),
            'event' => 'ticket_resolved', 'language' => 'en', 'phone' => '+251900001234', 'lane' => 'sms-transactional', 'is_test' => $test]);
        foreach ($states as $state) {
            DB::table('sms_messages')->where('id', $id)->update(['gateway_id' => $gateway, 'state' => $state] + ($state === 'sent' ? ['cost_amount' => '0.7500', 'cost_currency' => 'ETB'] : []));
        }
    };
    $row(['sent', 'delivered']);
    $row(['sent']);
    $row(['failed']);
    $row(['sent', 'delivered'], test: true);

    $figures = function (App\Models\User $user) use ($gateway): array {
        $seen = [];
        test()->actingAs($user, 'staff')->get('https://localhost/admin/sms/gateways')->assertOk()
            ->assertInertia(function ($page) use (&$seen): void {
                $page->component('Admin/Sms/Gateways', shouldExist: false);
                $seen = $page->toArray()['props'];
            });

        return $seen['figures'][$gateway];
    };
    $mine = $figures($scene['user']);
    expect($mine)->toMatchArray(['last_minute' => 2, 'sent' => 2, 'delivered' => 1, 'failed' => 1, 'cost' => [['amount' => '1.5000', 'currency' => 'ETB']]])
        ->and(array_sum($mine['hours']))->toBe(2)->and($mine['hours'])->toHaveCount(24);

    bindTenant($scene['tenant']);
    expect($figures(ticketActor(GATEWAY_KEYS, 'Fixture Gateways Role')))->not->toHaveKey('cost');
});

it('§8/NFR-04: a message that the gateway refused counts as failed on its card, and never as sent', function (int $status, int $runs): void {
    $scene = smsPipeScene([...GATEWAY_KEYS, 'sms.send', 'tickets.view']);
    Queue::fake();
    Http::fake(['*' => Http::response([], $status)]);
    $id = (string) DB::transaction(fn () => app(EnqueueSms::class)->enqueue(new SendRequest(SendableEvent::TicketResolved, $scene['ticket']->customer_id, $scene['ticket']->identifier())))->smsMessageId;
    foreach (range(1, $runs) as $n) {
        smsPipeRunJob($id);
        DB::table('sms_gateways')->update(['circuit_state' => 'closed', 'health' => 'healthy']); // the ladder itself, not the circuit
        Redis::connection('volatile')->command('flushdb');
    }
    $row = DB::table('sms_messages')->where('id', $id)->first(['state', 'gateway_id', 'attempts']);
    expect($row->state)->toBe('failed')->and($row->gateway_id)->toBe(collect(json_decode($row->attempts, true))->pluck('gateway_id')->filter()->last());

    $card = app(GatewayFigures::class)->byGateway(false)[$row->gateway_id];
    expect($card)->toMatchArray(['failed' => 1, 'sent' => 0, 'last_minute' => 0]);
})->with(['this one message' => [400, 1], 'every try' => [500, 5]]);

it('FR-11 / NFR-04: the field in which a vendor says that it refused is set up with the gateway, and obeyed', function (): void {
    $scene = smsPipeScene([...GATEWAY_KEYS, 'sms.send', 'tickets.view']);
    Queue::fake();
    expect(GatewayPresets::all()['geezsms']['config']['send']['response']['error_path'])->toBe('error');
    $id = smsApi($scene['user'], 'POST', '/gateways', gatewayBody(['send' => ['response' => ['error_path' => 'result.error']]]))->assertStatus(201)
        ->assertJsonPath('config.send.response.error_path', 'result.error')->json('id');
    bindTenant($scene['tenant']);
    DB::table('sms_routes')->where('country_prefix', '+251')->update(['primary_gateway_id' => $id, 'fallback_gateway_ids' => '[]']);
    Http::fake(['*' => Http::response(['result' => ['error' => 'no balance']])]);

    $message = (string) DB::transaction(fn () => app(EnqueueSms::class)->enqueue(new SendRequest(SendableEvent::TicketResolved, $scene['ticket']->customer_id, $scene['ticket']->identifier())))->smsMessageId;
    smsPipeRunJob($message);
    expect(DB::table('sms_messages')->where('id', $message)->first(['state', 'fail_reason', 'gateway_id']))->state->toBe('failed')->fail_reason->toBe('refused_by_vendor')->gateway_id->toBe($id);
});
