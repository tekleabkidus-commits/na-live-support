<?php

declare(strict_types=1);

namespace App\Support\Realtime;

use App\Events\Realtime\AccessChanged;
use App\Jobs\Realtime\CloseLiveConnections;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Doc 07 SEC-01 / Doc 03 FR-07 / Doc 02 FR-12 — cutting an open live connection.
 *
 * A socket is authorized once, when it subscribes. After that the WebSocket server
 * keeps delivering, whatever happens to the person's rights. So whoever takes rights
 * away calls rightsChanged(), and two independent things follow:
 *
 *   1. CLOSE — the server is told to disconnect the user (close()). Their page
 *      reconnects and every channel is authorized again, against the new rights.
 *   2. RECHECK — the page is told on the user's own channel to drop its channels and
 *      ask again (recheck()). This one exists because the first can fail quietly:
 *      Reverb 1.11 walks EVERY connection of the app and stops with a 500 at the first
 *      one without a user id, and with several Reverb servers it answers 200 before
 *      the other servers have tried at all.
 *
 * THE ORDER IS THE CONTRACT: save, forget the cached rights, close. Closing first would
 * let the page come back and be authorized from the old cache. CloseLiveConnections
 * holds that order in one place.
 */
final class LiveConnections
{
    /** One job closes at most this many people at once (a role can have hundreds). */
    public const PER_JOB = 25;

    private const TIMEOUT_SECONDS = 2;

    public function __construct(private readonly TenantContext $context) {}

    /**
     * These people's rights changed. Queued, and only after the change is committed
     * (the bus dispatches after commit, C-06).
     *
     * @param  list<string>  $userIds
     */
    public function rightsChanged(array $userIds): void
    {
        $userIds = array_values(array_unique($userIds));
        if ($userIds === [] || ! $this->context->isBound()) {
            return;
        }

        foreach (array_chunk($userIds, self::PER_JOB) as $chunk) {
            try {
                dispatch(new CloseLiveConnections($chunk));
            } catch (Throwable $e) {
                // The rights change itself is saved and must not be undone by this.
                $this->recordFailure($chunk, 0, 'could not queue the close: '.$e->getMessage(), final: true);
            }
        }
    }

    /** Tell the user's open pages to drop their channels and ask for them again. */
    public function recheck(string $tenantId, string $userId): void
    {
        AccessChanged::dispatch($tenantId, $userId);
    }

    /**
     * One of the user's sessions ended; their rights did not change. Each open page asks the
     * server whether it is still signed in, and stops listening when it is not.
     *
     * Not recheck(): the signal is queued, so it also reaches the page whose own sign-in pushed
     * out the oldest session (FR-10) — which then went read-only seconds after it opened.
     */
    public function sessionEnded(string $tenantId, string $userId): void
    {
        AccessChanged::dispatch($tenantId, $userId, AccessChanged::SESSION_ENDED);
    }

    /**
     * Ask the WebSocket server to disconnect these users, all at the same time.
     *
     * @param  list<string>  $userIds
     * @return array<string, string> the users it failed for, with the reason
     */
    public function close(array $userIds): array
    {
        if ($userIds === [] || ! $this->configured()) {
            return []; // no WebSocket server is configured, so nobody has a connection
        }

        // Only the container's own self-signed certificate goes unchecked (ADR 0029).
        $verify = config('services.reverb.verify_tls') === true;

        try {
            /** @var array<string, Response|Throwable> $answers */
            $answers = Http::pool(function (Pool $pool) use ($userIds, $verify): void {
                foreach ($userIds as $userId) {
                    $pool->as($userId)->withOptions(['verify' => $verify])->timeout(self::TIMEOUT_SECONDS)
                        ->send('POST', $this->signedUrl('POST', sprintf('/users/%s/terminate_connections', $userId)));
                }
            });
        } catch (Throwable $e) {
            return array_fill_keys($userIds, $e->getMessage());
        }

        $failed = [];
        foreach ($userIds as $userId) {
            $answer = $answers[$userId] ?? null;
            // A refused call does not throw (the S9 401 was invisible for that reason).
            if (! $answer instanceof Response) {
                $failed[$userId] = $answer instanceof Throwable ? $answer->getMessage() : 'no answer';
            } elseif (! $answer->successful()) {
                $failed[$userId] = 'HTTP '.$answer->status();
            }
        }

        return $failed;
    }

    /**
     * Everyone who has a live staff connection now, read from the WebSocket server itself
     * (each staff page listens on its user's own channel).
     *
     * @return list<array{tenant_id: string, user_id: string}>
     */
    public function connected(): array
    {
        if (! $this->configured()) {
            return [];
        }

        $channels = Http::withOptions(['verify' => config('services.reverb.verify_tls') === true])
            ->timeout(self::TIMEOUT_SECONDS)
            ->send('GET', $this->signedUrl('GET', '/channels', ['filter_by_prefix' => 'private-tenant.']))
            ->throw()
            ->json('channels');

        $people = [];
        foreach (array_keys(is_array($channels) ? $channels : []) as $channel) {
            if (preg_match('/^private-tenant\.([0-9a-f-]{36})\.user\.([0-9a-f-]{36})$/', (string) $channel, $m) === 1) {
                $people[] = ['tenant_id' => $m[1], 'user_id' => $m[2]];
            }
        }

        return $people;
    }

    /** @param list<string> $userIds */
    public function recordFailure(array $userIds, int $attempt, string $reason, bool $final): void
    {
        $context = [
            'metric' => $final ? 'realtime.close_gave_up' : 'realtime.close_failed',
            'user_ids' => $userIds,
            'attempt' => $attempt,
            'error' => $reason,
        ];
        $final
            ? logger()->error('A live connection could not be closed; the page was told to check its rights', $context)
            : logger()->warning('Closing a live connection failed; it will be tried again', $context);
    }

    private function configured(): bool
    {
        return $this->config('reverb.apps.apps.0.app_id') !== ''
            && $this->config('reverb.apps.apps.0.key') !== ''
            && $this->config('reverb.apps.apps.0.secret') !== '';
    }

    /**
     * A Pusher-signed address on the INTERNAL host (REVERB_HOST is what a browser dials).
     *
     * What Reverb verifies (read in vendor, Controller::verifySignature): the query string only,
     * sorted and joined RAW as `key=value&…`; and body_md5 as soon as the body is not empty — so
     * the body stays truly empty (send(), never post(), which would send `[]`).
     *
     * @param  array<string, string>  $query
     */
    private function signedUrl(string $method, string $path, array $query = []): string
    {
        $path = sprintf('/apps/%s%s', $this->config('reverb.apps.apps.0.app_id'), $path);
        $params = [
            'auth_key' => $this->config('reverb.apps.apps.0.key'),
            'auth_timestamp' => (string) CarbonImmutable::now()->getTimestamp(),
            'auth_version' => '1.0',
        ] + $query;
        ksort($params);
        $signed = implode('&', array_map(
            static fn (string $k, string $v): string => $k.'='.$v,
            array_keys($params),
            array_values($params),
        ));

        return sprintf(
            'https://%s:%s%s?%s',
            $this->config('services.reverb.internal_host', 'reverb'),
            $this->config('services.reverb.internal_port', '8080'),
            $path,
            http_build_query($params + [
                'auth_signature' => hash_hmac('sha256', "{$method}\n{$path}\n{$signed}", $this->config('reverb.apps.apps.0.secret')),
            ]),
        );
    }

    private function config(string $key, string $fallback = ''): string
    {
        $value = config($key);

        return is_scalar($value) && (string) $value !== '' ? (string) $value : $fallback;
    }
}
