<?php

declare(strict_types=1);

namespace App\Support\Operations;

use App\Support\Egress\EgressGuard;
use App\Support\Logging\SecurityLogTap;
use App\Support\Tenancy\PlatformActor;
use App\Support\Tenancy\PlatformConnection;
use GuzzleHttp\Psr7\Uri;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Settings that break nothing visible when they are wrong (ADR 0026, 0029, 0030). */
final class SafetyChecks
{
    public function __construct(private readonly EgressGuard $egress, private readonly AlertMail $mail) {}

    /** @return list<Check> */
    public function all(): array
    {
        return [
            new Check('main settings', $this->settings(...), 'Could not read the settings.'),
            new Check('log cleaner', $this->logs(...), 'Could not read the log settings.'),
            new Check('allowed addresses', $this->egress(...), 'Could not read the list of allowed addresses.'),
            new Check('visitor addresses', $this->edge(...), 'Could not read the proxy settings.'),
            new Check('problem emails', $this->alerts(...), 'Could not read the address. Check OPS_ALERT_EMAIL.'),
            new Check('pilot limits', $this->pilot(...), 'Could not read them. Check the database lines above.'),
        ];
    }

    private function settings(): string
    {
        $wrong = [];
        if (config('app.env') !== 'production') {
            $wrong[] = 'APP_ENV must be "production"';
        }
        if (config('app.debug') !== false) {
            $wrong[] = 'APP_DEBUG must be "false"';
        }
        if (! str_starts_with(config()->string('app.url'), 'https://')) {
            $wrong[] = 'APP_URL must start with https://';
        }
        if (config('session.secure') !== true) {
            $wrong[] = 'SESSION_SECURE_COOKIE must be "true"';
        }
        foreach (['cache.default' => ['CACHE_STORE', 'redis'], 'queue.default' => ['QUEUE_CONNECTION', 'redis'], 'session.driver' => ['SESSION_DRIVER', 'tenant-redis']] as $key => [$name, $value]) {
            if (config($key) !== $value) {
                $wrong[] = "{$name} must be \"{$value}\"";
            }
        }

        return $wrong === [] ? 'correct' : throw Finding::problem(implode('; ', $wrong).'.');
    }

    private function logs(): string
    {
        $default = config()->string('logging.default');
        $channels = $default === 'stack' ? ['stack', ...array_filter(config()->array('logging.channels.stack.channels'), is_string(...))] : [$default];

        foreach ($channels as $channel) {
            if (! in_array(SecurityLogTap::class, (array) config("logging.channels.{$channel}.tap"), true)) {
                throw Finding::problem("Passwords and phone numbers are not removed from the log \"{$channel}\". Set LOG_CHANNEL to \"stack\" and LOG_STACK to \"laravel-cloud-socket\".");
            }
        }

        // Measured on the real platform: a line sent to stderr did not reach its log page.
        if (laravel_cloud() && array_intersect(['laravel-cloud-socket', 'cloud'], $channels) === []) {
            throw Finding::warning('It is on, but log lines go to "'.implode(', ', $channels).'" and do not reach the Laravel Cloud log page. Set LOG_CHANNEL to "stack" and LOG_STACK to "laravel-cloud-socket", then deploy again.');
        }

        return 'on for: '.implode(', ', $channels);
    }

    private function egress(): string
    {
        if (! $this->egress->enforced()) {
            if (laravel_cloud()) {
                throw Finding::problem('EGRESS_MODE is "proxy", but there is no proxy on Laravel Cloud. Remove EGRESS_MODE.');
            }

            return 'enforced by the Docker proxy';
        }
        if ($this->egress->refusal(new Uri('https://example.com/')) === null || $this->egress->refusal(new Uri('https://api.telegram.org/')) !== null) {
            throw Finding::problem('The list of allowed addresses is wrong.');
        }

        return 'enforced inside the app; every other address is refused';
    }

    private function edge(): string
    {
        $proxies = config('trustedproxy.proxies');
        if ($proxies === '*' && ! laravel_cloud()) {
            throw Finding::problem('Every sender is trusted. Set TRUSTED_PROXIES to the address of your own proxy.');
        }

        return $proxies === [] ? 'no proxy in front of the app is trusted' : 'read from the proxy in front of the app';
    }

    private function alerts(): string
    {
        try {
            $address = $this->mail->address();
        } catch (ValidationException) {
            throw Finding::problem('OPS_ALERT_EMAIL is not an email address, so nobody is told about a problem. Correct it, then deploy again.');
        }

        return $address === null
            ? throw Finding::warning('OPS_ALERT_EMAIL is empty, so nobody is told when something stops. Set it before a deployment, or deploy again after it.')
            : 'somebody is told when a problem starts and when it ends';
    }

    private function pilot(): string
    {
        /** @var array{widgets: int, gateways: int} $live */
        $live = PlatformConnection::run(
            PlatformActor::PlatformConsole,
            'ADR 0026: ops:doctor reads the pilot limits',
            static fn (): array => [
                'widgets' => DB::connection(PlatformConnection::NAME)->table('widgets')->whereNull('deleted_at')->count(),
                'gateways' => DB::connection(PlatformConnection::NAME)->table('sms_gateways')->whereNull('deleted_at')->where('active', true)->count(),
            ],
        );

        $on = [];
        if ($this->egress->enforced()) {
            foreach (['ai', 'sms'] as $purpose) {
                if (! in_array($purpose, config()->array('egress.off'), true)) {
                    $on[] = strtoupper($purpose).' may send data out (EGRESS_OFF)';
                }
            }
        }
        if ($live['widgets'] > 0) {
            $on[] = "{$live['widgets']} website chat widget(s) exist";
        }
        if ($live['gateways'] > 0) {
            $on[] = "{$live['gateways']} SMS gateway(s) are active";
        }

        return $on === []
            ? 'AI, SMS and website chat are off'
            : throw Finding::warning('The pilot is Telegram only, but: '.implode('; ', $on).'.');
    }
}
