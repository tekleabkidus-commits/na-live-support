<?php

declare(strict_types=1);

namespace App\Domain\Translations;

use App\Domain\Ai\Language\LanguageGate;
use App\Domain\Modules\ModuleGate;
use App\Domain\Telegram\Direct\TemplateResolver;
use App\Support\Values\Scalar;
use Illuminate\Support\Facades\DB;

/**
 * Can customers be offered this language? (Doc 16 FR-07, AC-04; B6-S14 N10.) Each module says
 * by its own rule whether the company's own texts are complete in it; a module that is off is
 * not asked. The share of translated platform texts is shown beside it and decides nothing.
 *
 * @phpstan-type Part array{part: string, done: int, of: int}
 */
final class Readiness
{
    /** The customer's side of the survey (Doc 12 FR-31, Doc 13): what a rating cannot be asked without. */
    public const SURVEY = [
        'workflow.csat.prompt', 'workflow.csat.window_closed', 'workflow.csat.comment_prompt', 'workflow.csat.thanks',
        'widget.csat.question', 'widget.csat.optional', 'widget.csat.star', 'widget.csat.thanks',
    ];

    public function __construct(
        private readonly ShippedTexts $shipped,
        private readonly TextOverrides $own,
        private readonly LanguageGate $regulated,
        private readonly ModuleGate $modules,
        private readonly TemplateResolver $botTexts,
    ) {}

    /** @return array{translated: int, texts: int, percent: float, parts: list<Part>, ready: bool} */
    public function of(string $language): array
    {
        $texts = count($this->shipped->in('en'));
        $translated = count(array_intersect_key($this->texts($language), $this->shipped->in('en')));
        $parts = array_values(array_filter([$this->bots($language), $this->welcome($language), $this->survey($language), $this->regulated($language)], static fn (?array $part): bool => $part !== null));

        return [
            'translated' => $translated, 'texts' => $texts,
            // Never rounded up to 100: one missing text is one missing text.
            'percent' => $texts === 0 ? 100.0 : floor($translated * 1000 / $texts) / 10,
            'parts' => $parts,
            'ready' => array_filter($parts, static fn (array $part): bool => $part['done'] < $part['of']) === [],
        ];
    }

    /** @return array<string, string> shipped texts and the company's own over them */
    private function texts(string $language): array
    {
        return $this->own->in($language) + $this->shipped->in($language);
    }

    /**
     * Doc 05 §14: a bot offers a language when each message it sends has words in it, the company's own or the shipped ones (ADR 0080).
     *
     * @return Part|null
     */
    private function bots(string $language): ?array
    {
        if (! $this->modules->on('telegram.enabled')) {
            return null;
        }
        $bots = DB::table('telegram_bots')->where('status', 'active')->pluck('id')->all();
        if ($bots === []) {
            return null;
        }

        $of = count($bots) * count(TemplateResolver::REQUIRED_KEYS);
        $missing = array_sum(array_map(fn (mixed $bot): int => count($this->botTexts->missing(Scalar::text($bot), $language)), $bots));

        return ['part' => 'bots', 'of' => $of, 'done' => $of - $missing];
    }

    /**
     * Doc 13 J04: a widget with a welcome of its own needs it in this language; one without uses the platform's.
     *
     * @return Part|null
     */
    private function welcome(string $language): ?array
    {
        if (! $this->modules->on('livechat.enabled')) {
            return null;
        }
        $of = $done = 0;
        foreach (DB::table('widgets as w')->join('widget_config_versions as v', 'v.id', '=', 'w.live_version_id')->whereNull('w.deleted_at')->pluck('v.config')->all() as $config) {
            $decoded = json_decode(Scalar::text($config), true);
            $welcome = array_filter((array) data_get($decoded, 'content.welcome', []), static fn (mixed $text): bool => is_string($text) && trim($text) !== '');
            if ($welcome !== []) {
                $of++;
                $done += isset($welcome[$language]) ? 1 : 0;
            }
        }
        if ($of === 0) {
            return ['part' => 'welcome', 'of' => 1, 'done' => isset($this->texts($language)['widget.home.greeting']) ? 1 : 0];
        }

        return ['part' => 'welcome', 'of' => $of, 'done' => $done];
    }

    /** @return Part|null */
    private function survey(string $language): ?array
    {
        return $this->modules->on('surveys.enabled') ? ['part' => 'survey', 'of' => count(self::SURVEY), 'done' => count(array_intersect_key(array_flip(self::SURVEY), $this->texts($language)))] : null;
    }

    /**
     * Doc 09 §14: the responsible-gaming message, the hand-over and the sentence that says it is an assistant.
     *
     * @return Part
     */
    private function regulated(string $language): array
    {
        return ['part' => 'regulated', 'of' => 3, 'done' => 3 - count($this->regulated->missingTemplates($language))];
    }
}
