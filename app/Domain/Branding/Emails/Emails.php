<?php

declare(strict_types=1);

namespace App\Domain\Branding\Emails;

use App\Domain\Branding\Assets\BrandAssets;
use App\Domain\Branding\Senders\SenderDomains;
use App\Domain\Branding\ThemePayload;
use App\Domain\Branding\ThemeStore;
use App\Domain\Notifications\NotificationGate;
use App\Domain\Translations\Languages;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The one door to an email in the company's look (Doc 16 FR-01, T-02, EC-11, FS-02). It is asked
 * while the company is bound and gives back finished words, so what waits in the queue is what was
 * decided at that moment.
 *
 * @phpstan-import-type Payload from ThemePayload
 */
final class Emails
{
    public function __construct(
        private readonly ThemeStore $themes,
        private readonly EmailRenderer $renderer,
        private readonly BrandAssets $assets,
        private readonly SenderDomains $domains,
        private readonly Languages $languages,
        private readonly TenantContext $context,
        private readonly Config $config,
        private readonly NotificationGate $notices,
    ) {}

    /** @param array<string, mixed> $values */
    public function make(string $key, string $language, array $values): RenderedEmail
    {
        $live = $this->themes->live()['payload'];
        $email = $this->look($key, $language, $values, $this->pinned($key) ?? $live);
        [$address, $name] = $this->sender($live, EmailTemplates::get($key)['sender']);
        if ($email->html === null) {
            $this->tellWithoutItsLook($key);
        }

        return new RenderedEmail($email->subject, $email->text, $email->html, $address, $name);
    }

    /** FS-02: the email goes out in plain words, and who can repair the look hears of it, once a day for each email. */
    private function tellWithoutItsLook(string $key): void
    {
        try {
            DB::transaction(fn () => $this->notices->tellHoldersOnceADay('branding.edit', 'notify.workspace.email_plain', $key, ['template' => $key]));
        } catch (Throwable $e) {
            // The news about an email never stops the email.
            Log::error('nobody could be told that an email goes out without its look', ['metric' => 'email.layout_failed_untold', 'template' => $key, 'exception' => $e::class]);
        }
    }

    /**
     * The same email in a look that is not published.
     *
     * @param  array<string, mixed>  $values
     * @param  Payload  $payload
     */
    public function look(string $key, string $language, array $values, array $payload): RenderedEmail
    {
        return $this->renderer->render($key, $language, $values, EmailFrame::of($payload, $this->languages->chain($language), $this->assets, $this->context));
    }

    /**
     * Who the email comes from. An address of the company is used only while its domain is verified.
     * When that lapses the platform's own name and address stand there: a mail that arrives is worth
     * more than a name (EC-11), and the settings page says that it happened.
     *
     * @param  Payload  $payload
     * @param  'auth'|'notifications'|'reports'  $purpose
     * @return array{0: string, 1: string} address, name
     */
    public function sender(array $payload, string $purpose): array
    {
        $platform = [$this->text('mail.from.address'), $this->text('mail.from.name')];
        ['name' => $name, 'address' => $address] = $payload['senders'][$purpose];
        if ($address === '') {
            return [$platform[0], $name !== '' ? $name : $payload['product_name']];
        }

        return $this->domains->mayBeUsed($address) ? [$address, $name !== '' ? $name : $payload['product_name']] : $platform;
    }

    /** @return Payload|null the look an email was put back to by itself */
    private function pinned(string $key): ?array
    {
        $version = DB::table('email_template_pins')->where('template_key', $key)->whereNull('released_at')->value('pinned_version');

        return is_int($version) ? $this->themes->version($version) : null;
    }

    private function text(string $key): string
    {
        $value = $this->config->get($key);

        return is_string($value) ? $value : '';
    }
}
