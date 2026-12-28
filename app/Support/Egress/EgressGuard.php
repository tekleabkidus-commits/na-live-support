<?php

declare(strict_types=1);

namespace App\Support\Egress;

use Closure;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Contracts\Config\Repository;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\UriInterface;

/**
 * The egress allowlist, enforced inside the application (Doc 04 SEC-03, ADR 0030), for a
 * host that cannot run docker/egress-proxy.
 *
 * It is a Guzzle middleware at the innermost position, below redirect handling, so every
 * hop of every request is checked — an allowed host cannot forward us to a forbidden one.
 * Every outgoing HTTP client in the platform is built with it; tests/Security/
 * EgressGuardTest fails when a client appears that is not.
 *
 * WHAT IT IS NOT. The proxy is a separate machine: code that was taken over still cannot
 * get past it. This is a check inside the same process, so it stops our own mistakes and
 * hostile addresses given to our code (SSRF), not hostile code. ADR 0030 records that.
 *
 * Exact host names over https:443, so there is nothing to resolve twice (DNS rebinding):
 * a name we do not control cannot be on the list, and TLS proves the one we reached.
 */
final class EgressGuard
{
    public function __construct(private readonly Repository $config) {}

    /** False only for the literal `proxy`: anything else, including a typo, is strict. */
    public function enforced(): bool
    {
        return $this->config->get('egress.mode') !== 'proxy';
    }

    /**
     * @param  string  ...$services  '' = the public list; otherwise one of our own services.
     *                               Named per client, so the media fetcher, which follows
     *                               addresses customers influence, can never be pointed at
     *                               our search server.
     */
    public function stack(string ...$services): HandlerStack
    {
        $stack = HandlerStack::create();

        if ($this->enforced()) {
            $stack->push($this->middleware(...$services), 'egress');
        }

        return $stack;
    }

    /** @param  array<string, mixed>  $options */
    public function client(array $options, string ...$services): Client
    {
        return new Client(['handler' => $this->stack(...$services)] + $options);
    }

    /** For the search package, which picks its own client when given null (Docker, unchanged). */
    public function searchClient(): ?Client
    {
        return $this->enforced() ? $this->client(['connect_timeout' => 5, 'timeout' => 30], 'search') : null;
    }

    /** @return Closure(callable): Closure */
    public function middleware(string ...$services): Closure
    {
        return fn (callable $next): Closure => function (RequestInterface $request, array $options) use ($next, $services): PromiseInterface {
            $refusal = $this->refusal($request->getUri(), $services === [] ? [''] : array_values($services));

            if ($refusal === null && ($options['verify'] ?? true) === false) {
                $refusal = 'certificate checking is switched off for it';
            }
            if ($refusal !== null) {
                return Create::rejectionFor(EgressRefused::for($request, $refusal));
            }

            // There is no proxy where this guard runs; the callers' setting names Docker's.
            unset($options['proxy']);

            $answer = $next($request, $options);

            return $answer instanceof PromiseInterface ? $answer : Create::promiseFor($answer);
        };
    }

    /**
     * Why this address is refused, in plain words; null when it is allowed.
     *
     * @param  list<string>  $services
     */
    public function refusal(UriInterface $uri, array $services = ['']): ?string
    {
        if ($uri->getScheme() !== 'https' || ! in_array($uri->getPort(), [null, 443], true)) {
            return 'only https on the normal port is allowed';
        }
        if ($uri->getUserInfo() !== '') {
            return 'the address contains a login';
        }

        $host = strtolower($uri->getHost());
        $reason = 'it is not on the list of allowed addresses';

        foreach ($services as $service) {
            if ($service !== '') {
                if ($this->isOwnService($service, $host)) {
                    return null;
                }

                continue;
            }

            $purpose = $this->config->array('egress.hosts')[$host] ?? null;
            if ($purpose === null) {
                continue;
            }
            if (! in_array($purpose, $this->config->array('egress.off'), true)) {
                return null;
            }
            $reason = 'this feature is switched off (EGRESS_OFF)';
        }

        return $reason;
    }

    /**
     * Is this address on the list, but for something the owner has switched off (EGRESS_OFF)?
     * False for an address that is not on the list at all: that is a mistake, not a decision.
     */
    public function switchedOff(string $url): bool
    {
        $purpose = $this->config->array('egress.hosts')[strtolower((string) parse_url($url, PHP_URL_HOST))] ?? null;

        return $this->enforced() && $purpose !== null && in_array($purpose, $this->config->array('egress.off'), true);
    }

    public function allowsSmtp(string $host): bool
    {
        return ! $this->enforced() || in_array(strtolower($host), $this->config->array('egress.smtp_hosts'), true);
    }

    private function isOwnService(string $service, string $host): bool
    {
        $rule = $this->config->array('egress.services')[$service] ?? null;
        if (! is_array($rule) || ! is_string($rule['host'] ?? null) || ! is_string($rule['provider'] ?? null)) {
            return false;
        }

        $configured = $this->config->get($rule['host']);
        if (! is_string($configured) || $configured === '') {
            return false;
        }
        $expected = strtolower(str_contains($configured, '://') ? (string) parse_url($configured, PHP_URL_HOST) : $configured);
        $names = [$expected];

        // Object storage may put the bucket in front of the host name.
        if (is_string($rule['bucket'] ?? null) && is_string($bucket = $this->config->get($rule['bucket']))) {
            $names[] = strtolower($bucket).'.'.$expected;
        }

        return str_ends_with($expected, $rule['provider']) && in_array($host, $names, true);
    }
}
