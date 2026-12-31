<?php

declare(strict_types=1);

namespace App\Domain\Translations;

use App\Support\Settings\LocalTime;
use App\Support\Values\Scalar;
use Illuminate\Support\Facades\DB;

/**
 * The table of the platform's texts (Doc 16 FR-06a, NFR-04; B6-S14 N01 to N05). It opens on the
 * texts that are missing, those that people reached most often first: a worklist, not a wall.
 *
 * All keys are in memory (the shipped files) and one query brings the week's counts, so ten
 * thousand keys are filtered and sorted without the database seeing them.
 *
 * @phpstan-type Filter array{state: 'missing'|'modified'|'all', namespace: ?string, class: ?string, q: ?string}
 */
final class TextManager
{
    public const PAGE = 50;

    public function __construct(
        private readonly ShippedTexts $shipped,
        private readonly LocalTime $time,
    ) {}

    /**
     * @param  Filter  $filter
     * @return array{rows: list<array<string, mixed>>, next: ?string, counts: array{missing: int, modified: int, all: int, found: int}, reached: array{gaps: int, times: int, below: int}}
     */
    public function page(string $language, array $filter, ?string $after = null, int $size = self::PAGE): array
    {
        $english = $this->shipped->in('en');
        $own = $this->own($language);
        $theirs = $this->shipped->in($language);
        $hits = $this->hits($language);

        $found = $this->find($filter, $english, $theirs, $own);
        $order = [];
        foreach ($found as $key) {
            $order[$key] = $filter['state'] === 'missing' ? ($hits[$key]['gaps'] ?? 0) : ($hits[$key]['all'] ?? 0);
        }
        uksort($order, static fn (string $a, string $b): int => ($order[$b] <=> $order[$a]) ?: strcmp($a, $b));

        $rows = [];
        $next = null;
        $last = '';
        [$afterHits, $afterKey] = self::cursor($after);
        foreach ($order as $key => $count) {
            if ($afterKey !== null && ($count > $afterHits || ($count === $afterHits && strcmp($key, $afterKey) <= 0))) {
                continue;
            }
            if (count($rows) === $size) {
                $next = $last;
                break;
            }
            $rows[] = $this->row($key, $english[$key], $theirs[$key] ?? null, $own[$key] ?? null, $hits[$key] ?? null, $count);
            $last = $count.'|'.$key;
        }

        $gaps = array_diff_key($english, $theirs, $own);
        $reached = array_filter(array_map(static fn (string $key): int => $hits[$key]['gaps'] ?? 0, array_keys($gaps)));
        $shown = $filter['state'] === 'missing' ? array_sum(array_map(static fn (array $row): int => $order[Scalar::text($row['key'])], $rows)) : 0;

        return [
            'rows' => $rows, 'next' => $next,
            'counts' => ['missing' => count($gaps), 'modified' => count(array_intersect_key($own, $english)), 'all' => count($english), 'found' => count($found)],
            'reached' => ['gaps' => count($reached), 'times' => array_sum($reached), 'below' => max(0, array_sum($reached) - $shown)],
        ];
    }

    /**
     * Everything a file holds (T-03), in the order of the keys.
     *
     * @param  Filter  $filter
     * @return iterable<array{key: string, english: string, text: string}>
     */
    public function export(string $language, array $filter): iterable
    {
        $english = $this->shipped->in('en');
        $own = $this->own($language);
        $theirs = $this->shipped->in($language);
        $keys = $this->find($filter, $english, $theirs, $own);
        sort($keys);
        foreach ($keys as $key) {
            yield ['key' => $key, 'english' => $english[$key], 'text' => $own[$key]['value'] ?? $theirs[$key] ?? ''];
        }
    }

    /** @return array<string, mixed> one row again, after a save */
    public function one(string $key, string $language): array
    {
        $hits = $this->hits($language)[$key] ?? null;

        return $this->row($key, $this->shipped->in('en')[$key] ?? '', $this->shipped->in($language)[$key] ?? null, $this->own($language)[$key] ?? null, $hits, $hits['all'] ?? 0);
    }

    /**
     * @param  Filter  $filter
     * @param  array<string, string>  $english
     * @param  array<string, string>  $theirs
     * @param  array<string, array{value: string, version: int, at: string, by: ?string}>  $own
     * @return list<string>
     */
    private function find(array $filter, array $english, array $theirs, array $own): array
    {
        $words = array_values(array_filter(preg_split('/\s+/u', mb_strtolower(trim($filter['q'] ?? ''))) ?: [], static fn (string $w): bool => $w !== ''));
        $found = [];
        foreach ($english as $key => $text) {
            if ($filter['state'] === 'missing' && (isset($theirs[$key]) || isset($own[$key]))) {
                continue;
            }
            if ($filter['state'] === 'modified' && ! isset($own[$key])) {
                continue;
            }
            if ($filter['namespace'] !== null && ! str_starts_with($key, $filter['namespace'].'.')) {
                continue;
            }
            if ($filter['class'] !== null && ShippedTexts::forCustomers($key) !== ($filter['class'] === 'customer')) {
                continue;
            }
            if ($words !== []) {
                $hay = mb_strtolower($key."\n".$text."\n".($theirs[$key] ?? '')."\n".($own[$key]['value'] ?? ''));
                foreach ($words as $word) {
                    if (! str_contains($hay, $word)) {
                        continue 2;
                    }
                }
            }
            $found[] = $key;
        }

        return $found;
    }

    /**
     * @param  array{value: string, version: int, at: string, by: ?string}|null  $own
     * @param  array{gaps: int, all: int, at: string}|null  $hits
     * @return array<string, mixed>
     */
    private function row(string $key, string $english, ?string $theirs, ?array $own, ?array $hits, int $count): array
    {
        return [
            'key' => $key,
            'namespace' => strtok($key, '.'),
            'customer' => ShippedTexts::forCustomers($key),
            'english' => $english,
            'shipped' => $theirs,
            'own' => $own['value'] ?? null,
            'version' => $own['version'] ?? 0,
            'changed' => $own === null ? null : (string) __('translations.table.changed_by', ['person' => $own['by'] ?? '…', 'time' => $this->time->stamp($own['at'])]),
            'missing' => $theirs === null && $own === null,
            'guarded' => TextRules::isGuarded($key),
            'rich' => TextRules::isRich($key),
            'count' => $count,
            'seen' => $hits === null ? null : $this->time->age($hits['at']),
            'keep' => TextRules::placeholders($english),
        ];
    }

    /** @return array<string, array{value: string, version: int, at: string, by: ?string}> */
    private function own(string $language): array
    {
        $own = [];
        /** @var object{key: string, value: string, version: int|string, at: string, name: ?string} $row */
        foreach (DB::table('translation_overrides as t')->leftJoin('users as u', 'u.id', '=', 't.updated_by')->where('t.language_code', $language)
            ->get(['t.key', 't.value', 't.version', DB::raw('t.updated_at::text AS at'), 'u.name']) as $row) {
            $own[$row->key] = ['value' => $row->value, 'version' => (int) $row->version, 'at' => $row->at, 'by' => $row->name];
        }

        return $own;
    }

    /** @return array<string, array{gaps: int, all: int, at: string}> the last seven days */
    private function hits(string $language): array
    {
        $hits = [];
        /** @var object{key: string, gaps: int|string, hits: int|string, at: string} $row */
        foreach (DB::table('translation_hits')->where('language_code', $language)->whereRaw('day > current_date - 7')->groupBy('key')
            ->get(['key', DB::raw('sum(misses) AS gaps'), DB::raw('sum(hits) AS hits'), DB::raw('max(last_hit_at)::text AS at')]) as $row) {
            $hits[$row->key] = ['gaps' => (int) $row->gaps, 'all' => (int) $row->gaps + (int) $row->hits, 'at' => $row->at];
        }

        return $hits;
    }

    /** @return array{0: int, 1: ?string} */
    private static function cursor(?string $after): array
    {
        return $after !== null && preg_match('/^(\d{1,12})\|(.+)$/', $after, $m) === 1 ? [(int) $m[1], $m[2]] : [0, null];
    }
}
