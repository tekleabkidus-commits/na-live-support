<?php

declare(strict_types=1);

namespace App\Domain\Modules;

use App\Domain\Translations\Languages;
use App\Support\Flags\FeatureRegistry;
use App\Support\Flags\TenantFlagStore;
use App\Support\Settings\LocalTime;
use Illuminate\Support\Facades\Lang;

/**
 * The switch board as the page draws it (Doc 16 FR-11; B6-S13): finished sentences in the
 * person's language, so the board, the stop page and the confirmation can never say three
 * different things about one switch.
 *
 * What a switch costs is worked out BEFORE it is pressed, on the same page load, from live
 * figures (L02, L04). The server works it out again when it is pressed.
 */
final class SwitchBoard
{
    /** Modules whose articles, bots or widgets have a wording of their own in "nothing is deleted". */
    /** The first line about these says already what waits while they are off. */
    private const SAYS_IT_WAITS = ['voice.enabled'];

    private const OWN_KEPT = ['kb.enabled' => 'kept_kb'];

    public function __construct(
        private readonly ModuleCatalog $catalog,
        private readonly FeatureRegistry $flags,
        private readonly ModuleSwitches $switches,
        private readonly ModuleUsage $usage,
        private readonly ParkedWork $parked,
        private readonly TenantFlagStore $store,
        private readonly LocalTime $time,
        private readonly Languages $languages,
    ) {}

    /** @return array<string, mixed> */
    public function page(): array
    {
        $away = $this->storeAway();
        $history = $away === null ? $this->switches->history() : [];
        $waiting = $away === null ? $this->parked->counts() : [];
        $figures = $this->usage->all();
        $staff = $away === null ? $this->usage->staff() : 0;

        return [
            'modules' => array_map(fn (string $key): array => $this->card($key, $history, $waiting, $figures, $staff, $away), $this->catalog->modules()),
            'others' => array_map(fn (string $key): array => $this->part($key, $away), $this->catalog->partsOf('')),
            'edges' => $this->edges(),
            'store_away' => $away === null ? null : $this->time->clock($away),
        ];
    }

    /**
     * The confirmation of one flip, for a module, a part or a stop.
     *
     * @return array{title: string, lead: ?string, also: ?array{title: string, body: string}, lines: list<string>, kept: string, typed: bool, confirmed: list<string>, action: string}
     */
    public function confirm(string $key, bool $on): array
    {
        $plan = $this->switches->plan($key, $on);
        $name = $this->name($key);
        $moves = [...$plan->also, ...$plan->needs];
        $also = null;
        if ($on && $plan->needs !== []) {
            $also = ['title' => (string) __('flags.confirm.needs_title', ['module' => $name, 'needs' => $this->names($plan->needs)]), 'body' => (string) __('flags.confirm.needs_body', ['module' => $name, 'needs' => $this->names($plan->needs)])];
        } elseif ($plan->also !== []) {
            $word = $on ? 'back' : 'also';
            $also = [
                'title' => trans_choice("flags.confirm.{$word}_title", count($plan->also)),
                'body' => trans_choice("flags.confirm.{$word}_body", count($plan->also), ['modules' => $this->names($plan->also)]),
            ];
        }
        $count = count($moves) + 1;

        return [
            'title' => (string) __($plan->closesLastChannel ? 'flags.confirm.last_title' : ($on ? 'flags.confirm.on_title' : 'flags.confirm.off_title'), ['module' => $name]),
            'lead' => $plan->closesLastChannel ? (string) __('flags.confirm.last_lead') : null,
            'also' => $also,
            'lines' => $on ? $this->linesOn($key, $plan) : $this->linesOff($key, $plan),
            'kept' => $on ? (string) __('flags.confirm.recorded') : ($plan->closesLastChannel ? (string) __('flags.confirm.last_allowed') : $this->kept($key)),
            'typed' => $plan->closesLastChannel,
            'confirmed' => $moves,
            'action' => $count > 1 ? trans_choice($on ? 'flags.confirm.do_on_all' : 'flags.confirm.do_off_all', $count) : (string) __($on ? 'flags.confirm.do_on' : 'flags.confirm.do_off', ['module' => $name]),
        ];
    }

    public function name(string $key): string
    {
        return (string) __($this->catalog->entry($key)['label_i18n_key'] ?? $key);
    }

    /** The live figure of a module in one line, with its age when it could not be counted now. */
    public function figure(string $module): string
    {
        return $this->figureLine($module, $this->usage->all());
    }

    /** Since when the switches cannot be read, or null. */
    public function storeAway(): ?int
    {
        $this->store->positions();

        return $this->store->awaySince();
    }

    /**
     * @param  array<string, array{is_on: bool, changed_at: string, changed_by: ?string, reason: ?string, cascade_from: ?string}>  $history
     * @param  array<string, int>  $waiting
     * @param  array<string, array{figures: array<string, int|float>, at: int, stale: bool}>  $figures
     * @return array<string, mixed>
     */
    private function card(string $key, array $history, array $waiting, array $figures, int $staff, ?int $away): array
    {
        $on = $this->flags->active($key);
        $entry = $this->catalog->entry($key);
        $last = $history[$key] ?? null;
        $count = $waiting[$key] ?? 0;
        $parks = ($entry['parks'] ?? []) !== [];

        return [
            'key' => $key,
            'name' => $this->name($key),
            'on' => $on,
            'movable' => ($entry['tenant_toggleable'] ?? false) && $away === null,
            'usage' => $this->figureLine($key, $figures),
            'provenance' => match (true) {
                $away !== null => (string) __('flags.screen.last_known', ['time' => $this->time->clock($away)]),
                $last === null => (string) __($on ? 'flags.screen.on_setup' : 'flags.screen.off_setup'),
                default => (string) __($on ? 'flags.screen.on_since' : 'flags.screen.off_since', ['time' => $this->time->stamp($last['changed_at']), 'person' => $last['changed_by'] ?? '…']),
            },
            'reason' => $last['reason'] ?? null,
            'needs' => $this->catalog->requires($key) === [] ? null : (string) __('flags.screen.needs', ['modules' => $this->names($this->catalog->requires($key))]),
            'went_with' => ! $on && isset($last['cascade_from']) ? (string) __('flags.screen.went_with', ['module' => $this->name($last['cascade_from'])]) : null,
            'waiting' => $count === 0 ? null : [
                'text' => trans_choice('flags.waiting.'.self::waitingWord($key), $count, ['count' => number_format($count)]),
                'line' => (string) __($key === 'voice.enabled' ? 'flags.waiting.voice_line' : 'flags.waiting.line'),
            ],
            'parts' => array_map(fn (string $part): array => $this->part($part, $away), $this->catalog->partsOf($key)),
            'clauses' => [
                (string) __('flags.screen.clause_nav', ['module' => $this->name($key)]),
                (string) __('flags.screen.clause_api'),
                (string) __($parks ? 'flags.screen.clause_park' : 'flags.screen.clause_nopark'),
            ],
            'kept' => $this->kept($key),
            'confirm' => $away === null ? $this->confirm($key, ! $on) : null,
        ];
    }

    /** @return array{key: string, name: string, on: bool, movable: bool, text: string, stop: bool, confirm: array<string, mixed>|null} */
    private function part(string $key, ?int $away): array
    {
        $entry = $this->catalog->entry($key);
        $on = $this->flags->active($key);
        $movable = ($entry['tenant_toggleable'] ?? false) && $away === null;

        return [
            'key' => $key,
            'name' => $this->name($key),
            'on' => $on,
            'movable' => $movable,
            'text' => (string) __($on ? 'flags.screen.part_on' : 'flags.screen.part_off', ['part' => $this->name($key)]),
            'stop' => ($entry['kind'] ?? null) === 'stop',
            'confirm' => $movable ? $this->confirm($key, ! $on) : null,
        ];
    }

    /** @return list<array{from: string, to: string, from_name: string, to_name: string, text: string}> */
    private function edges(): array
    {
        $edges = [];
        foreach ($this->catalog->modules() as $module) {
            foreach ($this->catalog->requires($module) as $needed) {
                $edges[] = [
                    'from' => $module, 'to' => $needed,
                    'from_name' => $this->name($module), 'to_name' => $this->name($needed),
                    'text' => (string) __('flags.requires', ['module' => $this->name($module), 'needs' => $this->name($needed)]),
                ];
            }
        }

        return $edges;
    }

    /** @return list<string> */
    private function linesOff(string $key, SwitchPlan $plan): array
    {
        $entry = $this->catalog->entry($key);
        if (($entry['kind'] ?? null) !== 'module') {
            return [];
        }
        $figures = $this->usage->of($key);
        $name = $this->name($key);
        $staff = $this->usage->staff();
        $lines = [trans_choice('flags.impact.menu', $staff, ['module' => $name, 'count' => number_format($staff)]), (string) __('flags.impact.api')];
        $short = str_replace('.enabled', '', $key);

        foreach ([$key, ...$plan->also] as $module) {
            $line = $this->impactOf($module);
            if ($line !== null) {
                $lines[] = $line;
            }
        }
        if (isset($entry['channel'])) {
            $open = $this->usage->openConversations($entry['channel']);
            $lines[] = trans_choice('flags.impact.channel_open', $open, ['count' => number_format($open)]);
        }
        if (($entry['parks'] ?? []) !== [] && ! in_array($key, self::SAYS_IT_WAITS, true)) {
            $own = "flags.impact.{$short}_parks"; // a module may have its own words for what waits
            $lines[] = (string) __(Lang::has($own) ? $own : 'flags.impact.parks');
        }
        if (($figures['unsent'] ?? 0) > 0) {
            $lines[] = trans_choice("flags.impact.{$short}_unsent", (int) $figures['unsent'], ['count' => number_format($figures['unsent'])]);
        }
        if ($plan->closesLastChannel) {
            $others = array_values(array_diff($this->catalog->customerChannels(), [$key]));
            array_unshift($lines, (string) __('flags.confirm.last_body', ['others' => $this->names($others), 'module' => $name]));
        }

        return $lines;
    }

    /** @return list<string> */
    private function linesOn(string $key, SwitchPlan $plan): array
    {
        $waiting = $this->parked->counts();
        $count = array_sum(array_map(static fn (string $module): int => $waiting[$module] ?? 0, [$key, ...$plan->also, ...$plan->needs]));

        return $count === 0 ? [] : [trans_choice('flags.confirm.waiting', $count, ['count' => number_format($count)])];
    }

    private function impactOf(string $module): ?string
    {
        $figures = $this->usage->of($module);
        $n = static fn (string $name): string => number_format($figures[$name] ?? 0);

        return match ($module) {
            'telegram.enabled' => trans_choice('flags.impact.telegram', (int) ($figures['bots'] ?? 0), ['count' => $n('bots'), 'per_day' => $n('per_day')]),
            'livechat.enabled' => (string) __('flags.impact.livechat', ['per_day' => $n('per_day')]),
            'ai_chatbot.enabled' => (string) __('flags.impact.ai_chatbot', ['share' => $n('share'), 'per_day' => $n('per_day')]),
            'automation.enabled' => trans_choice('flags.impact.automation', (int) ($figures['rules'] ?? 0), ['count' => $n('rules')]),
            default => Lang::has($line = 'flags.impact.'.str_replace('.enabled', '', $module)) ? (string) __($line) : null,
        };
    }

    private function kept(string $key): string
    {
        if (isset(self::OWN_KEPT[$key])) {
            $count = (int) ($this->usage->of($key)['articles'] ?? 0);

            return trans_choice('flags.impact.'.self::OWN_KEPT[$key], $count, ['count' => number_format($count)]);
        }

        return (string) __('flags.impact.kept', ['module' => $this->name($key)]);
    }

    /** @param array<string, array{figures: array<string, int|float>, at: int, stale: bool}> $all */
    private function figureLine(string $module, array $all): string
    {
        $known = $all[$module] ?? null;
        if ($known === null) {
            return (string) __('flags.usage.unknown');
        }
        $f = $known['figures'];
        $short = str_replace('.enabled', '', $module);
        $main = match ($short) {
            'telegram' => $f['bots'] ?? 0,
            'livechat' => $f['widgets'] ?? 0,
            'ai_copilot' => $f['week'] ?? 0,
            'kb' => $f['articles'] ?? 0,
            'surveys' => $f['sent'] ?? 0,
            'sla' => $f['policies'] ?? 0,
            'automation' => $f['rules'] ?? 0,
            'reports' => $f['saved'] ?? 0,
            default => 1,
        };
        $replace = array_map(static fn (int|float $v): string => is_float($v) ? number_format($v, 1) : number_format($v), $f);
        if (isset($f['gb'])) {
            $replace['gb'] = number_format($f['gb'], 1); // a whole number comes back from the kept copy without its decimals
        }
        $replace += ['count' => number_format($main), 'needed' => (string) count($this->catalog->dependents($module))];
        if ($short === 'translation') {
            $replace = [
                'languages' => implode(', ', array_map(static fn (string $code): string => (string) __('ref.language.'.$code), $this->languages->enabled())),
                'missing' => trans_choice('flags.usage.translation_missing', (int) ($f['missing'] ?? 0), ['count' => number_format($f['missing'] ?? 0)]),
            ];
        }
        $line = Lang::has('flags.usage.'.$short) ? trans_choice('flags.usage.'.$short, (int) $main, $replace) : (string) __('flags.usage.unknown');

        return $known['stale'] ? $line.' · '.__('flags.usage.stale', ['age' => $this->time->age($known['at'])]) : $line;
    }

    /** @param list<string> $keys */
    private function names(array $keys): string
    {
        $names = array_map($this->name(...), $keys);
        $last = array_pop($names);

        return $names === [] ? (string) $last : implode(', ', $names).' '.__('flags.and').' '.$last;
    }

    private static function waitingWord(string $key): string
    {
        return match ($key) {
            'telegram.enabled' => 'telegram',
            'voice.enabled' => 'voice',
            default => 'other',
        };
    }
}
