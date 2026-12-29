<?php

declare(strict_types=1);

namespace App\Support\Logging;

use App\Support\Secrets\LiveSecretValues;
use Illuminate\Database\QueryException;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use Monolog\Utils;
use Throwable;

/**
 * Redacts secret-shaped context off every log record (Doc 02 SEC-08; C-13).
 *
 * WHAT THIS IS AND IS NOT (the step-12 division of labour, owner-approved):
 * this processor is the defence-in-depth layer — it redacts by KEY SHAPE, so a
 * credential logged under an honest name (`password`, `two_factor_secret`,
 * `X-Telegram-Bot-Api-Secret-Token` in an access-log header map) can never
 * reach a sink whatever code path logged it. It cannot recognise a secret
 * VALUE hiding under an innocent key — no runtime scrubber can — which is why
 * the guarantee AC-08 actually counts is the seeded-credential sweep in
 * tests/Security/LogScrubberTest.php: real flows, real sentinel values,
 * scanned for in the rendered sink. Sabotage (a) in that suite leaks a seeded
 * password under an innocent key precisely to prove the sweep catches what
 * this processor structurally cannot.
 *
 * KEY MATCHING. Keys are normalised (lowercased, `-`/space → `_`) and then:
 *   - keys ending `_id` or `_count` always pass — identifiers and counters
 *     are what tracing needs, and `token_id`/`key_id` are not credentials;
 *   - exact matches on the short generic names (`code`, `codes`, `key`,
 *     `pin`) are redacted — a 2FA code logs as `code`, and over-scrubbing is
 *     the safe direction;
 *   - any key CONTAINING a needle (`password`, `secret`, `token`, …) is
 *     redacted, which covers the webhook header names in nested header-map
 *     shapes (`x_telegram_bot_api_secret_token` contains two needles) without
 *     a special case per header.
 *
 * Arrays recurse (access-log shapes are nested); anything deeper than the
 * depth cap is redacted wholesale — the safe direction again. The MESSAGE
 * string is deliberately untouched by KEY matching: free text has no keys to
 * match, so message-level leaks are the seeded sweep's to catch, and it does.
 *
 * NFR-06 AMENDMENT (Doc 05, ruling A-19): two VALUE-shape patterns join the
 * key-shape rule — the Telegram bot-token format and the api.telegram.org
 * file-URL format (T-07: file URLs CONTAIN the token). These are the only
 * value patterns because they are the only formats precise enough to carry
 * near-zero false-positive risk; they apply to string values at every depth
 * AND to the message string, since a token is a token wherever it lands.
 * tests/Security/TelegramScrubberPatternsTest.php proves both with planted
 * positive controls on the rendered sink.
 *
 * EXCEPTIONS AND FAILED QUERIES (C-13). An exception becomes an array of plain texts here, and
 * they are cleaned like every other text. A failed query is logged with its statement (`sql`)
 * and its error code, never with its values.
 */
final class ScrubSecrets implements ProcessorInterface
{
    public const REDACTED = '[scrubbed]';

    private const MAX_DEPTH = 8;

    /** An exception is written with at most this many earlier ones; with them it stays inside MAX_DEPTH. */
    private const MAX_PREVIOUS = 5;

    /** Substring matches, on the normalised key. */
    private const NEEDLES = [
        'password',
        'secret',
        'token',
        'signature',
        'hmac',
        'authorization',
        'cookie',
        'recovery',
        'otp',
        'credential',
        'api_key',
        'private_key',
    ];

    /** Exact matches only — too generic to be substrings. */
    private const EXACT = ['code', 'codes', 'key', 'pin'];

    /** Identifier/counter suffixes that always pass (they are not secrets). */
    private const EXEMPT_SUFFIXES = ['_id', '_count'];

    /**
     * NFR-06 value-shape patterns (Doc 05): the bot-token format BotFather
     * issues, and the file-download URL that embeds it (T-07). File-URL first:
     * scrubbing the whole URL beats leaving `api.telegram.org/file/[scrubbed]`
     * fragments behind.
     *
     * SEC-03 DISCHARGE (Doc 08 carry; ruling R-D09-1, S09 step 1): phone and
     * email VALUE patterns join the roster BEFORE the platform's first
     * external egress of conversation text (Doc 09) starts logging provider
     * request/response context — exactly where phone/email values begin to
     * flow. Key-shape scrubbing cannot catch a phone under `detail` or an
     * email inside the message string; these patterns must. Order matters:
     * email before phones, so an address whose local part is phone-shaped is
     * scrubbed WHOLE, never left as `[scrubbed]@domain`.
     *
     * BROAD PATTERN + EXPLICIT ALLOWLIST (the platform-notes law — never a
     * sweep narrowed to survive its own guard). Over-scrubbing is the safe
     * direction (this file's own header): the phone patterns tolerate
     * space/dash separators and will occasionally eat a phone-shaped digit
     * run that was not a phone; that trade is deliberate and documented.
     */
    private const VALUE_PATTERNS = [
        '~https?://api\.telegram\.org/file/\S+~i',
        '/(?<!\d)\d{6,12}:[A-Za-z0-9_-]{30,}(?![A-Za-z0-9_-])/',
        // Email addresses — the standard shape, every depth + the message. No `u` flag: with it one damaged
        // character made the whole text empty.
        '/[A-Za-z0-9._%+-]+@[A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?\.[A-Za-z]{2,}/',
        // E.164 phones, separator-tolerant: "+251912345678", "+251-900001234",
        // "+251 91 234 5678" — 7..15 total digits per the ITU bound.
        '/\+\d{1,3}(?:[\s-]?\d){6,12}(?!\d)/',
        // Local Ethiopian format: 09/07 + 8 digits, separator-tolerant
        // (R-D09-1 names both formats; 07 covers the 7-series mobiles).
        '/(?<!\d)0[79](?:[\s-]?\d){8}(?!\d)/',
        // RIDER 1 (SCHEMA AMENDMENT 7, the C-13 interim; P-RIDER1-FIX): a
        // `vault://` REF names a secret's address and a Laravel-encrypter
        // CIPHERTEXT (base64 of the {"iv":…} envelope) is the secret at rest —
        // neither may reach a sink under an innocent key or inside the message.
        '~vault://[A-Za-z0-9_-]+/\S+~',
        '/eyJpdiI6[A-Za-z0-9+\/]{40,}={0,2}/',
    ];

    /**
     * OWNER RULING 2026-12-29 (C-14): a value that is, as a whole, an ID in the standard
     * UUID format is left alone by the patterns above. About 1 random ID in 1,600 has ten
     * digits in a row that read as a local phone number, and its log line then lost its
     * trace_id. The allowlist below cannot say this: it sees only the matched digits, not the
     * value around them. The WHOLE value or nothing: a phone number next to an ID is still
     * removed. Keys that name a secret and values known to be secret are redacted before this.
     */
    private const WHOLE_UUID = '/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/i';

    /**
     * Explicit allowlist consulted BEFORE value-pattern redaction: a match
     * survives only if one of these patterns accepts the WHOLE matched
     * string. Ships EMPTY — nothing benign is known to wear the shapes
     * above in a log record. Every future entry carries a citation to the
     * ruling or evidence that admitted it; narrowing a VALUE_PATTERN to
     * dodge a false positive is FORBIDDEN (the sweep-narrowed-to-survive-
     * its-own-guard law) — this allowlist is the only sanctioned relief,
     * and every addition re-plants the exact variant it exempts.
     *
     * A typed method rather than a const: the declared return type is the
     * extension point's contract, so the empty mechanism analyses as what
     * it is instead of as dead code.
     *
     * @return list<non-empty-string> regex patterns
     */
    private function valueAllowlist(): array
    {
        return [];
    }

    public function __invoke(LogRecord $record): LogRecord
    {
        // `extra` is scrubbed too: AttachLogContext only adds `_id`-suffixed
        // keys, but a future processor must not become an unscrubbed side door.
        return $record->with(
            message: $this->scrubValue($record->message),
            context: $this->scrub($record->context, 0),
            extra: $this->scrub($record->extra, 0),
        );
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private function scrub(array $values, int $depth): array
    {
        if ($depth >= self::MAX_DEPTH) {
            return [self::REDACTED];
        }

        foreach ($values as $key => $value) {
            if (is_string($key) && $this->isSecretShaped($key)) {
                $values[$key] = self::REDACTED;

                continue;
            }

            if (is_array($value)) {
                $values[$key] = $this->scrub($value, $depth + 1);

                continue;
            }

            if (is_string($value)) {
                $values[$key] = $this->scrubValue($value);
            }

            if ($value instanceof Throwable) {
                $values[$key] = $this->describe($value, 0);
            }
        }

        return $values;
    }

    /**
     * What a log line says about an exception. `error_code`, not `code`: a record can pass this processor
     * twice (SecurityLogTap), and `code` is a secret's name. The trace is places only, never arguments.
     *
     * @return array<string, mixed>
     */
    private function describe(Throwable $e, int $earlier): array
    {
        $trace = [];
        foreach ($e->getTrace() as $frame) {
            if (isset($frame['file'], $frame['line'])) {
                $trace[] = $frame['file'].':'.$frame['line'];
            }
        }

        $about = [
            'class' => Utils::getClass($e),
            'message' => $this->scrubValue($e->getMessage()),
            'error_code' => $e->getCode(),
            'file' => $e->getFile().':'.$e->getLine(),
            'trace' => $trace,
        ];
        if ($e instanceof QueryException) {
            $about['connection'] = $e->getConnectionName();
            $about['sql'] = $this->scrubValue($e->getSql());
        }
        if (($previous = $e->getPrevious()) !== null) {
            $about['previous'] = $earlier < self::MAX_PREVIOUS ? $this->describe($previous, $earlier + 1) : self::REDACTED;
        }

        return $about;
    }

    /**
     * Cuts a failed query's text where values can begin. That is the statement Laravel adds with the values
     * filled in; everything after PostgreSQL's first line (DETAIL and CONTEXT repeat rows and parameters);
     * and in class 22, "data exception", the first quote: there PostgreSQL quotes the value itself.
     * A connection that failed (`SQLSTATE[08006] [7]`) ran no query, and each line is one attempt: kept.
     */
    private function withoutQueryValues(string $value): string
    {
        $ends = [];
        foreach ([
            '/ \(Connection: .*?SQL: /s' => false,
            '/SQLSTATE\[(?:22\w{3}\][^"\r\n]*+(?=["\r\n])|(?!08006\] \[)\w+\][^\r\n]*+(?=[\r\n]))/' => true,
        ] as $pattern => $keepMatch) {
            $found = preg_match($pattern, $value, $match, PREG_OFFSET_CAPTURE);
            if ($found === false) {
                return self::REDACTED; // too large to read: nothing of it is known to be safe
            }
            if ($found === 1) {
                $ends[] = $match[0][1] + ($keepMatch ? strlen($match[0][0]) : 0);
            }
        }

        return $ends === [] ? $value : rtrim(substr($value, 0, min($ends))).' '.self::REDACTED;
    }

    /** NFR-06 + SEC-03: redact secret/PII value shapes wherever they appear. */
    private function scrubValue(string $value): string
    {
        // P-SCRUB-LIVE (Doc 14 STOP-G, countersigned): every secret VALUE revealed in
        // this request/job (VaultInterim::reveal) is redacted as an exact substring
        // BEFORE the shape patterns — the shape of a vendor token is unknowable, the
        // value is not. Bounded, ≥ 12 chars, cleared at the TenantContext clear points.
        foreach (LiveSecretValues::all() as $live) {
            if (str_contains($value, $live)) {
                $value = str_replace($live, self::REDACTED, $value);
            }
        }

        if (preg_match(self::WHOLE_UUID, $value) === 1) {
            return $value;
        }

        $value = $this->withoutQueryValues($value);

        $allowlist = $this->valueAllowlist();

        foreach (self::VALUE_PATTERNS as $pattern) {
            $value = (string) preg_replace_callback(
                $pattern,
                static function (array $match) use ($allowlist): string {
                    foreach ($allowlist as $allowed) {
                        if (preg_match($allowed, $match[0]) === 1) {
                            return $match[0];
                        }
                    }

                    return self::REDACTED;
                },
                $value,
            );
        }

        return $value;
    }

    private function isSecretShaped(string $key): bool
    {
        $normalised = str_replace(['-', ' '], '_', strtolower($key));

        foreach (self::EXEMPT_SUFFIXES as $suffix) {
            if (str_ends_with($normalised, $suffix)) {
                return false;
            }
        }

        if (in_array($normalised, self::EXACT, true)) {
            return true;
        }

        foreach (self::NEEDLES as $needle) {
            if (str_contains($normalised, $needle)) {
                return true;
            }
        }

        return false;
    }
}
