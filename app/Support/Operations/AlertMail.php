<?php

declare(strict_types=1);

namespace App\Support\Operations;

use App\Support\Settings\SettingsRegistry;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * The email about a problem of the platform itself. Sent at once, never through a queue: the
 * queue may be what stopped. In English and Amharic; the sentences of the checks are the ones
 * that `ops:doctor` prints, in English, and some of them in Amharic too (Finding::$amharic).
 */
final class AlertMail
{
    public const SETTING = 'ops.alert_email';

    public function __construct(private readonly SettingsRegistry $registry) {}

    /**
     * The registered setting's value for this platform; null when nobody is to be told.
     *
     * @throws ValidationException when it is not an email address
     */
    public function address(): ?string
    {
        $address = config('operations.alert_email') ?? $this->registry->default(self::SETTING);
        $address = is_string($address) ? trim($address) : $address;
        $this->registry->validate(self::SETTING, $address);

        return is_string($address) && $address !== '' ? $address : null;
    }

    /**
     * @param  array<string, string>  $problems  name of the check => what it says
     * @param  bool  $isLast  from now on changes are held back until the hour is over (Alerts)
     * @return int to how many addresses it went
     */
    public function started(string $address, array $problems, bool $isLast = false): int
    {
        return $this->send($address, 'started', [$this->say('started_intro'), self::list($problems), ...($isLast ? [$this->say('last_of_hour')] : [])]);
    }

    /**
     * @param  array<string, string>  $problems  name of the check => what it says now
     * @return int to how many addresses it went
     */
    public function solved(string $address, array $problems, bool $isLast = false): int
    {
        return $this->send($address, 'solved', [$this->say('solved_intro'), self::list($problems), ...($isLast ? [$this->say('last_of_hour')] : [])]);
    }

    /**
     * What was held back in the last hour, and how it is now.
     *
     * @param  array<string, string>  $broken
     * @param  array<string, string>  $over
     * @return int to how many addresses it went
     */
    public function summary(string $address, array $broken, array $over): int
    {
        return $this->send($address, 'summary', [
            $this->say('summary_intro'),
            ...($broken === [] ? [] : [$this->say('summary_broken')."\n".self::list($broken)]),
            ...($over === [] ? [] : [$this->say('summary_over')."\n".self::list($over)]),
            $this->say('summary_next'),
        ]);
    }

    /** Somebody wants to see that an alert arrives (`ops:doctor --test-alert`). */
    public function test(string $address): void
    {
        $this->send($address, 'test', [$this->say('test_intro')]);
    }

    /** False when emails are only written into the log. */
    public function canLeave(): bool
    {
        return config('mail.default') !== 'log';
    }

    /** @param list<string> $parts */
    private function send(string $address, string $kind, array $parts): int
    {
        if (! $this->canLeave()) {
            throw new RuntimeException('MAIL_MAILER is "log", so no email leaves'); // and nobody was told
        }

        $sent = Mail::raw(
            implode("\n\n", [...$parts, $this->say('see_all')])."\n",
            fn (Message $mail) => $mail->to($address)->subject(str_replace("\n", ' / ', $this->say("{$kind}_subject"))),
        );

        return $sent === null ? 0 : count($sent->getEnvelope()->getRecipients());
    }

    private function say(string $key): string
    {
        return implode("\n", array_map(
            static fn (string $locale): string => (string) __("operations.alert.{$key}", ['app' => config()->string('app.name')], $locale),
            ['en', 'am'],
        ));
    }

    /** @param  array<string, string>  $lines */
    private static function list(array $lines): string
    {
        return implode("\n", array_map(static fn (string $name, string $sentence): string => "- {$name}: {$sentence}", array_keys($lines), $lines));
    }
}
