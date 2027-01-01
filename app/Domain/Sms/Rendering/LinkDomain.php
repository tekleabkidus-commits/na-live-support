<?php

declare(strict_types=1);

namespace App\Domain\Sms\Rendering;

use App\Support\Settings\SettingsRepository;

/**
 * The tenant's short-link domain (Doc 14 SEC-05), and whether this installation answers there.
 *
 * A domain that somebody typed but nobody connected would send customers to a dead address. So a domain counts only
 * when it is one of ours: the address of the platform itself, or a name listed in SMS_LINK_HOSTS after it was
 * connected at the host. Without such a domain there is no link: a template with {{link}} cannot be published, and
 * one that was published before does not leave with a dead link (FR-06).
 */
final class LinkDomain
{
    public function __construct(private readonly SettingsRepository $settings) {}

    /** What the tenant typed, tidied; null when nothing is set. */
    public function configured(): ?string
    {
        $domain = $this->settings->get('sms.link.domain');
        $domain = is_string($domain) ? strtolower(trim($domain)) : '';

        return $domain === '' ? null : $domain;
    }

    /** The domain a link may be built on, or null. */
    public function usable(): ?string
    {
        $domain = $this->configured();

        return $domain !== null && in_array($domain, self::served(), true) ? $domain : null;
    }

    /** @return list<string> the names this installation answers to */
    public static function served(): array
    {
        $own = parse_url((string) config()->string('app.url'), PHP_URL_HOST);
        $hosts = [is_string($own) ? $own : '', ...array_filter(config()->array('sms.links.hosts'), 'is_string')];

        return array_values(array_unique(array_filter(array_map(static fn (string $h): string => strtolower(trim($h)), $hosts), static fn (string $h): bool => $h !== '')));
    }
}
