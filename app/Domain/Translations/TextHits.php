<?php

declare(strict_types=1);

namespace App\Domain\Translations;

use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Throwable;

/**
 * Which texts people really reach, and which of those are missing in their language (Doc 16
 * US-07, T-03; Doc 01 §14). Counted in Redis while the page is made and written to
 * `translation_hits` every few minutes, so a text costs no database time.
 *
 * A gap is always counted. A text that is there is counted on one request in twenty and stands
 * for twenty (T-03: sampled): the column says when a text was last seen, not an exact number.
 */
final class TextHits
{
    private const SAMPLE = 20;

    private const KEEP_SECONDS = 172800;

    /** @var array<string, int> "language|key" => gaps in this request */
    private array $misses = [];

    /** @var array<string, true> */
    private array $seen = [];

    private ?bool $sampling = null;

    public function __construct(private readonly TenantContext $context, private readonly ShippedTexts $shipped) {}

    public function missed(string $key, string $language): void
    {
        $this->misses[$language.'|'.$key] = 1; // once for a request: a text shown in every row of a list was reached once
    }

    public function shown(string $key, string $language): void
    {
        if ($this->sampling ??= random_int(1, self::SAMPLE) === 1) {
            $this->seen[$language.'|'.$key] = true;
        }
    }

    /** A page asks for its texts as one group: every line of it was reached. */
    public function shownGroup(string $group, string $language): void
    {
        if (! ($this->sampling ??= random_int(1, self::SAMPLE) === 1)) {
            return;
        }
        foreach (array_keys($this->shipped->in($language)) as $key) {
            if (str_starts_with($key, $group.'.')) {
                $this->seen[$language.'|'.$key] = true;
            }
        }
    }

    /** At the end of the request or job, while the company is still bound. */
    public function hold(): void
    {
        if (($this->misses === [] && $this->seen === []) || ! $this->context->isBound()) {
            return;
        }
        try {
            $counted = ['miss' => array_keys($this->misses), 'hit' => array_keys($this->seen)];
            foreach (array_filter($counted) as $kind => $fields) {
                // One call for all of them: a page reaches a few hundred texts.
                Redis::connection('volatile')->command('eval', [
                    "for i = 3, #ARGV do redis.call('HINCRBY', KEYS[1], ARGV[i], ARGV[1]) end return redis.call('EXPIRE', KEYS[1], ARGV[2])",
                    [$this->name($kind), $kind === 'miss' ? 1 : self::SAMPLE, self::KEEP_SECONDS, ...$fields], 1,
                ]);
            }
        } catch (Throwable) {
            // Counting is a help. A page never fails because of it.
        }
        $this->misses = $this->seen = [];
        $this->sampling = null;
    }

    /** Moves the counters to the table, for the bound company. Returns how many texts were counted. */
    public function write(): int
    {
        $redis = Redis::connection('volatile');
        $rows = [];
        foreach (['miss', 'hit'] as $kind) {
            $name = $this->name($kind);
            $taken = $name.':taken';
            if (! $redis->exists($taken)) {
                if (! $redis->exists($name)) {
                    continue;
                }
                $redis->rename($name, $taken); // what comes in from now on starts a new count
            }
            /** @var array<string, string> $counts */
            $counts = $redis->hgetall($taken);
            foreach ($counts as $field => $count) {
                [$language, $key] = [...explode('|', $field, 2), ''];
                $rows[$field] ??= ['key' => $key, 'language' => $language, 'hits' => 0, 'misses' => 0];
                $rows[$field][$kind === 'miss' ? 'misses' : 'hits'] += (int) $count;
            }
        }
        foreach (array_chunk(array_values($rows), 500) as $chunk) {
            DB::table('translation_hits')->upsert(
                array_map(fn (array $r): array => ['id' => (string) Str::uuid7(), 'tenant_id' => $this->context->tenantId(), 'key' => $r['key'], 'language_code' => $r['language'], 'day' => DB::raw('current_date'), 'hits' => $r['hits'], 'misses' => $r['misses']], $chunk),
                ['tenant_id', 'language_code', 'day', 'key'],
                ['hits' => DB::raw('translation_hits.hits + excluded.hits'), 'misses' => DB::raw('translation_hits.misses + excluded.misses'), 'last_hit_at' => DB::raw('clock_timestamp()')],
            );
        }
        $redis->del($this->name('miss').':taken', $this->name('hit').':taken');

        return count($rows);
    }

    /** Counts are a worklist for this week, not a history. */
    public function forgetOld(int $days = 60): int
    {
        return DB::table('translation_hits')->whereRaw('day < current_date - ?::int', [$days])->delete();
    }

    private function name(string $kind): string
    {
        return sprintf('t:%s:texts:%s', $this->context->tenantId(), $kind);
    }
}
