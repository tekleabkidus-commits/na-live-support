<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Media;

use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Log;
use SensitiveParameter;
use Throwable;

/**
 * attachmentAV over HTTPS, EU region (ADR 0031) — for a host that cannot run clamd.
 *
 * Request: POST {url}/scan/sync/binary, `x-api-key`, the raw bytes.
 * Answer:  {"status": "clean" | "infected" | "no", "finding": …}; "no" means the service
 * could not scan the file (a password-protected archive, for example).
 *
 * WHAT LEAVES: the bytes of the file and nothing else — no file name, no customer, no
 * company, no message id. WHAT IS LOGGED: why a scan gave no answer, never the file.
 */
final class HostedScanner implements MediaScanner
{
    /** The service's own limit for this call. */
    private const MAX_BYTES = 10 * 1024 * 1024;

    public function __construct(
        private readonly HttpFactory $http,
        private readonly string $url,
        #[SensitiveParameter] private readonly string $key,
        private readonly string $proxy,
        private readonly int $timeoutSeconds,
    ) {}

    public function scan($stream): array
    {
        if ($this->key === '') {
            return $this->unavailable('no_key');
        }

        $bytes = stream_get_contents($stream, self::MAX_BYTES + 1);
        if ($bytes === false || strlen($bytes) > self::MAX_BYTES) {
            return $this->unavailable($bytes === false ? 'unreadable' : 'too_large');
        }

        try {
            $response = $this->http
                // No redirects: neither the file nor the key goes to a second address.
                ->withOptions(['proxy' => $this->proxy, 'allow_redirects' => false])
                ->connectTimeout(10)
                ->timeout($this->timeoutSeconds)
                ->acceptJson()
                ->withHeaders(['x-api-key' => $this->key])
                ->withBody($bytes, 'application/octet-stream')
                ->post($this->url.'/scan/sync/binary');

            if ($response->status() !== 200) {
                return $this->unavailable('http_'.$response->status());
            }

            $status = $response->json('status');
            $finding = $response->json('finding');
        } catch (Throwable $e) {
            return $this->unavailable(class_basename($e));
        }

        return match ($status) {
            'clean' => ['verdict' => ScanVerdict::Clean, 'signature' => null],
            'infected' => ['verdict' => ScanVerdict::Infected, 'signature' => is_string($finding) ? mb_substr($finding, 0, 200) : null],
            'no' => $this->unavailable('not_scannable') + ['of_this_file' => true],
            default => $this->unavailable('unknown_answer'),
        };
    }

    public function maxBytes(): int
    {
        return self::MAX_BYTES;
    }

    /** @return array{verdict: ScanVerdict, signature: null} */
    private function unavailable(string $reason): array
    {
        Log::warning('hosted virus scanner gave no verdict — media held in scanning (EC-11)', [
            'metric' => 'media.scan_unavailable',
            'reason' => $reason,
        ]);

        return ['verdict' => ScanVerdict::Unavailable, 'signature' => null];
    }
}
