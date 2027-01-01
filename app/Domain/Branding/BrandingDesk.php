<?php

declare(strict_types=1);

namespace App\Domain\Branding;

use App\Domain\Branding\Assets\BrandAssets;
use App\Domain\Branding\Checks\LookChecks;
use App\Domain\Branding\Checks\ThemeChecks;
use App\Domain\Branding\Emails\EmailPins;
use App\Domain\Branding\Emails\EmailTemplates;
use App\Domain\Branding\Senders\SenderDomains;
use App\Domain\Settings\PendingChanges;
use App\Domain\Translations\Languages;
use App\Domain\Translations\ShippedTexts;
use App\Domain\Translations\TextOverrides;
use App\Models\User;
use App\Support\Settings\LocalTime;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * What the branding pages show (Doc 16 §8; B7-S10 to B7-S21), put together from its owners. It
 * decides nothing and writes nothing.
 *
 * @phpstan-import-type Payload from ThemePayload
 * @phpstan-import-type Report from ThemeChecks
 */
final class BrandingDesk
{
    public const TABS = ['identity', 'colors', 'login', 'emails', 'links', 'senders', 'inventory', 'history'];

    public function __construct(
        private readonly ThemeStore $themes,
        private readonly DraftDesk $desk,
        private readonly ThemeTokens $tokens,
        private readonly LookChecks $checks,
        private readonly ThemePublisher $publisher,
        private readonly PageLook $look,
        private readonly BrandAssets $assets,
        private readonly BrandSurfaces $surfaces,
        private readonly Languages $languages,
        private readonly EmailPins $pins,
        private readonly SenderDomains $domains,
        private readonly PendingChanges $pending,
        private readonly ShippedTexts $shipped,
        private readonly TextOverrides $own,
        private readonly LocalTime $time,
    ) {}

    /** @return array<string, mixed> what changes with every saved field */
    public function draft(User $viewer): array
    {
        $theme = $this->themes->draft() ?? $this->themes->live()['payload'];
        $report = $this->report($theme);
        $desk = $this->desk->state($viewer);

        return [
            'theme' => $theme, 'desk' => $desk, 'changed' => ThemeWords::list($desk['changes']), 'report' => $report,
            'tokens' => $this->tokens->of($theme) + ['font' => ThemePayload::FONTS[$theme['font']]],
            'assets' => $this->assets->describe(ThemePayload::assetsOf($theme)),
            'facts' => $this->facts($theme), 'pending' => $this->pending->waiting($viewer, ['branding.publish', 'branding.rollback']),
        ];
    }

    /** @return array<string, mixed> */
    public function page(string $tab, User $viewer): array
    {
        $this->themes->first();
        $history = $this->history();
        $live = $history[0] ?? null;
        $theme = $this->themes->draft() ?? $this->themes->live()['payload'];

        return [
            'tab' => $tab, 'live' => $live, 'fresh' => count($history) === 1, 'reach' => $this->publisher->reach(), 'second' => $this->pending->needed(),
            'languages' => array_map(fn (string $code): array => ['code' => $code, 'name' => (string) __('ref.language_own.'.$code), 'customers' => in_array($code, $this->languages->forCustomers(), true)], $this->languages->enabled()),
            'limits' => ThemePayload::limits(), 'fonts' => array_keys(ThemePayload::FONTS), 'standard' => ThemePayload::COLORS,
        ] + match ($tab) {
            'emails' => ['emails' => $this->emails(), 'versions' => array_slice($history, 1)],
            'senders' => ['senders' => $this->senders($theme)],
            'inventory' => ['emails' => $this->emails(), 'tiles' => $this->surfaces->tiles($this->report($theme) ?? ['failures' => [], 'warnings' => [], 'groups' => [], 'pairs' => [], 'regions' => []], $viewer)],
            'history' => ['history' => $history],
            default => [],
        };
    }

    /**
     * @param  Payload  $theme
     * @return Report|null null: the checks cannot run now, so nothing is published either
     */
    public function report(array $theme): ?array
    {
        try {
            return $this->checks->of($theme);
        } catch (Throwable $e) {
            Log::error('the checks of a look could not run', ['metric' => 'branding.checks_away', 'exception' => $e::class, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * @param  Payload  $theme
     * @return array<string, array<string, mixed>> language => what a page and an email say in it
     */
    public function facts(array $theme): array
    {
        $facts = [];
        foreach ($this->languages->enabled() as $language) {
            $facts[$language] = $this->look->facts($theme, $language);
        }

        return $facts;
    }

    /**
     * One published version beside the live one, or what would come back with it (B7-S20 T02, T03).
     *
     * @return array<string, mixed>|null
     */
    public function version(int $version): ?array
    {
        $theme = $this->themes->version($version);
        if ($theme === null) {
            return null;
        }
        $live = $this->themes->live()['payload'];
        $changes = ThemePayload::differences($theme, $live);

        return [
            'version' => $version, 'report' => $this->report($theme), 'facts' => $this->facts($theme),
            'tokens' => $this->tokens->of($theme) + ['font' => ThemePayload::FONTS[$theme['font']]], 'color' => $theme['colors'], 'email' => $theme['email'],
            'liveFacts' => $this->facts($live), 'liveTokens' => $this->tokens->of($live) + ['font' => ThemePayload::FONTS[$live['font']]], 'liveColor' => $live['colors'], 'liveEmail' => $live['email'],
        ] + $this->surfaces->compared($changes);
    }

    /** @return list<array{version: int, kind: string, at: string, by: ?string, what: string}> newest first */
    public function history(): array
    {
        return array_map(fn (array $row): array => [
            'version' => $row['version'], 'kind' => $row['kind'], 'at' => $this->time->stamp($row['at']), 'by' => $row['by'],
            'what' => match (true) {
                $row['kind'] === 'seed' => (string) __('branding.history.seeded'),
                $row['kind'] === 'rollback' => (string) __('branding.history.put_back', ['version' => $row['restored']]),
                default => ThemeWords::list($row['changes']),
            },
        ], $this->themes->history());
    }

    /** @return list<array<string, mixed>> */
    private function emails(): array
    {
        $held = $this->pins->held();
        $emails = [];
        foreach (EmailTemplates::ALL as $key => $template) {
            $has = array_values(array_filter($this->languages->enabled(), fn (string $l): bool => array_diff(EmailTemplates::keys($key), array_keys($this->own->in($l) + $this->shipped->in($l))) === []));
            $emails[] = [
                'key' => $key, 'name' => (string) __('emails.name.'.$key), 'audience' => $template['audience'], 'languages' => $has, 'held' => $held[$key] ?? null,
                'about' => (string) __('branding.emails.about.'.$key),
            ];
        }

        return $emails;
    }

    /**
     * @param  Payload  $theme
     * @return array<string, array<string, mixed>>
     */
    private function senders(array $theme): array
    {
        $domains = array_map(static fn (array $s): string => SenderDomains::domainOf($s['address']), $theme['senders']);
        $states = $this->domains->states(array_values($domains));
        $senders = [];
        foreach (ThemePayload::SENDERS as $purpose) {
            $state = $states[$domains[$purpose]] ?? null;
            $missing = $state === null ? [] : array_keys(array_filter([(string) __('branding.screen.senders.proof') => ! $state['owner'], 'SPF' => ! $state['spf'], 'DKIM' => ! $state['dkim'], 'DMARC' => ! $state['dmarc']]));
            $senders[$purpose] = ['state' => $state, 'missing' => implode(', ', $missing), 'records' => $state === null ? [] : $this->domains->wanted($state['domain'])];
        }
        $platform = config('mail.from');

        return $senders + ['platform' => ['name' => is_array($platform) && is_string($platform['name'] ?? null) ? $platform['name'] : '', 'address' => is_array($platform) && is_string($platform['address'] ?? null) ? $platform['address'] : '']];
    }
}
