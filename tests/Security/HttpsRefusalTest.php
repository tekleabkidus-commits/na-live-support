<?php

declare(strict_types=1);

use App\Models\User;
use App\Support\Tenancy\TenantContext;

/**
 * SEC-06: "Auth refuses to operate over plain HTTP in any environment."
 *
 * The phrase that makes this hard is IN ANY ENVIRONMENT. Laravel's stock posture
 * is the opposite — secure cookies and HTTPS URLs are usually switched on for
 * production only — so the easy implementation ("enforce when APP_ENV=production")
 * would read as done and be exactly what the spec forbids. These tests therefore
 * run in the TESTING environment and assert refusal there: if someone reintroduces
 * an environment carve-out, this suite goes red rather than passing quietly in the
 * one environment nobody browses.
 *
 * The transport is enforced twice, independently, and both layers matter:
 *   - Caddy answers :80 with a 308 redirect and serves nothing (docker/app/Caddyfile).
 *   - This middleware refuses a cleartext request that reaches PHP anyway — which
 *     is what happens when a reverse proxy is misconfigured, the classic way an
 *     "HTTPS site" quietly serves cleartext to anyone inside the perimeter.
 */
function secureActor(): User
{
    $tenant = createTenant();
    $user = asTenant($tenant, fn (): User => User::factory()->create());
    activateTenant($tenant);
    app(TenantContext::class)->clear();

    return $user;
}

it('refuses a cleartext request in the testing environment', function () {
    // Laravel's test client defaults to http://localhost — i.e. exactly the
    // cleartext case, without needing to simulate anything.
    $response = $this->get('http://localhost/');

    $response->assertStatus(426);
    expect($response->headers->get('Upgrade'))->toBe('TLS/1.2, HTTP/1.1');
});

it('refuses a cleartext API request with the problem-details shape', function () {
    $response = $this->getJson('http://localhost/api/staff/settings');

    $response->assertStatus(426)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'insecure_transport')
        ->assertJsonStructure(['type', 'title', 'status', 'code', 'detail', 'trace_id']);
});

it('serves the same request over TLS', function () {
    // `/` is the front door now: over TLS it answers (a guest is sent to the login card, which is served).
    $this->get('https://localhost/')->assertRedirect('https://localhost/login');
    $this->get('https://localhost/login')->assertOk();
});

it('refuses cleartext even when the app believes it is production', function () {
    // The carve-out that would silently satisfy every other test in this file:
    // "enforce only outside local/testing". Asserting refusal under BOTH
    // environments is what closes it.
    app()->detectEnvironment(fn () => 'production');

    $this->get('http://localhost/')->assertStatus(426);
});

it('honours a trusted proxy\'s X-Forwarded-Proto rather than double-refusing', function () {
    // Behind a TLS-terminating load balancer (Doc 18 FR-12's production shape),
    // PHP sees a cleartext connection carrying X-Forwarded-Proto: https. Refusing
    // that would make the middleware unusable in exactly the deployment it is
    // meant to protect — so the check reads the resolved scheme, and the trusted
    // proxy configuration is what decides whether the header is believed.
    config(['app.url' => 'https://localhost']);

    $response = $this->withServerVariables([
        'HTTP_X_FORWARDED_PROTO' => 'https',
        'REMOTE_ADDR' => '10.0.0.1',
    ])->get('http://localhost/');

    $response->assertOk();
})->skip('Trusted-proxy configuration is Doc 18 FR-12 infrastructure work; the header is not trusted yet, and trusting it before the proxy exists would be a spoofable bypass.');

/*
 * Doc 18 FR-12 / ADR 0029: on a managed host TLS ends at its edge. One EXACT
 * address is believed; everything below is a way someone else could try to be it.
 */
function forwardedAs(Tests\TestCase $test, string $remoteAddr, string $url = 'http://localhost/login'): Illuminate\Testing\TestResponse
{
    return $test->withServerVariables([
        'HTTP_X_FORWARDED_PROTO' => 'https',
        'HTTP_X_FORWARDED_FOR' => '203.0.113.7',
        'REMOTE_ADDR' => $remoteAddr,
    ])->get($url);
}

it('believes X-Forwarded-Proto from the one configured edge address', function () {
    config(['trustedproxy.proxies' => ['172.30.250.10']]);

    forwardedAs($this, '172.30.250.10')->assertOk();
    // The real client, not the edge: per-IP login throttling depends on this.
    expect(request()->ip())->toBe('203.0.113.7');
});

it('refuses the same header from any other address, and from everyone by default', function () {
    config(['trustedproxy.proxies' => ['172.30.250.10']]);
    forwardedAs($this, '172.30.250.11')->assertStatus(426);
    forwardedAs($this, '198.51.100.20')->assertStatus(426);

    config(['trustedproxy.proxies' => []]);
    forwardedAs($this, '172.30.250.10')->assertStatus(426);
});

it('is not opened by the framework\'s hosting-provider host names', function () {
    // TrustProxies trusts EVERYONE when its config is null and the Host header ends in
    // .on-forge.com — a value the client chooses. The config must never be null.
    expect(config('trustedproxy.proxies'))->toBe([]);

    forwardedAs($this, '198.51.100.20', 'http://anything.on-forge.com/login')->assertStatus(426);
});

it('drops wildcards and ranges from TRUSTED_PROXIES: an exact address or nothing', function () {
    $read = static function (string $value): mixed {
        $_ENV['TRUSTED_PROXIES'] = $_SERVER['TRUSTED_PROXIES'] = $value;
        try {
            return (require config_path('trustedproxy.php'))['proxies'];
        } finally {
            unset($_ENV['TRUSTED_PROXIES'], $_SERVER['TRUSTED_PROXIES']);
        }
    };

    expect($read('*'))->toBe([])
        ->and($read('**'))->toBe([])
        ->and($read('REMOTE_ADDR'))->toBe([])
        ->and($read('0.0.0.0/0'))->toBe([])
        ->and($read('172.30.250.10, *'))->toBe(['172.30.250.10']);
});

it('never believes a forwarded host, even from the edge', function () {
    config(['trustedproxy.proxies' => ['172.30.250.10']]);

    $this->withServerVariables([
        'HTTP_X_FORWARDED_PROTO' => 'https',
        'HTTP_X_FORWARDED_HOST' => 'evil.example',
        'REMOTE_ADDR' => '172.30.250.10',
    ])->get('http://localhost/login')->assertOk();

    expect(request()->getHost())->toBe('localhost');
});

/*
 * ADR 0029: on Laravel Cloud every caller is the platform's edge, so every caller is
 * trusted — which makes the FIRST address in X-Forwarded-For the visitor's own claim.
 */
it('takes the visitor address from the edge, never from what the visitor typed', function (array $headers, string $expected) {
    config(['trustedproxy.proxies' => '*', 'trustedproxy.edge_client_address' => true]);

    $this->withServerVariables($headers + ['HTTP_X_FORWARDED_PROTO' => 'https', 'REMOTE_ADDR' => '10.0.0.9'])
        ->get('http://localhost/login')->assertOk();

    expect(request()->ip())->toBe($expected);
})->with([
    'the edge header wins over a typed chain' => [['HTTP_X_FORWARDED_FOR' => '203.0.113.66, 198.51.100.7', 'HTTP_CF_CONNECTING_IP' => '198.51.100.7'], '198.51.100.7'],
    'without it, the last hop, not the first' => [['HTTP_X_FORWARDED_FOR' => '203.0.113.66, 198.51.100.7'], '198.51.100.7'],
    'nonsense is dropped' => [['HTTP_X_FORWARDED_FOR' => 'evil, 1.2.3'], '10.0.0.9'],
    'IPv6 visitors' => [['HTTP_CF_CONNECTING_IP' => '2001:db8::7'], '2001:db8::7'],
]);

it('ignores the edge header everywhere else', function () {
    $this->withServerVariables(['HTTP_CF_CONNECTING_IP' => '203.0.113.66', 'REMOTE_ADDR' => '198.51.100.20'])
        ->get('https://localhost/login')->assertOk();

    expect(config('trustedproxy.edge_client_address'))->toBeFalse()
        ->and(request()->ip())->toBe('198.51.100.20');
});

it('marks the session cookie secure and http-only in every environment', function () {
    // FR-10's cookie flags. Same reasoning as above: asserted in testing, where
    // the stock framework default would be to relax them.
    expect(config('session.secure'))->toBeTrue()
        ->and(config('session.http_only'))->toBeTrue()
        ->and(config('session.same_site'))->toBe('lax');
});
