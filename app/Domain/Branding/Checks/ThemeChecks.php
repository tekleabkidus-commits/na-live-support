<?php

declare(strict_types=1);

namespace App\Domain\Branding\Checks;

use App\Domain\Branding\Assets\BrandAssets;
use App\Domain\Branding\Emails\Emails;
use App\Domain\Branding\Emails\EmailTemplates;
use App\Domain\Branding\Senders\SenderDomains;
use App\Domain\Branding\ThemePayload;
use App\Domain\Branding\ThemeWords;
use App\Domain\Translations\Languages;
use App\Domain\Translations\ShippedTexts;
use App\Domain\Translations\TextOverrides;

/**
 * The gate in front of every publish (Doc 16 FR-04, BR-02, BR-03; B7-S19): everything a look can be
 * wrong in, each finding with the place that repairs it. A failure stops the publish; a warning is
 * said and passes. There is no third kind and no way to ask for one.
 *
 * @phpstan-import-type Payload from ThemePayload
 * @phpstan-import-type Pair from ContrastMatrix
 * @phpstan-import-type Region from ImageContrast
 *
 * @phpstan-type Finding array{group: string, tab: string, field: string, title: string, body: string, fix: array{label: string, path: string, value: mixed}|null}
 * @phpstan-type Found array{group: string, tab: string, field: string, stops: bool, title: string, body: string, fix: array{label: string, path: string, value: mixed}|null}
 * @phpstan-type Report array{failures: list<Finding>, warnings: list<Finding>, groups: list<array{key: string, label: string, note: string, passes: bool}>, pairs: list<Pair>, regions: list<Region>}
 */
final class ThemeChecks implements LookChecks
{
    public function __construct(
        private readonly ContrastMatrix $matrix,
        private readonly ImageContrast $image,
        private readonly BrandAssets $assets,
        private readonly Languages $languages,
        private readonly Emails $emails,
        private readonly SenderDomains $domains,
        private readonly ShippedTexts $shipped,
        private readonly TextOverrides $own,
    ) {}

    /**
     * @param  Payload  $payload
     * @return Report
     */
    public function of(array $payload): array
    {
        $pairs = $this->matrix->pairs($payload);
        $contrast = $this->contrast($payload, $pairs);
        [$pictures, $said, $regions] = $this->pictures($payload);
        $links = $this->links($payload);
        $texts = $this->texts($payload);
        [$mails, $renders] = $this->mails($payload);
        $senders = $this->senders($payload);

        $all = [...$contrast, ...$pictures, ...$links, ...$texts, ...$mails, ...$senders];
        $failures = array_values(array_filter($all, static fn (array $f): bool => $f['stops']));
        $warnings = array_values(array_filter($all, static fn (array $f): bool => ! $f['stops']));
        $lowest = $pairs === [] ? 0.0 : min(array_column($pairs, 'ratio'));
        $hosts = count(array_unique(array_map(static fn (array $l): string => (string) parse_url($l['url'], PHP_URL_HOST), $payload['links'])));
        $notes = [
            'contrast' => __('branding.checks.contrast_note', ['pairs' => count($pairs) + count($regions), 'lowest' => number_format($lowest, 1)]),
            'assets' => $said,
            'links' => trans_choice('branding.checks.links_note', count($payload['links']), ['count' => count($payload['links']), 'hosts' => $hosts]),
            'texts' => __('branding.checks.texts_note', ['languages' => implode(', ', array_map(static fn (string $l): string => (string) __('ref.language_own.'.$l), $this->languages->forCustomers()))]),
            'emails' => __('branding.checks.emails_note', ['templates' => count(EmailTemplates::ALL), 'renders' => $renders]),
            'senders' => __('branding.checks.senders_note', ['count' => count(array_filter($payload['senders'], static fn (array $s): bool => $s['address'] !== ''))]),
        ];
        $groups = [];
        foreach ($notes as $key => $note) {
            $groups[] = ['key' => $key, 'label' => (string) __('branding.checks.'.$key), 'note' => (string) $note, 'passes' => array_filter($failures, static fn (array $f): bool => $f['group'] === $key) === []];
        }

        return ['failures' => array_map(self::said(...), $failures), 'warnings' => array_map(self::said(...), $warnings), 'groups' => $groups, 'pairs' => $pairs, 'regions' => $regions];
    }

    /**
     * @param  Payload  $payload
     * @param  list<Pair>  $pairs
     * @return list<Found>
     */
    private function contrast(array $payload, array $pairs): array
    {
        $found = [];
        foreach ($pairs as $pair) {
            $token = $pair['token'] ?? '';
            if ($pair['passes'] || isset($found[$token])) {
                continue; // one color, one repair: the first pair that fails speaks for all of them
            }
            $better = $this->matrix->suggestion($payload, $token);
            $path = $token === 'login' ? 'login.color' : 'colors.'.$token;
            $found[$token] = $this->finding('contrast', $token === 'login' ? 'login' : 'colors', $path, true, 'contrast', [
                'pair' => (string) __('branding.pair.'.$pair['key']), 'ratio' => number_format($pair['ratio'], 1), 'better' => $better, 'needs' => number_format($pair['needs'], 1),
            ], ['label' => (string) __('branding.finding.contrast_fix', ['better' => $better]), 'path' => $path, 'value' => $better]);
        }

        return array_values($found);
    }

    /**
     * @param  Payload  $payload
     * @return array{0: list<Found>, 1: string, 2: list<Region>}
     */
    private function pictures(array $payload): array
    {
        $found = [];
        $regions = [];
        $wanted = ['logo_light' => $payload['logo_light'], 'logo_dark' => $payload['logo_dark'], 'favicon' => $payload['favicon'], 'login.image' => $payload['login']['background'] === 'image' ? $payload['login']['image'] : null];
        $there = $this->assets->describe(array_values(array_filter($wanted)));
        $count = 0;
        $largest = 0;
        foreach ($wanted as $field => $id) {
            $tab = $field === 'login.image' ? 'login' : 'identity';
            if ($id === null) {
                continue;
            }
            $asset = $there[$id] ?? null;
            if ($asset === null || $this->assets->read($id) === null) {
                $found[] = $this->finding('assets', $tab, $field, true, 'asset_gone', ['field' => ThemeWords::field($field), 'file' => $asset['name'] ?? '']); // EC-02

                continue;
            }
            $count++;
            $largest = max($largest, $asset['size']);
            if ($asset['warning'] !== null) {
                $found[] = $this->finding('assets', $tab, $field, false, 'shape', ['field' => ThemeWords::field($field), 'said' => $asset['warning']]);
            }
        }
        if (($payload['logo_light'] === null) !== ($payload['logo_dark'] === null)) {
            $missing = $payload['logo_light'] === null ? 'logo_light' : 'logo_dark';
            $found[] = $this->finding('assets', 'identity', $missing, false, 'one_logo', ['field' => ThemeWords::field($missing)]);
        }
        if ($payload['login']['background'] === 'image') {
            if ($payload['login']['image'] === null) {
                $found[] = $this->finding('assets', 'login', 'login.image', true, 'no_login_image', []);
            } elseif (($picture = $this->assets->picture($payload['login']['image'])) !== null) {
                $regions = $this->image->regions($picture, $payload['login']['scrim']);
                $bad = array_values(array_filter($regions, static fn (array $r): bool => ! $r['passes']));
                if ($bad !== []) {
                    usort($bad, static fn (array $a, array $b): int => $a['ratio'] <=> $b['ratio']);
                    $scrim = $this->image->scrim($picture);
                    $found[] = $this->finding('contrast', 'login', 'login.scrim', true, 'image_contrast', [
                        'place' => (string) __('branding.region.'.$bad[0]['key']), 'ratio' => number_format($bad[0]['ratio'], 1), 'scrim' => (string) $scrim,
                    ], ['label' => (string) __('branding.finding.image_contrast_fix', ['scrim' => $scrim]), 'path' => 'login.scrim', 'value' => $scrim]);
                }
            }
        }
        $note = $count === 0 ? (string) __('branding.checks.assets_none') : trans_choice('branding.checks.assets_note', $count, ['count' => $count, 'largest' => number_format((int) ceil($largest / 1024))]);

        return [$found, $note, $regions];
    }

    /**
     * @param  Payload  $payload
     * @return list<Found>
     */
    private function links(array $payload): array
    {
        $found = [];
        foreach ($payload['links'] as $i => $link) {
            $name = implode(' · ', array_filter($link['label'])) ?: $link['url'];
            $problem = LinkRule::problem($link['url']);
            if ($problem !== null) {
                $found[] = $this->finding('links', 'links', "links.{$i}.url", true, 'link_'.$problem, ['link' => $name !== '' ? $name : (string) __('branding.finding.no_name'), 'url' => $link['url']]);
            }
            foreach ($this->languages->forCustomers() as $language) {
                if (trim($link['label'][$language] ?? '') === '') {
                    $found[] = $this->finding('links', 'links', "links.{$i}.label.{$language}", true, 'link_label', ['link' => $name !== '' ? $name : (string) __('branding.finding.no_name'), 'language' => (string) __('ref.language_own.'.$language)]);
                }
            }
        }

        return $found;
    }

    /**
     * A text that is written in one language and not in another that customers use would leave them
     * with a page in two languages. A text nobody wrote is the platform's own, which is complete.
     *
     * @param  Payload  $payload
     * @return list<Found>
     */
    private function texts(array $payload): array
    {
        $found = [];
        foreach (['login.welcome' => [$payload['login']['welcome'], 'login'], 'email.address' => [$payload['email']['address'], 'emails'], 'email.legal' => [$payload['email']['legal'], 'emails'], 'copyright' => [$payload['copyright'], 'links']] as $field => [$texts, $tab]) {
            if (array_filter($texts, static fn (string $t): bool => trim($t) !== '') === []) {
                continue;
            }
            foreach ($this->languages->forCustomers() as $language) {
                if (trim($texts[$language] ?? '') === '') {
                    $found[] = $this->finding('texts', $tab, "{$field}.{$language}", true, 'text_missing', ['field' => ThemeWords::field($field), 'language' => (string) __('ref.language_own.'.$language)]);
                }
            }
        }

        return $found;
    }

    /**
     * Every email, laid out in every language of the company, exactly as it would be sent.
     *
     * @param  Payload  $payload
     * @return array{0: list<Found>, 1: int}
     */
    private function mails(array $payload): array
    {
        $found = [];
        $renders = 0;
        foreach ($this->languages->enabled() as $language) {
            $texts = $this->own->in($language) + $this->shipped->in($language);
            foreach (EmailTemplates::ALL as $key => $template) {
                $forCustomers = $template['audience'] === 'customer' && in_array($language, $this->languages->forCustomers(), true);
                $said = ['email' => (string) __('emails.name.'.$key), 'language' => (string) __('ref.language_own.'.$language)];
                if (array_diff(EmailTemplates::keys($key), array_keys($texts)) !== []) {
                    // Staff can read the mail in the fallback language; a customer who chose this one should not have to.
                    $found[] = $this->finding('emails', 'emails', 'emails.'.$key, $forCustomers, 'email_language', $said);

                    continue;
                }
                $email = $this->emails->look($key, $language, EmailTemplates::sample($key, $language), $payload);
                $renders++;
                if ($email->html === null || EmailSafety::problem($email->html) !== null) {
                    $found[] = $this->finding('emails', 'emails', 'emails.'.$key, true, 'email_broken', $said);
                }
            }
        }

        return [$found, $renders];
    }

    /**
     * @param  Payload  $payload
     * @return list<Found>
     */
    private function senders(array $payload): array
    {
        $found = [];
        foreach (ThemePayload::SENDERS as $purpose) {
            $address = $payload['senders'][$purpose]['address'];
            if ($address === '' || $this->domains->mayBeUsed($address)) {
                continue;
            }
            // SEC-03: what customers get is not sent from an address nobody has checked. For staff mail it is said, and the platform's address is used.
            $found[] = $this->finding('senders', 'senders', "senders.{$purpose}.address", $purpose === 'notifications', $purpose === 'notifications' ? 'sender' : 'sender_staff', [
                'domain' => SenderDomains::domainOf($address), 'purpose' => (string) __('branding.sender.'.$purpose),
            ]);
        }

        return $found;
    }

    /**
     * @param  array<string, string>  $values
     * @param  array{label: string, path: string, value: mixed}|null  $fix
     * @return Found
     */
    private function finding(string $group, string $tab, string $field, bool $stops, string $key, array $values, ?array $fix = null): array
    {
        return [
            'group' => $group, 'tab' => $tab, 'field' => $field, 'stops' => $stops,
            'title' => (string) __("branding.finding.{$key}", $values), 'body' => (string) __("branding.finding.{$key}_body", $values), 'fix' => $fix,
        ];
    }

    /**
     * @param  Found  $found
     * @return Finding
     */
    private static function said(array $found): array
    {
        return ['group' => $found['group'], 'tab' => $found['tab'], 'field' => $found['field'], 'title' => $found['title'], 'body' => $found['body'], 'fix' => $found['fix']];
    }
}
