<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Kb\Analytics\UsageEvents;
use App\Domain\Kb\Help\HelpContent;
use App\Domain\Kb\Reader\PublicArticle;
use App\Domain\Sms\Rendering\LinkTarget;
use App\Http\Middleware\BindTenantOfCustomerLink;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The pages that links to customers open (Doc 14 SEC-05: `/s/…` in an SMS; Doc 10 FR-16 / T-06: `/kb/cite/…` in a
 * chat answer; ADR 0086). No session, no cookie, no script, nothing about the person: the page is the same for
 * everybody who has the address.
 *
 * The addresses redirect nowhere, except a picture, which goes to our own storage behind the check that its article
 * is public (Doc 10 SEC-02).
 *
 * @phpstan-import-type Page from PublicArticle
 */
final class CustomerPageController extends Controller
{
    /** Programs that open every link in a message to draw a preview, and search robots: they are not readers (N-14). */
    private const NOT_A_READER = '/bot|crawl|spider|preview|facebookexternalhit|whatsapp|curl|wget|python-requests|headless/i';

    public function __construct(private readonly PublicArticle $articles) {}

    public function shortLink(Request $request, UsageEvents $usage): Response
    {
        /** @var LinkTarget $target */
        $target = $request->attributes->get(BindTenantOfCustomerLink::TARGET);
        $page = $this->articles->forArticle($target->id, $target->language);

        return $this->answer($request, $page, $usage, counts: ! $target->test);
    }

    public function citation(Request $request, UsageEvents $usage, string $articleId, string $versionId): Response
    {
        $valid = preg_match('/^[0-9a-f-]{36}$/D', $versionId) === 1;

        return $valid ? $this->answer($request, $this->articles->forCitation($articleId, $versionId), $usage) : self::unknown($request);
    }

    public function media(HelpContent $help, string $articleId, string $file): RedirectResponse|Response
    {
        $url = $help->mediaUrl($articleId, $file);

        return $url === null ? new Response('', 404) : new RedirectResponse($url, 302);
    }

    /** @param  array<mixed>  $headers  what the limiter says about the next try */
    public static function busy(Request $request, array $headers): Response
    {
        $response = self::plain($request, 'busy', 429);
        foreach ($headers as $name => $value) {
            $response->headers->set((string) $name, is_scalar($value) ? (string) $value : null);
        }

        return $response;
    }

    /** The one answer for everything that is not a page of ours (C-10). It names no company. */
    public static function unknown(Request $request): Response
    {
        return self::plain($request, 'unknown', 404);
    }

    /** @param  Page  $page */
    private function answer(Request $request, array $page, UsageEvents $usage, bool $counts = true): Response
    {
        if ($page['state'] === 'unknown') {
            return self::unknown($request);
        }
        $variantId = $page['article']['variant_id'] ?? null;
        if ($counts && is_string($variantId) && $request->isMethod('GET') && preg_match(self::NOT_A_READER, (string) $request->userAgent()) !== 1) {
            DB::transaction(fn () => $usage->viewed($variantId, 'link')); // Doc 10 FR-12
        }

        return self::render($page, 200);
    }

    /** @param  'unknown'|'busy'  $state */
    private static function plain(Request $request, string $state, int $status): Response
    {
        $language = $request->getPreferredLanguage(['en', 'am']) ?? 'en';

        return self::render(['state' => $state, 'language' => $language, 'brand' => null, 'article' => null, 'title' => null, 'updated_at' => null, 'current_url' => null, 'language_matches' => true], $status);
    }

    /** @param  array{state: string, language: string, brand: string|null, article: array<string, mixed>|null, title: string|null, updated_at: string|null, current_url: string|null, language_matches: bool}  $page */
    private static function render(array $page, int $status): Response
    {
        $language = in_array($page['language'], ['en', 'am'], true) ? $page['language'] : 'en';
        $zone = $page['brand'] === null ? null : DB::table('tenants')->value('timezone_name');
        $updated = $page['updated_at'] === null ? null
            : Carbon::parse($page['updated_at'])->setTimezone(is_string($zone) ? $zone : 'UTC')->settings(['locale' => $language])->isoFormat('D MMMM YYYY');

        $line = static fn (string $key): string => (string) __('kb.page.'.$key, ['date' => $updated], $language);

        return new Response(view('customer.article', [
            'page' => $page,
            'language' => $language,
            'title' => $page['title'] ?? $line($page['state']),
            'updated' => $updated === null ? null : $line($page['state'] === 'updated' ? 'older_version_on' : 'updated_on'),
            'blocks' => $page['article'] === null ? [] : self::blocks($page['article']),
            'line' => $line,
        ]), $status, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }

    /**
     * The article's blocks (Doc 10 FR-02) in the few shapes the page draws. Everything is text: the view escapes it.
     *
     * @param  array<string, mixed>  $article
     * @return list<array{shape: string, text: string, items: list<string>, rows: list<list<string>>, src: string}>
     */
    private static function blocks(array $article): array
    {
        $texts = static fn (mixed $list): array => is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
        $out = [];
        foreach (is_array($article['blocks'] ?? null) ? $article['blocks'] : [] as $block) {
            if (! is_array($block)) {
                continue;
            }
            $type = is_string($block['type'] ?? null) ? $block['type'] : 'paragraph';
            $url = is_string($block['url'] ?? null) ? $block['url'] : null;
            $items = $texts($block['items'] ?? null);
            $shape = match ($type) {
                'heading', 'table', 'anchor' => $type,
                'list' => ($block['ordered'] ?? false) === true ? 'numbered' : 'list',
                'callout' => $items === [] ? 'callout' : 'also_asked',
                'image' => $url === null ? 'missing_image' : 'image',
                default => 'paragraph',
            };
            $text = $block[match ($type) {
                'image' => 'alt', 'anchor' => 'anchor', default => 'text'
            }] ?? '';
            $out[] = [
                'shape' => $shape,
                'text' => is_string($text) ? $text : '',
                'items' => $items,
                'rows' => array_values(array_map($texts, is_array($block['rows'] ?? null) ? $block['rows'] : [])),
                'src' => $url === null || ! is_string($article['article_id'] ?? null) ? '' : '/kb/media/'.$article['article_id'].'/'.basename($url),
            ];
        }

        return $out;
    }
}
