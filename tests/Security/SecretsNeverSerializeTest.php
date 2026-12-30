<?php

declare(strict_types=1);

use App\Mail\InvitationMail;
use App\Mail\PasswordResetMail;
use App\Models\AuthActionToken;
use App\Models\PersonalAccessToken;
use App\Models\TenantKey;
use App\Models\User;
use App\Models\UserRecoveryCode;
use App\Models\WebhookCredential;
use App\Support\Events\OutboxRelay;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/**
 * The C-13 secrets-never-serialize sweep + AC-08's non-log sinks
 * (Doc 02 SEC-08/AC-08; CLAUDE.md C-13; step-11 inheritance ruling).
 *
 * Sinks swept here: `jobs` (real serialized queue payloads on the database
 * driver), `outbox`, `audit_log`, and — after a genuine committed relay run —
 * `events`. Together with LogScrubberTest's rendered-log sink that is the
 * owner-recorded swept set; Reverb/Redis publish payloads stay out by the
 * same ruling (T-04's identifier-only design + the event catalog's
 * closed-payload rule police bus shapes).
 *
 * THE COUNTING BAR: per sink AND per sentinel, plant → detect → remove →
 * prove absence. DB-sink plants ride a savepoint (begin → insert → detect →
 * rollBack), which works even on audit_log where DELETE is revoked by grant.
 * The plants are direct inserts on purpose — the event catalog's closed
 * payloads mean no real writer CAN carry arbitrary text, and the control's
 * job is to prove the SCANNER, not the writer.
 *
 * NO EXCEPTION FOR MAIL (C-13; advisor ruling 2026-12-29). Until then the reset and invite
 * tokens were allowed in `queue = 'mail'` rows. Both mails are encrypted on the queue now, so
 * the sweep covers every queue and every credential.
 */

/** Whole rows JSON-encoded, so a leak in ANY column is caught, per tenant. */
function tenantSinkContent(string $table, array $tenants): string
{
    $chunks = [];

    foreach ($tenants as $tenantId) {
        $chunks[] = json_encode(asTenant($tenantId, fn () => DB::table($table)->get()->all()), JSON_THROW_ON_ERROR);
    }

    return implode("\n", $chunks);
}

function jobsSinkContent(): string
{
    return json_encode(DB::table('jobs')->get()->all(), JSON_THROW_ON_ERROR);
}

function sentinelInSink(string $content, string $value, bool $digitBoundary): bool
{
    if ($digitBoundary) {
        // Interpretation 3 (approved): TOTP codes scan with digit boundaries.
        return preg_match('/(?<![0-9])'.preg_quote($value, '/').'(?![0-9])/', $content) === 1;
    }

    return str_contains($content, $value);
}

it('AC-08/C-13: seeded credentials never serialize into jobs, outbox, or audit payloads', function (): void {
    $minted = driveSeededCredentialFlows(mailOnDatabaseQueue: true);
    $sentinels = $minted['sentinels'];
    $tenants = $minted['tenants'];

    expect(count($sentinels))->toBeGreaterThanOrEqual(21);

    $sinks = [
        'jobs' => fn (): string => jobsSinkContent(),
        'outbox' => fn (): string => tenantSinkContent('outbox', $tenants),
        'audit_log' => fn (): string => tenantSinkContent('audit_log', $tenants),
    ];

    // ── Per-sink positive control: plant → detect → savepoint-rollback → gone ──
    foreach ($sinks as $name => $content) {
        $plant = 'FAKECRED-PLANT-'.$name;
        expect($content())->not->toContain($plant);

        DB::beginTransaction();
        match ($name) {
            'jobs' => DB::table('jobs')->insert([
                'queue' => 'plant-probe',
                'payload' => json_encode(['note' => $plant], JSON_THROW_ON_ERROR),
                'attempts' => 0,
                'available_at' => now()->getTimestamp(),
                'created_at' => now()->getTimestamp(),
            ]),
            'outbox' => asTenant($tenants[0], fn (): bool => DB::table('outbox')->insert([
                'id' => (string) Str::uuid7(),
                'tenant_id' => $tenants[0],
                'event_id' => (string) Str::uuid7(),
                'name' => 'plant.probe',
                'payload' => json_encode(['note' => $plant], JSON_THROW_ON_ERROR),
            ])),
            'audit_log' => asTenant($tenants[0], fn (): bool => DB::table('audit_log')->insert([
                'id' => (string) Str::uuid7(),
                'tenant_id' => $tenants[0],
                'action_key' => 'plant.probe',
                'entity' => 'plant',
                'actor_type' => 'system',
                'payload' => json_encode(['note' => $plant], JSON_THROW_ON_ERROR),
            ])),
        };
        expect(str_contains($content(), $plant))->toBeTrue(sprintf(
            'scanner failed its positive control for the %s sink — every absence below would prove nothing', $name,
        ));
        DB::rollBack();
        expect($content())->not->toContain($plant);
    }

    // ── The sweep, one materialization per sink ──
    $jobsAll = jobsSinkContent();
    $outbox = tenantSinkContent('outbox', $tenants);
    $audit = tenantSinkContent('audit_log', $tenants);

    // The mail flows actually queued — otherwise the jobs scan is vacuous.
    expect($jobsAll)->toContain('PasswordResetMail')->toContain('InvitationMail');

    foreach ($sentinels as $name => $value) {
        $digitBoundary = $name === 'totp_code';

        expect(sentinelInSink($jobsAll, $value, $digitBoundary))->toBeFalse(
            sprintf('seeded credential "%s" serialized into a job payload (C-13)', $name),
        );
        expect(sentinelInSink($outbox, $value, $digitBoundary))->toBeFalse(
            sprintf('seeded credential "%s" reached an outbox payload (C-13)', $name),
        );
        expect(sentinelInSink($audit, $value, $digitBoundary))->toBeFalse(
            sprintf('seeded credential "%s" reached an audit payload (C-13)', $name),
        );
    }
});

dataset('mails with a secret link', [
    'password reset' => [fn (string $url): Mailable => new PasswordResetMail($url, 'Fixture Workspace', 60)],
    'invitation' => [fn (string $url): Mailable => new InvitationMail($url, 'Fixture Workspace', 7)],
]);

const MAILED_LINK = 'https://localhost/reset-password?token=feedfacefeedfacefeedfacefeedfacefeedfacefeedfacefeedfacefeedface';

it('C-13/SEC-02: a mail with a secret link waits encrypted, and is still sent', function (Closure $mail): void {
    config(['queue.default' => 'database', 'mail.default' => 'array']);
    Mail::to('person@fixture.example')->queue($mail(MAILED_LINK));

    $stored = jobsSinkContent();
    expect($stored)->toContain('App')
        ->not->toContain('feedface')
        ->not->toContain('person@fixture.example');

    Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'mail', '--once' => true]);

    $sent = Mail::mailer('array')->getSymfonyTransport()->messages();
    expect($sent)->toHaveCount(1)
        ->and($sent[0]->getEnvelope()->getRecipients()[0]->getAddress())->toBe('person@fixture.example')
        ->and(html_entity_decode((string) $sent[0]->getOriginalMessage()->getHtmlBody()))->toContain(MAILED_LINK)
        ->and(DB::table('jobs')->where('queue', 'mail')->count())->toBe(0); // other tests may leave jobs of their own
})->with('mails with a secret link');

it('C-13/SEC-02: the same mail stays encrypted when it fails for good', function (Closure $mail): void {
    config(['queue.default' => 'database', 'mail.default' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1]);
    $mailable = $mail(MAILED_LINK);
    $mailable->tries = 1;
    Mail::to('person@fixture.example')->queue($mailable);

    Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'mail', '--once' => true]);

    $failed = DB::table('failed_jobs')->where('queue', 'mail')->get();
    expect($failed)->toHaveCount(1)
        ->and(json_encode($failed->all(), JSON_THROW_ON_ERROR))
        ->not->toContain('feedface')
        ->not->toContain('person@fixture.example');
})->with('mails with a secret link');

it('a mail that was queued before it was encrypted is still sent', function (): void {
    config(['queue.default' => 'database', 'mail.default' => 'array']);
    $waiting = new SendQueuedMailable((new PasswordResetMail(MAILED_LINK, 'Fixture Workspace', 60))->to('person@fixture.example'));
    $waiting->shouldBeEncrypted = false;
    Queue::pushOn('mail', $waiting);
    expect(jobsSinkContent())->toContain('feedface'); // the old, plain form

    Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'mail', '--once' => true]);

    expect(Mail::mailer('array')->getSymfonyTransport()->messages())->toHaveCount(1);
});

it('AC-08: the events sink, after a real committed relay run, carries no sentinel', function (): void {
    $tenants = [];
    $lastJob = DB::connection('pgsql_platform')->table('jobs')->max('id') ?? 0;

    try {
        // Staff flows only: the committed slice must stay bounded to one
        // tenant, because nothing here rolls back (see commitFixtures()).
        $minted = driveSeededCredentialFlows(mailOnDatabaseQueue: true, staffOnly: true);
        $sentinels = $minted['sentinels'];
        $tenants = $minted['tenants'];

        commitFixtures();

        $relayed = asPlatformWorker(fn (): int => app(OutboxRelay::class)->relayBatch());
        expect($relayed)->toBeGreaterThan(0, 'nothing relayed — the events scan below would be vacuous');

        $content = fn (): string => tenantSinkContent('events', $tenants);
        expect(strlen($content()))->toBeGreaterThan(2, 'no events landed for the flow tenant');

        // Positive control on THIS sink, same savepoint mechanics.
        $plant = 'FAKECRED-PLANT-events';
        DB::beginTransaction();
        asTenant($tenants[0], fn (): bool => DB::table('events')->insert([
            'id' => (string) Str::uuid7(),
            'tenant_id' => $tenants[0],
            'name' => 'plant.probe',
            'payload' => json_encode(['note' => $plant], JSON_THROW_ON_ERROR),
        ]));
        expect(str_contains($content(), $plant))->toBeTrue('scanner failed its positive control for the events sink');
        DB::rollBack();
        expect($content())->not->toContain($plant);

        $events = $content();
        foreach ($sentinels as $name => $value) {
            expect(sentinelInSink($events, $value, $name === 'totp_code'))->toBeFalse(
                sprintf('seeded credential "%s" was relayed into the events sink (AC-08)', $name),
            );
        }
    } finally {
        cleanupTenants($tenants);
        // Everything that was queued since the start: the mails, and what the relayed events set to work.
        DB::connection('pgsql_platform')->table('jobs')->where('id', '>', $lastJob)->delete();
        expect(DB::connection('pgsql_platform')->table('jobs')->where('queue', 'mail')->count())->toBe(0, 'this test left mails behind for the next one');
        expect(DB::connection('pgsql_platform')->table('jobs')->where('id', '>', $lastJob)->count())->toBe(0, 'this test left queued work behind for the next one');
    }
});

it('C-13 model pins: no Doc 02-minted credential column serializes out of its model', function (): void {
    // The roster the owner ruled into existence: EVERY model this document
    // minted (or minted into) that carries a hashed-or-encrypted credential
    // column. Device.fingerprint_hash is excluded deliberately — it hashes
    // PUBLIC client hints (T-03) and is not credential material. TenantKey is
    // Doc 01's model, on the roster because Doc 02's widget and webhook keys
    // ride it.
    $roster = [
        [User::class, ['password' => 'FAKECRED-pin-password', 'remember_token' => 'FAKECRED-pin-remember', 'two_factor_secret' => 'FAKECRED-pin-totp'], ['email' => 'pin-visible@fixture.example']],
        [WebhookCredential::class, ['header_secret_hash' => 'FAKECRED-pin-header', 'hmac_secret' => 'FAKECRED-pin-hmac'], ['key_id' => '01890000-0000-7000-8000-0000pinvisib']],
        [App\Models\TelegramBot::class, ['bot_token' => 'FAKECRED-pin-bottoken'], ['username' => 'pin_visible_bot']],
        [AuthActionToken::class, ['token_hash' => 'FAKECRED-pin-action'], ['sent_to_email' => 'pin-visible-2@fixture.example']],
        [UserRecoveryCode::class, ['code_hash' => 'FAKECRED-pin-recovery'], ['batch_id' => '01890000-0000-7000-8000-0000pinvisib']],
        [PersonalAccessToken::class, ['token' => 'FAKECRED-pin-sanctum'], ['name' => 'pin-visible-token-name']],
        [TenantKey::class, ['hash' => 'FAKECRED-pin-tenantkey'], ['label' => 'pin-visible-label']],
    ];

    foreach ($roster as [$class, $secrets, $visible]) {
        /** @var Illuminate\Database\Eloquent\Model $model */
        $model = new $class;
        $model->setRawAttributes($secrets + $visible);

        $array = $model->toArray();
        $json = json_encode($array, JSON_THROW_ON_ERROR);

        // Positive control: serialization is live — visible attributes are in.
        foreach ($visible as $attribute => $value) {
            expect(str_contains($json, (string) $value))->toBeTrue(sprintf(
                '%s::%s did not serialize — this pin would be vacuous', $class, $attribute,
            ));
        }

        foreach ($secrets as $attribute => $value) {
            expect(array_key_exists($attribute, $array))->toBeFalse(sprintf(
                '%s exposes %s in toArray() — the C-13 pin', $class, $attribute,
            ));
            expect(str_contains($json, $value))->toBeFalse(sprintf(
                '%s serialized the VALUE of %s', $class, $attribute,
            ));
        }
    }
});
