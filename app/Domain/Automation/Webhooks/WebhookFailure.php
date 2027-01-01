<?php

declare(strict_types=1);

namespace App\Domain\Automation\Webhooks;

use App\Support\Egress\EgressRefused;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Http\Client\RequestException;
use Throwable;

/**
 * Why a try did not arrive, as one stable word for the delivery log. The text of the HTTP library is not kept: it
 * repeats the whole address, and the path of a webhook address can hold a key of the receiver.
 */
final class WebhookFailure
{
    /** Every word the log can hold besides `http_<status>`; the screen has a sentence for each. */
    public const WORDS = [
        'not_allowed_out', 'no_answer_in_time', 'host_not_found', 'certificate', 'not_reached',
        'destination_inactive', 'unsigned_refused',
    ];

    public static function word(Throwable $e): string
    {
        // An answer without a secure connection to the target is the egress proxy's: this host is not on its list.
        if ($e instanceof RequestException && $e->response->status() === 403 && in_array($e->response->handlerStats()['appconnect_time'] ?? null, [0, 0.0], true)) {
            return 'not_allowed_out';
        }
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof EgressRefused || $cause instanceof WebhookDestinationRefused) {
                return 'not_allowed_out';
            }
            if ($cause instanceof ConnectException) {
                return match ($cause->getHandlerContext()['errno'] ?? null) {
                    CURLE_COULDNT_RESOLVE_HOST => 'host_not_found',
                    CURLE_OPERATION_TIMEDOUT => 'no_answer_in_time',
                    CURLE_SSL_CONNECT_ERROR, CURLE_SSL_CERTPROBLEM, CURLE_SSL_CIPHER, CURLE_SSL_CACERT, CURLE_SSL_CACERT_BADFILE => 'certificate',
                    default => 'not_reached',
                };
            }
        }

        return 'not_reached';
    }

    /** What the screen may show of a stored line; anything from before these words counts as "not reached". */
    public static function known(?string $stored): ?string
    {
        return match (true) {
            $stored === null, $stored === '' => null,
            in_array($stored, self::WORDS, true), preg_match('/^http_\d{3}$/', $stored) === 1 => $stored,
            default => 'not_reached',
        };
    }
}
