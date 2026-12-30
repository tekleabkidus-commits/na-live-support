<?php

declare(strict_types=1);

use App\Support\Logging\ScrubSecrets;
use App\Support\Logging\SecurityLogTap;
use App\Support\Secrets\LiveSecretValues;
use App\Support\Tenancy\ResolutionSource;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\LaravelCloudJsonFormatter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * SEC-08 + AC-08's log sink (Doc 02 §11, §18; step-12 rulings).
 *
 * Both SEC-08 clauses land here: every rendered record carries trace_id
 * (with tenant_id, C-14), and no password, code, token or secret reaches the
 * rendered sink. The sink under test is the REAL `single` channel — tap,
 * processors, formatter — with only its file path repointed per test so the
 * scan is hermetic.
 *
 * THE COUNTING BAR (owner ruling): every absence assertion first proves its
 * scanner on a planted positive control — plant, detect, remove, then prove
 * absence. A scanner never shown finding a planted sentinel proves nothing.
 *
 * Division of labour (approved interpretation 2): the runtime processor
 * redacts by key/header shape; the guarantee AC-08 counts is the seeded
 * sweep at the bottom of this file. Sabotage (a) — a seeded password leaked
 * under an innocent key — must turn that sweep red, and did (see the S16
 * report's sabotage ledger).
 */

/**
 * Repoint the real `single` channel at a fresh scratch file and make it the
 * default sink for the current test. Everything else about the channel —
 * the tap, the processors, the formatter — is the production configuration.
 */
function scrubSinkFile(): string
{
    $path = sys_get_temp_dir().'/scrub-sink-'.bin2hex(random_bytes(8)).'.log';

    config([
        'logging.default' => 'stack',
        'logging.channels.stack.channels' => ['single'],
        'logging.channels.single.path' => $path,
    ]);

    Log::forgetChannel('stack');
    Log::forgetChannel('single');

    return $path;
}

function sinkContains(string $path, string $needle, bool $digitBoundary = false): bool
{
    $content = file_exists($path) ? (string) file_get_contents($path) : '';

    if ($digitBoundary) {
        // Approved interpretation 3: a 6-digit TOTP code is scanned with
        // digit boundaries so an incidental timestamp digit-run cannot
        // false-positive. Pre-authorized fallback if this ever flakes: pin
        // the challenge path's captured records instead, honestly labeled.
        return preg_match('/(?<![0-9])'.preg_quote($needle, '/').'(?![0-9])/', $content) === 1;
    }

    return str_contains($content, $needle);
}

it('SEC-08: every configured channel carries SecurityLogTap — null and emergency exempt by ruling', function (): void {
    $channels = config('logging.channels');
    $pinned = 0;

    foreach ($channels as $name => $channel) {
        if (in_array($name, ['null', 'emergency'], true)) {
            continue; // `null` discards records; `emergency` is Laravel's fixed-config fallback.
        }

        expect(in_array(SecurityLogTap::class, $channel['tap'] ?? [], true))->toBeTrue(
            sprintf('Channel "%s" ships without the SEC-08 tap — a new channel must carry it, not silently skip it.', $name),
        );
        $pinned++;
    }

    // The exemption list is safe only while this loop is non-vacuous.
    expect($pinned)->toBeGreaterThanOrEqual(8);
});

it('scrubs secret-shaped keys on the rendered sink and passes benign context through', function (): void {
    $path = scrubSinkFile();

    Log::info('scrub liveness probe', [
        'password' => 'FAKECRED-liveness-value-1',
        'reason' => 'benign-reason-survives',
    ]);

    // Detector liveness first: the write reached THIS file at all.
    expect(sinkContains($path, 'scrub liveness probe'))->toBeTrue('the probe never reached the sink — the scan below would be vacuous');
    expect(sinkContains($path, 'benign-reason-survives'))->toBeTrue('benign context was eaten — over-scrubbing breaks the logs SEC-08 wants kept useful');
    expect(sinkContains($path, ScrubSecrets::REDACTED))->toBeTrue();
    expect(sinkContains($path, 'FAKECRED-liveness-value-1'))->toBeFalse('a password-keyed value reached the rendered sink');
});

it('names the text that has no translation, and still hides a secret under "key"', function (): void {
    $path = scrubSinkFile();

    __('fixture.no_such_text', [], 'am');
    __('Call +251900001234', [], 'en');
    Log::warning('fixture', ['key' => 'fixture-real-secret']);

    expect(sinkContains($path, '"translation":"fixture.no_such_text"'))->toBeTrue()
        ->and(sinkContains($path, '900001234'))->toBeFalse()
        ->and(sinkContains($path, 'fixture-real-secret'))->toBeFalse()
        ->and(sinkContains($path, '"key":"[scrubbed]"'))->toBeTrue();
});

it('scrubs the webhook auth headers in nested access-log shapes (step-11 inheritance)', function (): void {
    $path = scrubSinkFile();

    Log::info('access-log probe', [
        'request' => [
            'headers' => [
                'X-Telegram-Bot-Api-Secret-Token' => 'FAKECRED-header-telegram-9a',
                'X-Webhook-Signature' => 'FAKECRED-header-signature-9b',
                'Authorization' => 'Bearer FAKECRED-header-bearer-9c',
                'Cookie' => 'nlw_visitor=FAKECRED-header-cookie-9d',
                'Accept-Language' => 'am-ET',
            ],
        ],
    ]);

    expect(sinkContains($path, 'access-log probe'))->toBeTrue();
    expect(sinkContains($path, 'am-ET'))->toBeTrue('benign headers must survive — the access-log shape stays diagnosable');
    expect(sinkContains($path, 'X-Telegram-Bot-Api-Secret-Token'))->toBeTrue('the header NAME should remain visible; only the value is secret');

    foreach (['FAKECRED-header-telegram-9a', 'FAKECRED-header-signature-9b', 'FAKECRED-header-bearer-9c', 'FAKECRED-header-cookie-9d'] as $value) {
        expect(sinkContains($path, $value))->toBeFalse(sprintf('header credential %s reached the rendered sink', $value));
    }
});

it('never scrubs identifier suffixes — token_id and key_id stay traceable', function (): void {
    $path = scrubSinkFile();

    Log::info('identifier probe', [
        'token_id' => '01890000-0000-7000-8000-00000000aaaa',
        'key_id' => '01890000-0000-7000-8000-00000000bbbb',
        'attempt_count' => 3,
    ]);

    expect(sinkContains($path, '01890000-0000-7000-8000-00000000aaaa'))->toBeTrue();
    expect(sinkContains($path, '01890000-0000-7000-8000-00000000bbbb'))->toBeTrue();
});

it('SEC-08/C-14: every rendered record carries trace_id and tenant_id', function (): void {
    $path = scrubSinkFile();

    $tenant = createTenant();
    $traceId = app(TenantContext::class)->correlationId();

    Log::info('trace probe');

    expect(sinkContains($path, 'trace probe'))->toBeTrue();
    expect(sinkContains($path, $traceId))->toBeTrue('the record shipped without the bound correlation id (SEC-08 clause 1)');
    expect(sinkContains($path, (string) $tenant->getKey()))->toBeTrue('the record shipped without tenant_id (C-14)');
});

it('SEC-08/C-14: a trace_id whose digits look like a phone number still reaches the log whole', function (string $traceId): void {
    $path = scrubSinkFile();
    $tenant = createTenant();
    app(TenantContext::class)->bind((string) $tenant->getKey(), ResolutionSource::StaffSession, $traceId);

    // The same digits, not as an ID: the line below proves the phone rule was awake for them.
    preg_match('/0[79](?:-?\d){8}/', $traceId, $phoneShaped);
    Log::info('planted trace probe', ['detail' => 'call '.$phoneShaped[0].' today', 'request_ref' => $traceId]);

    $content = (string) file_get_contents($path);
    expect($content)->toContain('planted trace probe')
        ->toContain('"trace_id":"'.$traceId.'"')
        ->toContain('"request_ref":"'.$traceId.'"')
        ->toContain('"detail":"call '.ScrubSecrets::REDACTED.' today"');
})->with([
    'inside the last group' => ['01890000-0000-7000-8000-a0912345678f'],
    'across two groups' => ['01890000-0000-7000-8a09-12345678abcd'],
    'in capitals' => ['01890000-0000-7000-8000-A0712345678F'],
]);

it('SEC-08: only a value that is an ID and nothing else is left alone', function (): void {
    $path = scrubSinkFile();
    $id = '01890000-0000-7000-8000-a0912345678f';
    $secret = '01890000-0000-7000-8000-a0712345678e';
    LiveSecretValues::register($secret);

    try {
        Log::info('whole value probe', [
            'phone_inside_text' => 'my number is 0900001234, ref '.$id,
            'phone_alone' => '+251-900001234',
            'id_then_phone' => $id.' 0900004321',
            'id_with_newline' => $id."\n",
            // A credential stays a credential, also when its format is a UUID.
            'access_token' => $id,
            'innocent' => $secret,
        ]);
    } finally {
        LiveSecretValues::clear();
    }

    $content = (string) file_get_contents($path);
    expect($content)->toContain('whole value probe');
    foreach (['0900001234', '900001234', '0900004321', '0912345678', $secret, '0712345678'] as $value) {
        expect(str_contains($content, $value))->toBeFalse("{$value} reached the rendered sink");
    }
});

/** What the database itself answers to this query, with the values it repeats. */
function refusedQuery(string $sql, array $values): QueryException
{
    try {
        DB::transaction(fn () => DB::statement($sql, $values));
    } catch (QueryException $e) {
        return $e;
    }

    throw new LogicException('the planted query was accepted');
}

/** @return array<string, mixed> the last line, as Laravel Cloud's own formatter writes it */
function hostedLogLine(Throwable $e): array
{
    $path = scrubSinkFile();
    config([
        'logging.channels.single.formatter' => LaravelCloudJsonFormatter::class,
        'logging.channels.single.formatter_with' => ['includeStacktraces' => true],
    ]);
    report($e);

    $lines = array_filter(explode("\n", (string) file_get_contents($path)));

    return json_decode((string) end($lines), true, flags: JSON_THROW_ON_ERROR);
}

it('C-13: a phone number or a bot token inside an exception, or in the one before it, does not reach the log', function (): void {
    $token = '700000001:AAFAKECRED-exception-token-000000000';
    $cause = new RuntimeException("cause: call 0900001234 with {$token}");
    $line = hostedLogLine(new RuntimeException("planted fault: call +251-900004321 with {$token}", 0, $cause));
    $address = hostedLogLine(new RuntimeException("no answer from https://api.telegram.org/bot{$token}/sendMessage"));

    expect($line['context']['exception']['message'])->toStartWith('planted fault: call ')
        ->and($line['context']['exception']['previous']['message'])->toStartWith('cause: call ');
    foreach (['0900001234', '900004321', $token] as $value) {
        expect(str_contains(json_encode([$line, $address], JSON_THROW_ON_ERROR), $value))->toBeFalse("{$value} reached the rendered sink");
    }
});

it('C-13: a failed query is logged with its statement and error code, without the values', function (string $sql, array $values, string $code, string $says): void {
    DB::statement('create temporary table planted_rows (id uuid not null, body text) on commit drop');
    $fault = refusedQuery($sql, $values);
    foreach ($values as $value) {
        expect($fault->getMessage())->toContain($value); // the detector: the value is there to be removed
    }

    // Reported as it is, and as the cause of another exception that repeats its text.
    foreach ([$fault, new RuntimeException('import stopped: '.$fault->getMessage(), 0, $fault)] as $reported) {
        $line = hostedLogLine($reported);
        $exception = $line['context']['exception'];
        $query = $exception['sql'] ?? null ? $exception : $exception['previous'];

        foreach ($values as $value) {
            foreach (preg_split('/\R/', $value) ?: [] as $part) {
                expect(str_contains(json_encode($line, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $part))
                    ->toBeFalse("\"{$part}\" reached the rendered sink");
            }
        }
        expect($line['message'])->toContain("SQLSTATE[{$code}]")->toContain($says)
            ->and($query['message'])->toContain("SQLSTATE[{$code}]")->toContain($says)
            ->and($query['error_code'])->toBe($code)
            ->and($query['sql'])->toBe($sql)
            ->and($query['connection'])->toBe($fault->getConnectionName())
            ->and($query['previous']['class'])->toBe(PDOException::class);
    }
})->with([
    'the database repeats the value in its first line' => [
        'select ?::uuid', ["Fixture Abebe\nገንዘቤ አልደረሰኝም"], '22P02', 'invalid input syntax for type uuid',
    ],
    'the database repeats the row in its DETAIL line' => [
        'insert into planted_rows (body) values (?)',
        ['Fixture Abebe (Connection: none, SQL: none) says hello'], '23502', 'null value in column',
    ],
    'only the statement holds the value' => [
        'select ?::text from planted_missing_table', ['Fixture Abebe says hello'], '42P01', 'does not exist',
    ],
]);

it('C-13: the text of a failed query is cut when it is logged without its exception', function (): void {
    $path = scrubSinkFile();
    $fault = refusedQuery('select ?::text from planted_missing_table', ['Fixture Abebe says hello']);

    Log::warning('planted job failed', ['ticket_id' => 'planted-ticket', 'error' => $fault->getMessage()]);

    expect((string) file_get_contents($path))->toContain('planted job failed')
        ->toContain('planted-ticket')
        ->toContain('SQLSTATE[42P01]')
        ->not->toContain('Fixture Abebe');
});

it('SEC-08: a normal exception still says what it is, what happened and where', function (): void {
    $cause = new InvalidArgumentException('the planted cause');
    $line = hostedLogLine($fault = new DomainException('planted: queue "billing" has no members', 7, $cause));

    expect($line['message'])->toBe('planted: queue "billing" has no members')
        ->and($line['context']['exception'])->toMatchArray([
            'class' => DomainException::class,
            'message' => 'planted: queue "billing" has no members',
            'error_code' => 7,
            'file' => __FILE__.':'.$fault->getLine(),
        ])
        ->and($line['context']['exception']['trace'][0])->toMatch('/\.php:\d+$/')
        ->and($line['context']['exception']['previous']['class'])->toBe(InvalidArgumentException::class)
        ->and($line['context']['exception']['previous']['message'])->toBe('the planted cause')
        ->and($line['extra']['trace_id'] ?? $line['context']['trace_id'] ?? null)->toBeString();
});

it('SEC-08: a database that cannot be reached is logged with every attempt and its connection, without the values', function (): void {
    $driver = "SQLSTATE[08006] [7] connection to server at \"planted\", port 5432 failed: SSL error\n"
        .'connection to server at "planted", port 5432 failed: FATAL:  sorry, too many clients already';
    $line = hostedLogLine(new QueryException('pgsql', 'select ?', ['Fixture Abebe'], new PDOException($driver)));
    $exception = $line['context']['exception'];

    foreach ([$line['message'], $exception['message'], $exception['previous']['message']] as $text) {
        expect($text)->toContain('SSL error')->toContain('too many clients already');
    }
    expect($exception['connection'])->toBe('pgsql')
        ->and(json_encode($line, JSON_THROW_ON_ERROR))->not->toContain('Fixture Abebe');
});

it('SEC-08: a damaged character does not empty the message, and an email address beside it is still removed', function (): void {
    $line = hostedLogLine(new RuntimeException("planted \xff file of fixture@example.test ሰላም"));

    foreach ([$line['message'], $line['context']['exception']['message']] as $text) {
        expect($text)->toContain('planted')->toContain('ሰላም')->not->toContain('fixture@example.test');
    }
});

it('a long chain of exceptions ends after five earlier ones', function (): void {
    $e = new RuntimeException('planted 0');
    foreach (range(1, 9) as $i) {
        $e = new RuntimeException("planted {$i}", 0, $e);
    }
    $written = json_encode(hostedLogLine($e)['context']['exception'], JSON_THROW_ON_ERROR);

    expect($written)->toContain('planted 9')->toContain('planted 4')->not->toContain('planted 3');
});

it('a real refused request logs WITH a trace_id and WITHOUT the presented secret', function (): void {
    $path = scrubSinkFile();

    [, $telegramKey] = webhookFixture('telegram_bot', [
        'header_secret_hash' => hash('sha256', SEEDED_TELEGRAM_HEADER_SECRET),
    ]);

    test()->postJson('https://localhost/api/webhooks/telegram', ['ping' => 'seeded'], [
        'Authorization' => 'Bearer '.$telegramKey,
        'X-Telegram-Bot-Api-Secret-Token' => SEEDED_WRONG_TELEGRAM_SECRET,
    ])->assertStatus(403);

    $content = (string) file_get_contents($path);

    expect($content)->toContain('webhook rejected');
    expect(preg_match('/webhook rejected.*"trace_id":"[0-9a-f-]{36}"/', $content))->toBe(
        1,
        'the refusal line carries no trace_id — SEC-08 clause 1 on a real request path',
    );
    expect(sinkContains($path, SEEDED_WRONG_TELEGRAM_SECRET))->toBeFalse();
    expect(sinkContains($path, $telegramKey))->toBeFalse();
});

it('AC-08: seeded credentials from every real flow are absent from the rendered log sink', function (): void {
    $path = scrubSinkFile();

    $minted = driveSeededCredentialFlows(mailOnDatabaseQueue: false);
    $sentinels = $minted['sentinels'];

    // Roster completeness guard: a shrunken driver must fail loudly, not
    // pass a smaller sweep. 21 = the credential classes Doc 02 minted.
    expect(count($sentinels))->toBeGreaterThanOrEqual(21);

    // The sink saw real traffic — the refusals above guarantee lines exist.
    $flowContent = (string) file_get_contents($path);
    expect(strlen($flowContent))->toBeGreaterThan(0);

    foreach ($sentinels as $name => $value) {
        expect($value)->not->toBe('');
        $digitBoundary = $name === 'totp_code';

        // Positive control per sentinel: plant → detect → remove → gone.
        file_put_contents($path, $flowContent."PLANTED {$name} {$value}\n");
        expect(sinkContains($path, $value, $digitBoundary))->toBeTrue(
            sprintf('scanner failed its positive control for %s — the absence check below would prove nothing', $name),
        );
        file_put_contents($path, $flowContent);

        expect(sinkContains($path, $value, $digitBoundary))->toBeFalse(
            sprintf('seeded credential "%s" leaked into the rendered log sink (AC-08)', $name),
        );
    }
});
