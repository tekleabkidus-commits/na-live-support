<?php

declare(strict_types=1);

namespace App\Domain\Sms\Rendering;

use App\Domain\Kb\Reader\PublicArticle;

/**
 * Doc 14 SEC-05 / AC-10 — {{link}} resolves ONLY to a platform-generated short
 * URL on the tenant's configured domain (`sms.link.domain`):
 * `https://<domain>/s/<reference>` (ShortLink), answered by CustomerPageController.
 *
 * Null when the link would open nothing: no domain, a domain this installation
 * does not answer on, a page that is not built (Doc 06 §19), or an article that
 * customers may not read (any more). The template's on_missing policy then
 * decides (FR-06), so no SMS leaves with a dead link.
 */
final class LinkResolver
{
    public function __construct(private readonly LinkDomain $domain, private readonly PublicArticle $articles) {}

    public function resolve(?LinkTarget $target): ?string
    {
        if ($target === null || $target->kind !== 'kb_article') {
            return null;
        }
        $domain = $this->domain->usable();
        if ($domain === null || ! $this->articles->readable($target->id)) {
            return null;
        }
        $reference = ShortLink::write($target);

        return $reference === null ? null : 'https://'.$domain.'/s/'.$reference;
    }
}
