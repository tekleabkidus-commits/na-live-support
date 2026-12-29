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
 * queue may be what stopped. In English and Amharic; the sentences of the checks are the same
 * ones that `ops:doctor` prints.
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

    /** @param  array<string, string>  $problems  name of the check => what it says */
    public function started(string $address, array $problems): void
    {
        $this->send($address, 'started', $problems);
    }

    /** @param  array<string, string>  $problems  name of the check => what it says now */
    public function solved(string $address, array $problems): void
    {
        $this->send($address, 'solved', $problems);
    }

    /** @param  array<string, string>  $lines */
    private function send(string $address, string $kind, array $lines): void
    {
        if (config('mail.default') === 'log') {
            throw new RuntimeException('MAIL_MAILER is "log", so no email leaves'); // and nobody was told
        }
        $say = static fn (string $key): string => implode("\n", array_map(
            static fn (string $locale): string => (string) __("operations.alert.{$key}", ['app' => config()->string('app.name')], $locale),
            ['en', 'am'],
        ));
        $list = implode("\n", array_map(static fn (string $name, string $sentence): string => "- {$name}: {$sentence}", array_keys($lines), $lines));

        Mail::raw(
            "{$say("{$kind}_intro")}\n\n{$list}\n\n{$say('see_all')}\n",
            static fn (Message $mail) => $mail->to($address)->subject(str_replace("\n", ' / ', $say("{$kind}_subject"))),
        );
    }
}
