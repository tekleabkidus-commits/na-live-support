<?php

declare(strict_types=1);

namespace App\Support\I18n;

use App\Domain\Translations\ShippedTexts;
use App\Domain\Translations\TextHits;
use App\Domain\Translations\TextOverrides;
use App\Support\Settings\SettingsRepository;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Translation\Translator;
use Throwable;

/**
 * The §14 fallback chain and missing-translation telemetry (Doc 01 AC-06, C-08).
 *
 * C-08 fixes the chain: user language → tenant default → English. Laravel's stock
 * Translator knows exactly one fallback locale, which cannot express the middle hop — an
 * Amharic-default tenant whose agent chose Oromo must fall back to the TENANT's Amharic
 * before English, or the tenant's language choice silently means nothing.
 *
 * Every hop that misses is telemetry (§14: "missing-translation telemetry recorded per
 * key/language"): a structured log carrying `metric: i18n.missing_translation`, deduped
 * per process so a hot loop cannot flood the log stream. AC-06's bar is that this
 * telemetry is ZERO across every shipped key in every launch language — the sweep in
 * tests/Feature/Foundation/I18nFallbackTest.php walks the full `en` key space through
 * `am` proving exactly that.
 *
 * THE TENANT HOP CAN NEVER BREAK RENDERING. Resolving the tenant default reads the
 * settings engine, and a translator that throws because Redis blinked would turn every
 * page into a 500 — so that hop degrades to skipped on any failure, silently for the
 * user and visibly for telemetry. Rendering an English string on a bad day is the
 * designed behaviour (C-08's final fallback), not an error.
 *
 * A COMPANY'S OWN WORDING (Doc 16 FR-06) lies over the shipped text of the same language, in
 * every hop: own Amharic, shipped Amharic, own English, shipped English. A whole group, which
 * is what the pages ask for, is filled line by line the same way, so one missing Oromo text
 * shows in English and the rest of the page stays Oromo.
 */
final class TelemetricTranslator extends Translator
{
    private const FINAL_FALLBACK = 'en';

    private bool $testLanguage = false;

    /** @var array<string, true> */
    private array $reportedMisses = [];

    /** @var array<string, list<string>> "language|group" => shipped texts it lacks; files change with a release only */
    private static array $gaps = [];

    /**
     * @param  array<string, mixed>  $replace
     * @return string|array<mixed>
     */
    public function get($key, array $replace = [], $locale = null, $fallback = true): string|array
    {
        $line = $this->found($key, $replace, $locale, $fallback);

        return $this->testLanguage && $line !== $key ? TestLanguage::say($line) : $line;
    }

    /** Doc 16 T-08: every text of this request in the made-up language of the sweep. */
    public function speakTestLanguage(bool $yes): void
    {
        $this->testLanguage = $yes;
    }

    /**
     * @param  string  $key
     * @param  array<string, mixed>  $replace
     * @param  string|null  $locale
     * @param  bool  $fallback
     * @return string|array<mixed>
     */
    private function found($key, array $replace, $locale, $fallback): string|array
    {
        // Non-string results (whole groups) and explicit no-fallback calls keep stock
        // behaviour — the chain exists for user-visible strings, not for introspection.
        if ($fallback === false) {
            return parent::get($key, $replace, $locale, false);
        }

        foreach ($this->chain($locale) as $tryLocale) {
            $line = parent::get($key, $replace, $tryLocale, false);

            if (is_array($line)) {
                $this->hits()?->shownGroup($key, $tryLocale);

                return $this->filled($key, $line, $replace, $locale);
            }
            if ($line !== $key) {
                $this->hits()?->shown($key, $tryLocale);

                return $line;
            }

            $this->recordMiss($key, $tryLocale);
        }

        // Every hop missed: the key itself leaks to the surface — which AC-06 exists to
        // make impossible for shipped keys, and telemetry has already said so per locale.
        return $key;
    }

    /**
     * The shipped line, with the company's own wording over it.
     *
     * @param  string  $namespace
     * @param  string  $group
     * @param  string  $locale
     * @param  string|null  $item  null for a whole group, whatever the framework's own note says
     * @param  array<string, mixed>  $replace
     * @return string|array<mixed>|null
     */
    protected function getLine($namespace, $group, $locale, $item, array $replace): string|array|null
    {
        $line = parent::getLine($namespace, $group, $locale, $item, $replace); // @phpstan-ignore argument.type
        $own = $namespace === '*' ? $this->own($locale) : [];
        if ($own === []) {
            return $line;
        }
        $path = $item === null ? $group : $group.'.'.$item;
        if (isset($own[$path])) {
            return $this->makeReplacements($own[$path], $replace);
        }
        if ($line !== null && ! is_array($line)) {
            return $line;
        }
        $filled = $line ?? [];
        foreach ($own as $key => $text) {
            if (str_starts_with($key, $path.'.')) {
                Arr::set($filled, substr($key, strlen($path) + 1), $this->makeReplacements($text, $replace));
            }
        }

        return $filled === [] ? $line : $filled;
    }

    /**
     * A group in one language with every hole filled from the next hop.
     *
     * @param  array<mixed>  $found
     * @param  array<string, mixed>  $replace
     * @return array<mixed>
     */
    private function filled(string $key, array $found, array $replace, ?string $locale): array
    {
        $chain = $this->chain($locale);
        $first = $chain[0];
        $missing = $first === self::FINAL_FALLBACK || str_contains($key, '::') ? [] : $this->holes($key, $first);
        if ($missing === []) {
            return $found;
        }
        foreach ($missing as $path) {
            $this->recordMiss($path, $first);
        }
        $whole = [];
        foreach (array_reverse($chain) as $hop) {
            $lines = parent::get($key, $replace, $hop, false);
            $whole = is_array($lines) ? array_replace_recursive($whole, $lines) : $whole;
        }

        return $whole;
    }

    /** @return list<string> */
    private function holes(string $group, string $locale): array
    {
        $gaps = self::$gaps[$locale.'|'.$group] ??= (static function () use ($group, $locale): array {
            $shipped = app(ShippedTexts::class);
            $lacks = array_keys(array_diff_key($shipped->in(self::FINAL_FALLBACK), $shipped->in($locale)));

            return array_values(array_filter($lacks, static fn (string $key): bool => str_starts_with($key, $group.'.')));
        })();

        return $gaps === [] ? [] : array_values(array_filter($gaps, fn (string $key): bool => ! isset($this->own($locale)[$key])));
    }

    /** @return array<string, string> the company's own texts, or none: a page is never lost over them */
    private function own(string $locale): array
    {
        try {
            return app(TenantContext::class)->isBound() ? app(TextOverrides::class)->in($locale) : [];
        } catch (Throwable) {
            return [];
        }
    }

    private function hits(): ?TextHits
    {
        try {
            return app(TenantContext::class)->isBound() ? app(TextHits::class) : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * user language → tenant default → English, de-duplicated in order (C-08).
     *
     * @return list<string>
     */
    private function chain(?string $locale): array
    {
        return array_values(array_unique(array_filter([
            $locale ?? $this->locale,
            $this->tenantDefaultLocale(),
            self::FINAL_FALLBACK,
        ])));
    }

    private function tenantDefaultLocale(): ?string
    {
        try {
            if (! app(TenantContext::class)->isBound()) {
                return null;
            }

            $language = app(SettingsRepository::class)->get('tenant.default_language');

            return is_string($language) && $language !== '' ? $language : null;
        } catch (Throwable) {
            return null; // see the class docblock — this hop must never break rendering
        }
    }

    private function recordMiss(string $key, string $locale): void
    {
        if (str_contains($key, '.')) {
            $this->hits()?->missed($key, $locale); // for the company's worklist: every request, not once per process
        }

        $dedupe = $locale.'|'.$key;

        if (isset($this->reportedMisses[$dedupe])) {
            return;
        }

        $this->reportedMisses[$dedupe] = true;

        Log::warning('missing translation', [
            'translation' => $key, // not "key": ScrubSecrets removes what stands under that name
            'locale' => $locale,
            'metric' => 'i18n.missing_translation',
        ]);
    }
}
