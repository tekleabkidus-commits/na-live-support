<?php

declare(strict_types=1);

namespace App\Domain\Kb\Reader;

use App\Domain\Kb\Help\HelpContent;
use App\Domain\Kb\Tombstones\CitationState;
use App\Domain\Kb\Tombstones\CitationUrls;
use App\Domain\Kb\Tombstones\VersionedCitationResolver;
use App\Support\Settings\SettingsRepository;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * One article, as a customer reads it after opening a link we sent (Doc 10 FR-10 / FR-16 / FR-19, ADR 0086). Not a
 * help centre (Doc 10 §19): one page for one link, no list, no search.
 *
 * What may be read is HelpContent's decision (public and published only, BR-01). What an old link says is the
 * tombstone's: updated, or updated and removed. An article that customers were never allowed to read is
 * indistinguishable from one that does not exist (C-10).
 *
 * @phpstan-type Page array{state: 'article'|'updated'|'removed'|'unknown', language: string, brand: string|null, article: array<string, mixed>|null, title: string|null, updated_at: string|null, current_url: string|null, language_matches: bool}
 */
final class PublicArticle
{
    public function __construct(
        private readonly HelpContent $help,
        private readonly VersionedCitationResolver $citations,
        private readonly SettingsRepository $settings,
        private readonly TenantContext $context,
    ) {}

    /** May a customer open this article now? */
    public function readable(string $articleId): bool
    {
        return DB::table('kb_articles as a')->join('kb_article_variants as v', 'v.article_id', '=', 'a.id')
            ->where('a.id', $articleId)->where('a.audience', 'public')->whereNull('a.deleted_at')
            ->where('v.status', 'published')->whereNotNull('v.current_version_id')->exists();
    }

    /**
     * The page of a link to an article: always its current version.
     *
     * @return Page
     */
    public function forArticle(string $articleId, string $language): array
    {
        $article = $this->help->article($articleId, $this->chain($language));
        if ($article !== null) {
            return $this->article($article, $language);
        }

        return $this->wasPublic($articleId) ? $this->page('removed', $language) : $this->page('unknown', $language);
    }

    /**
     * The page of a citation, which names the exact version the customer was shown (FR-14).
     *
     * @return Page
     */
    public function forCitation(string $articleId, string $versionId): array
    {
        $facts = $this->citations->citation($articleId, $versionId);
        $language = is_string($facts->shown['language'] ?? null) ? $facts->shown['language'] : $this->chain(null)[0];

        // The version was never shown to customers: to them it does not exist.
        if ($facts->state === CitationState::Unknown || DB::table('kb_article_versions')->where('id', $versionId)->value('audience_at_publish') !== 'public') {
            return $this->page('unknown', $language);
        }

        $article = $this->help->article($articleId, [$language]);
        if ($facts->state === CitationState::Current && $article !== null) {
            return $this->article($article, $language);
        }
        // Only the same language counts as "the current version" of what the customer read.
        if ($facts->currentVersionId !== null && $article !== null && $article['language'] === $language) {
            $title = $facts->shown['title'] ?? null;

            return ['title' => is_string($title) ? $title : null, 'updated_at' => $this->publishedAt($facts->currentVersionId), 'current_url' => CitationUrls::citation($articleId, $facts->currentVersionId)]
                + $this->page('updated', $language);
        }

        return $this->page('removed', $language);
    }

    /**
     * @param  array<string, mixed>  $article
     * @return Page
     */
    private function article(array $article, string $asked): array
    {
        $language = is_string($article['language'] ?? null) ? $article['language'] : $asked;
        $version = $article['version_id'] ?? null;

        return [
            'article' => $article,
            'title' => is_string($article['title'] ?? null) ? $article['title'] : null,
            'updated_at' => is_string($version) ? $this->publishedAt($version) : null,
            'language_matches' => $language === $asked,
        ] + $this->page('article', $asked);
    }

    /**
     * @param  'article'|'updated'|'removed'|'unknown'  $state
     * @return Page
     */
    private function page(string $state, string $language): array
    {
        $brand = $state === 'unknown' ? null : DB::table('tenants')->where('id', $this->context->tenantId())->value('name');

        return ['state' => $state, 'language' => $language, 'brand' => is_string($brand) ? $brand : null, 'article' => null, 'title' => null, 'updated_at' => null, 'current_url' => null, 'language_matches' => true];
    }

    private function wasPublic(string $articleId): bool
    {
        return DB::table('kb_article_versions')->where('article_id', $articleId)->where('audience_at_publish', 'public')->exists();
    }

    private function publishedAt(string $versionId): ?string
    {
        $at = DB::table('kb_article_versions')->where('id', $versionId)->value('published_at');

        return is_string($at) ? $at : null;
    }

    /** @return non-empty-list<string> C-08: the language of the link → the tenant's default → English */
    private function chain(?string $language): array
    {
        $default = $this->settings->get('tenant.default_language');

        return array_values(array_unique(array_filter([$language, is_string($default) ? $default : null, 'en'], static fn (?string $l): bool => $l !== null && $l !== '')));
    }
}
