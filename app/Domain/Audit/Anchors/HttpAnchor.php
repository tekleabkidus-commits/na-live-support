<?php

declare(strict_types=1);

namespace App\Domain\Audit\Anchors;

use Illuminate\Http\Client\Factory;
use RuntimeException;

/** POSTs the seal to a timestamping endpoint that the operator chose. Goes through the egress guard like every Http call (ADR 0030). */
final class HttpAnchor implements AnchorDriver
{
    public function __construct(private readonly Factory $http) {}

    public function write(array $seal): string
    {
        $endpoint = config('audit.anchor.http.endpoint');
        if (! is_string($endpoint) || ! str_starts_with($endpoint, 'https://')) {
            throw new RuntimeException('AUDIT_ANCHOR_URL must be an https address.');
        }
        $token = config('audit.anchor.http.token');
        $request = $this->http->timeout(15)->connectTimeout(5)->withHeaders(['Idempotency-Key' => $seal['tenant'].'-'.$seal['day']]);
        $response = (is_string($token) && $token !== '' ? $request->withToken($token) : $request)->withoutRedirecting()->asJson()->post($endpoint, $seal);
        if (! $response->successful()) {
            throw new RuntimeException('The anchor endpoint answered '.$response->status().'.');
        }
        $reference = $response->json('reference');

        return is_string($reference) && $reference !== '' ? mb_substr($reference, 0, 500) : 'accepted';
    }
}
