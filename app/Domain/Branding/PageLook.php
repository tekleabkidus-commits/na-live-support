<?php

declare(strict_types=1);

namespace App\Domain\Branding;

use App\Domain\Branding\Assets\BrandAssets;
use App\Domain\Branding\Emails\EmailFrame;
use App\Domain\Translations\Languages;
use App\Models\User;
use App\Support\Cache\TenantCache;
use App\Support\Rbac\CapabilityMapProvider;
use App\Support\Settings\LocalTime;
use App\Support\Tenancy\RunsWithinTenant;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * The look a page is drawn in (Doc 16 FR-01, FR-03, FS-01, §9; B7-S18, B7-S21): the published one, or
 * the draft for the one session that asked to see it. When the look cannot be read the platform's
 * own stands there: a page without a brand works, a page without itself does not.
 *
 * @phpstan-import-type Payload from ThemePayload
 *
 * @phpstan-type Look array{version: int, payload: Payload, preview: bool, saved: ?string}
 */
final class PageLook
{
    use RunsWithinTenant;

    /** Session key: this session looks at the draft. Not the company, not the person's other browser (B7-S18 R05). */
    public const PREVIEW = 'branding.preview';

    private const OVER_SECONDS = 3600;

    private const HELD = 'branding.page_look';

    public function __construct(
        private readonly ThemeStore $themes,
        private readonly ThemeTokens $tokens,
        private readonly DraftDesk $desk,
        private readonly GuestBrand $guests,
        private readonly Languages $languages,
        private readonly CapabilityMapProvider $maps,
        private readonly LocalTime $time,
        private readonly TenantContext $context,
        private readonly TenantCache $cache,
    ) {}

    /** @return array{css: string, title: string, favicon: ?string, preview: ?array{saved: string}} what stands around every page */
    public function head(Request $request): array
    {
        $look = $this->of($request);
        if ($look !== null && $request->routeIs('branding.page', 'settings.branding.*')) {
            // The editor is never drawn in the look it edits: a draft nobody can read has to be repairable (B7-S10).
            return ['css' => '', 'title' => $look['payload']['product_name'], 'favicon' => $look['payload']['favicon'], 'preview' => null];
        }
        if ($look === null) {
            $config = config('app.name');

            return ['css' => '', 'title' => is_string($config) ? $config : '', 'favicon' => null, 'preview' => null];
        }

        return [
            'css' => $this->tokens->css($look['payload']), 'title' => $look['payload']['product_name'], 'favicon' => $look['payload']['favicon'],
            'preview' => $look['preview'] ? ['saved' => (string) $look['saved']] : null,
        ];
    }

    /** @return array{product: string, logo: ?string}|null the mark alone, for a page that has nothing else */
    public function mark(Request $request): ?array
    {
        $look = $this->of($request);
        $logo = $look === null ? null : ($look['payload']['logo_light'] ?? $look['payload']['logo_dark']);

        return $look === null ? null : ['product' => $look['payload']['product_name'], 'logo' => $logo === null ? null : BrandAssets::address($logo)];
    }

    /** @return array<string, mixed>|null what the parts of a page draw the company with */
    public function shared(Request $request): ?array
    {
        $look = $this->of($request);
        if ($look === null) {
            return null;
        }
        $user = $request->user('staff');

        return $this->facts($look['payload'], app()->getLocale()) + [
            'version' => $look['version'], 'preview' => $look['preview'],
            // Only who can do something about it is told; everybody else has a page that works (B7-S21 U01).
            'away' => $user instanceof User && $this->context->isBound() && ($since = $this->themes->away()) !== null && $this->maps->mapFor($user)->allows('branding.edit')
                ? ['text' => (string) __('branding.away.text'), 'since' => (string) __('branding.away.since', ['time' => $this->time->clock($since)])] : null,
            'swap' => $user instanceof User ? ['text' => (string) __('branding.swap.text', ['product' => $look['payload']['product_name']]), 'ok' => (string) __('branding.swap.ok')] : null,
        ];
    }

    /**
     * @param  Payload  $payload
     * @return array{product: string, company: string, logo: array{light: string, dark: string}|null, links: list<array{label: string, url: string}>, copyright: string, login: array{background: string, color: string, image: ?string, scrim: int, welcome: string}}
     */
    public function facts(array $payload, string $language): array
    {
        $chain = $this->context->isBound() ? $this->languages->chain($language) : [$language, 'en'];
        [$light, $dark] = [$payload['logo_light'] ?? $payload['logo_dark'], $payload['logo_dark'] ?? $payload['logo_light']];
        $links = [];
        foreach ($payload['links'] as $link) {
            $links[] = ['label' => EmailFrame::first($link['label'], $chain) ?: (string) parse_url($link['url'], PHP_URL_HOST), 'url' => $link['url']];
        }
        $image = $payload['login']['background'] === 'image' ? $payload['login']['image'] : null;

        return [
            'product' => $payload['product_name'], 'company' => $payload['company_name'],
            'logo' => $light === null || $dark === null ? null : ['light' => BrandAssets::address($light), 'dark' => BrandAssets::address($dark)],
            'links' => $links, 'copyright' => EmailFrame::first($payload['copyright'], $chain) ?: '© '.now()->year.' '.$payload['company_name'],
            'login' => [
                'background' => $image === null ? 'color' : 'image', 'color' => $payload['login']['color'], 'image' => $image === null ? null : BrandAssets::address($image),
                'scrim' => $payload['login']['scrim'], 'welcome' => EmailFrame::first($payload['login']['welcome'], $chain),
            ],
        ];
    }

    /** FR-03: this session, and only this one, sees the draft from now on. */
    public function startPreview(Request $request): void
    {
        $request->session()->put(self::PREVIEW, (string) Str::uuid7());
    }

    /**
     * A page asks for several things at once, and each answer writes the whole session back: one that was on
     * its way when the person left would bring the mark back. So the end is kept beside the session too.
     */
    public function endPreview(Request $request): void
    {
        $mark = $request->session()->pull(self::PREVIEW);
        if (is_string($mark)) {
            $this->cache->put('branding:preview_over:'.$mark, true, self::OVER_SECONDS, 'branding.preview.started');
        }
    }

    public function previewing(Request $request): bool
    {
        $mark = $request->hasSession() ? $request->session()->get(self::PREVIEW) : null;
        if (! is_string($mark)) {
            return false;
        }
        if ($this->cache->get('branding:preview_over:'.$mark) === true) {
            $request->session()->forget(self::PREVIEW);

            return false;
        }

        return true;
    }

    /** @return Look|null */
    private function of(Request $request): ?array
    {
        if ($request->attributes->has(self::HELD)) {
            /** @var Look|null */
            return $request->attributes->get(self::HELD);
        }
        try {
            $user = $request->user('staff');
            $tenant = $this->context->tenantIdOrNull() ?? ($user instanceof User ? $user->tenantId() : $this->guests->tenant($request));
            $look = $tenant === null ? null : $this->withinTenant($tenant, fn (): array => $this->find($request, $user instanceof User ? $user : null), $this->context);
        } catch (Throwable $e) {
            Log::error('a page is drawn without the look of its company', ['metric' => 'branding.look_failed', 'exception' => $e::class, 'error' => $e->getMessage()]);
            $look = null;
        }
        $request->attributes->set(self::HELD, $look);

        return $look;
    }

    /** @return Look */
    private function find(Request $request, ?User $user): array
    {
        if ($user !== null && $this->previewing($request) && $this->maps->mapFor($user)->allows('branding.edit') && ($draft = $this->themes->draft()) !== null) {
            $desk = $this->desk->state($user);
            // The draft carries its own name; the published look reads it from the setting.
            $saved = (string) __('branding.preview.saved', ['time' => (string) $desk['saved'], 'person' => (string) $desk['saved_by']]);

            return ['version' => 0, 'payload' => $draft, 'preview' => true, 'saved' => $saved];
        }

        return $this->themes->live() + ['preview' => false, 'saved' => null];
    }
}
