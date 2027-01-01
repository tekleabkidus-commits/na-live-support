<?php

declare(strict_types=1);

use App\Domain\Automation\Webhooks\SsrfRules;
use App\Domain\Automation\Webhooks\WebhookDeliveries;
use App\Domain\Automation\Webhooks\WebhookDestinationRefused;
use App\Domain\Automation\Webhooks\WebhookDestinations;
use App\Domain\Automation\Webhooks\WebhookSigner;
use App\Http\Middleware\VerifyWebhookSecret;
use App\Support\Settings\SettingsRepository;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| Doc 12 SEC-02 / AC-09's webhook half — allowlist + SSRF rules + signed
| payloads + the egress proxy, each as a mechanism with its control
|--------------------------------------------------------------------------
|
| (1) The SSRF rules at destination BIRTH: loopback, IP literals (any),
|     single-label service names, the internal-zone suffixes, http://,
|     user-info — every one refused with the stable code; a public https
|     host lands. Sabotage (f) of the plan's enumeration removes the birth
|     check and expects THIS leg red.
| (2) url immutable by grant (42501): a landed destination cannot be walked
|     onto an internal target after the fact — RIDER 5's physics.
| (3) No direct egress: an EMPTY proxy config refuses before a byte leaves
|     (the Doc 04 SEC-03 posture, the same test shape).
| (4) Signed: the three headers ride every send and verify against the
|     inbound contract's own arithmetic (the mirror), with the secret of THIS
|     destination; no secret at all never sends — abandoned as
|     unsigned_refused.
*/

function webhookScene(): array
{
    [$tenant, , $ticket] = ticketFixture('open');
    $admin = grantAllPermissions(ticketActor([], 'Webhook Admin'));

    return [$tenant, $ticket, $admin, app(WebhookDestinations::class)];
}

it('SEC-02 (1): the SSRF rules refuse every internal-network shape at birth with the stable code; a public https host lands with its host stored', function (): void {
    [, , $admin, $destinations] = webhookScene();
    $refused = [
        'https://localhost/hook', 'https://api.localhost/hook', 'https://127.0.0.1/hook', 'https://10.0.0.5/hook',
        'https://192.168.1.9/hook', 'https://172.16.3.3/hook', 'https://169.254.169.254/latest/meta-data',
        'https://[::1]/hook', 'https://[fd00::1]/hook', 'https://8.8.8.8/hook', 'https://postgres/hook', 'https://redis:6379/hook',
        'https://minio/hook', 'https://metadata.google.internal/hook', 'https://ops.corp/hook', 'https://printer.lan/hook',
        'http://hooks.example.test/hook', 'https://user:pw@hooks.example.test/hook', 'not a url',
        'https://localhost./hook', 'https://metadata.google.internal./hook', 'https://127.1/hook', 'https://0x7f.1/hook', 'https://0177.0.0.1/hook',
        'https://hooks.example.test:8443/hook', 'https://hooks.example.test/a b',
    ];
    foreach ($refused as $url) {
        expect(fn () => $destinations->create('bad', $url, $admin->identifier()))
            ->toThrow(WebhookDestinationRefused::class, '', "{$url} was admitted — SEC-02's SSRF rules are open");
    }
    expect(SsrfRules::CODE)->toBe('ssrf_refused');

    $id = $destinations->create('Operator CRM', 'https://hooks.example.test/na-live', $admin->identifier())['id'];
    $row = DB::table('automation_webhook_destinations')->where('id', $id)->first();
    expect($row->host)->toBe('hooks.example.test')
        ->and((bool) $row->active)->toBeTrue()
        ->and($row->auto_disabled_at)->toBeNull();
    expect((int) DB::table('audit_log')->where('action_key', 'automation.webhook_destination.changed')->count())->toBe(1);
});

it('SEC-02 (2): the landed url is IMMUTABLE by grant — an UPDATE onto an internal target dies 42501 (RIDER 5 physics)', function (): void {
    [, , $admin, $destinations] = webhookScene();
    $id = $destinations->create('CRM', 'https://hooks.example.test/x', $admin->identifier())['id'];
    try {
        DB::table('automation_webhook_destinations')->where('id', $id)->update(['url' => 'https://127.0.0.1/steal']);
        $this->fail('the url moved — SEC-02 physics gone');
    } catch (QueryException $e) {
        expect($e->getCode())->toBe('42501');
    }
});

it('SEC-02 (3): an EMPTY egress-proxy value refuses to send at all — nothing leaves, the delivery stays queued (the Doc 04 SEC-03 posture)', function (): void {
    [, , $admin, $destinations] = webhookScene();
    Queue::fake(); // the delivery job is observed, not run inline — attempts are driven by hand below
    Http::fake();
    app(SettingsRepository::class)->set('tenant.outbound_webhook_secret', 'fixture-secret-0001');
    $id = $destinations->create('CRM', 'https://hooks.example.test/x', $admin->identifier())['id'];
    $deliveryId = app(WebhookDeliveries::class)->enqueue($id, null, null, 'automation.rule.fired', ['event' => 'automation.rule.fired']);

    expect(config('automation.webhook.egress_proxy'))->toBe('http://egress-proxy:8888', 'the default must be the proxy, never direct');
    config(['automation.webhook.egress_proxy' => '']);
    expect(fn () => app(WebhookDeliveries::class)->attempt($deliveryId))->toThrow(RuntimeException::class, 'direct egress is refused');
    Http::assertNothingSent();
    expect(DB::table('automation_webhook_deliveries')->where('id', $deliveryId)->value('state'))->toBe('queued');
});

it('SEC-02 (4): every send is SIGNED with the destination\'s own secret — the three headers verify against the inbound contract\'s arithmetic; the secret of another destination does not fit', function (): void {
    [, , $admin, $destinations] = webhookScene();
    Queue::fake();
    Http::fake(['hooks.example.test/*' => Http::response('', 204)]);
    $deliveries = app(WebhookDeliveries::class);
    ['id' => $id, 'secret' => $secret] = $destinations->create('CRM', 'https://hooks.example.test/signed', $admin->identifier());
    $other = $destinations->create('Ledger', 'https://hooks.example.test/other', $admin->identifier())['secret'];
    expect($secret)->toMatch('/^whs_[0-9a-f]{64}$/')->and($other)->not->toBe($secret);

    $signed = $deliveries->enqueue($id, null, null, 'automation.rule.fired', ['event' => 'automation.rule.fired', 'ticket' => ['id' => (string) Str::uuid7()]]);
    expect($deliveries->attempt($signed))->toBe('delivered');
    $body = (string) DB::table('automation_webhook_deliveries')->where('id', $signed)->value('payload');
    Http::assertSent(function (Request $request) use ($body, $secret, $other): bool {
        $ts = (int) $request->header(VerifyWebhookSecret::TIMESTAMP_HEADER)[0];
        $nonce = (string) $request->header(VerifyWebhookSecret::NONCE_HEADER)[0];
        $signature = (string) $request->header(VerifyWebhookSecret::SIGNATURE_HEADER)[0];

        return $request->url() === 'https://hooks.example.test/signed'
            && $request->body() === $body
            && abs(time() - $ts) < 300
            && $nonce !== ''
            && hash_equals(WebhookSigner::signature($secret, $body, $ts, $nonce), $signature)
            && ! hash_equals(WebhookSigner::signature($other, $body, $ts, $nonce), $signature)
            && ! $request->hasHeader(WebhookSigner::PREVIOUS_SIGNATURE_HEADER);
    });
    $row = DB::table('automation_webhook_deliveries')->where('id', $signed)->first();
    expect($row->state)->toBe('delivered')
        ->and((int) $row->attempts)->toBe(1)
        ->and((int) $row->last_status_code)->toBe(204)
        ->and($row->delivered_at)->not->toBeNull();
    expect(DB::table('automation_webhook_destinations')->where('id', $id)->value('last_delivered_at'))->not->toBeNull();
});

it('SEC-02 (4): a destination from before has no secret of its own: it signs with the company\'s one, and without that it never sends (unsigned_refused)', function (): void {
    [$tenant, , $admin] = webhookScene();
    Queue::fake();
    Http::fake(['hooks.example.test/*' => Http::response('', 204)]);
    $deliveries = app(WebhookDeliveries::class);
    $id = (string) Str::uuid7();
    DB::table('automation_webhook_destinations')->insert(['id' => $id, 'tenant_id' => $tenant->identifier(), 'name' => 'Before', 'url' => 'https://hooks.example.test/before', 'host' => 'hooks.example.test', 'created_by' => $admin->identifier()]);

    $unsigned = $deliveries->enqueue($id, null, null, 'automation.rule.fired', ['event' => 'automation.rule.fired']);
    expect($deliveries->attempt($unsigned))->toBe('abandoned')
        ->and(DB::table('automation_webhook_deliveries')->where('id', $unsigned)->value('last_error'))->toBe('unsigned_refused');
    Http::assertNothingSent();

    app(SettingsRepository::class)->set('tenant.outbound_webhook_secret', 'fixture-secret-0001');
    expect($deliveries->attempt($deliveries->enqueue($id, null, null, 'automation.rule.fired', ['n' => 1])))->toBe('delivered');
    Http::assertSent(fn (Request $request): bool => webhookSignedWith($request, 'fixture-secret-0001', VerifyWebhookSecret::SIGNATURE_HEADER));
});

function webhookSignedWith(Request $request, string $secret, string $header): bool
{
    return $request->hasHeader($header) && hash_equals(
        WebhookSigner::signature($secret, $request->body(), (int) $request->header(VerifyWebhookSecret::TIMESTAMP_HEADER)[0], (string) $request->header(VerifyWebhookSecret::NONCE_HEADER)[0]),
        (string) $request->header($header)[0],
    );
}

it('SEC-02 (5): after a rotation both secrets sign for 24 hours, then the new one alone; a second rotation ends the oldest one at once', function (): void {
    [, , $admin, $destinations] = webhookScene();
    Queue::fake();
    Http::fake(['hooks.example.test/*' => Http::response('', 204)]);
    $deliveries = app(WebhookDeliveries::class);
    ['id' => $id, 'secret' => $first] = $destinations->create('CRM', 'https://hooks.example.test/rotates', $admin->identifier());
    $send = function () use ($deliveries, $id): Request {
        $deliveries->attempt($deliveries->enqueue($id, null, null, 'automation.rule.fired', ['n' => 1]));

        return Http::recorded()->last()[0];
    };

    $second = $destinations->rotateSecret($id, $admin->identifier());
    $both = $send();
    expect(webhookSignedWith($both, $second, VerifyWebhookSecret::SIGNATURE_HEADER))->toBeTrue()
        ->and(webhookSignedWith($both, $first, WebhookSigner::PREVIOUS_SIGNATURE_HEADER))->toBeTrue();

    $third = $destinations->rotateSecret($id, $admin->identifier());
    $next = $send();
    expect(webhookSignedWith($next, $third, VerifyWebhookSecret::SIGNATURE_HEADER))->toBeTrue()
        ->and(webhookSignedWith($next, $second, WebhookSigner::PREVIOUS_SIGNATURE_HEADER))->toBeTrue();
    $live = static fn (): array => DB::table('vault_secrets')->where('ref', 'like', 'vault://webhook/'.$id.'/%')->whereNull('retired_at')->orderBy('ref')->pluck('ref')->all();
    expect($live())->toBe(['vault://webhook/'.$id.'/v2', 'vault://webhook/'.$id.'/v3']);

    DB::table('automation_webhook_destinations')->where('id', $id)->update(['secret_rotated_at' => DB::raw("clock_timestamp() - interval '24 hours 1 minute'")]);
    $later = $send();
    expect(webhookSignedWith($later, $third, VerifyWebhookSecret::SIGNATURE_HEADER))->toBeTrue()
        ->and($later->hasHeader(WebhookSigner::PREVIOUS_SIGNATURE_HEADER))->toBeFalse()
        ->and($live())->toBe(['vault://webhook/'.$id.'/v3']);
});

it('SEC-02 (6): a redirect is not followed — the list names this address, not the one it points to', function (): void {
    [, , $admin, $destinations] = webhookScene();
    Queue::fake();
    Http::fake(['hooks.example.test/moved' => Http::response('', 302, ['Location' => 'https://elsewhere.example.test/hook']), 'elsewhere.example.test/*' => Http::response('', 204)]);
    $deliveries = app(WebhookDeliveries::class);
    $id = $destinations->create('CRM', 'https://hooks.example.test/moved', $admin->identifier())['id'];
    $delivery = $deliveries->enqueue($id, null, null, 'automation.rule.fired', ['n' => 1]);

    expect($deliveries->attempt($delivery))->toBe('retry')
        ->and(DB::table('automation_webhook_deliveries')->where('id', $delivery)->value('last_error'))->toBe('http_302');
    Http::assertSentCount(1);
});

it('SEC-02 (8): an address that stands on the list from before the rules were stricter is given up like every other that cannot be reached, and its delivery does not wait for ever', function (): void {
    [$tenant, , $admin] = webhookScene();
    Queue::fake();
    Http::fake();
    app(SettingsRepository::class)->set('tenant.outbound_webhook_secret', 'fixture-secret-0001');
    $id = (string) Str::uuid7();
    DB::table('automation_webhook_destinations')->insert(['id' => $id, 'tenant_id' => $tenant->identifier(), 'name' => 'Before', 'url' => 'https://hooks.example.test:8443/x', 'host' => 'hooks.example.test', 'created_by' => $admin->identifier()]);
    $deliveries = app(WebhookDeliveries::class);
    $delivery = $deliveries->enqueue($id, null, null, 'automation.rule.fired', ['n' => 1]);

    $outcomes = array_map(static fn (): string => $deliveries->attempt($delivery), range(1, WebhookDeliveries::MAX_ATTEMPTS));
    expect($outcomes[0])->toBe('retry')->and(end($outcomes))->toBe('abandoned')
        ->and(DB::table('automation_webhook_deliveries')->where('id', $delivery)->value('last_error'))->toBe('not_allowed_out')
        ->and(DB::table('automation_webhook_destinations')->where('id', $id)->value('auto_disabled_at'))->not->toBeNull();
    Http::assertNothingSent();
});

it('SEC-02 (7): a host that the platform does not let out is refused on the way, and the log says so in one word, without the address', function (): void {
    [, , $admin, $destinations] = webhookScene();
    Queue::fake();
    $id = $destinations->create('CRM', 'https://hooks.example.test/key-of-the-receiver', $admin->identifier())['id'];
    $word = function () use ($id): string {
        $deliveries = app(WebhookDeliveries::class);
        $delivery = $deliveries->enqueue($id, null, null, 'automation.rule.fired', ['n' => 1]);
        $deliveries->attempt($delivery);

        return (string) DB::table('automation_webhook_deliveries')->where('id', $delivery)->value('last_error');
    };

    // Docker: the real egress proxy of the stack answers.
    expect($word())->toBe('not_allowed_out');
    // A managed host: the guard inside the app (ADR 0030) refuses before a connection.
    config(['egress.mode' => 'app']);
    app()->forgetInstance(Illuminate\Http\Client\Factory::class);
    Http::clearResolvedInstances();
    expect($word())->toBe('not_allowed_out');
});
