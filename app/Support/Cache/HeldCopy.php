<?php

declare(strict_types=1);

namespace App\Support\Cache;

use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * A company's small configuration, held close because every request needs it: the module
 * switches, the published theme, the changed texts, the languages (Doc 16 §12).
 *
 * Three places, asked in this order:
 *   1. this process, for at most two seconds, so a hot path costs an array lookup;
 *   2. Redis `t:{tenant}:held:{name}`, dropped by every write, and never filled with an answer
 *      that is older than the last write (ChangeMark);
 *   3. the source, which is always a table and is always the truth (C-07).
 *
 * FAIL-STATIC (Doc 16 FS-01, FS-03). When the source cannot be read, the last answer this
 * platform had is used, however old it is: first this process's own, then Redis `…:last`
 * (seven days). Nothing changes its state because a store is away. awaySince() says so.
 */
final class HeldCopy
{
    private const HERE_SECONDS = 2.0;

    private const LAST_SECONDS = 604800;

    /** @var array<string, array{at: float, value: array<array-key, mixed>}> */
    private static array $here = [];

    /** @var array<string, int> unix time of the first failed read since the last good one */
    private static array $awaySince = [];

    public function __construct(private readonly TenantContext $context) {}

    /**
     * @param  Closure(): array<array-key, mixed>  $source
     * @return array<array-key, mixed> empty when the source is away and nothing was ever held
     */
    public function read(string $name, int $sharedSeconds, Closure $source): array
    {
        $key = $this->key($name);
        $held = self::$here[$key] ?? null;
        if ($held !== null && (hrtime(true) / 1e9) - $held['at'] < self::HERE_SECONDS) {
            return $held['value'];
        }

        $shared = $this->shared($key);
        if ($shared !== null) {
            return $this->hold($key, $shared);
        }

        $mark = $this->mark($key); // before the table is read
        try {
            $value = $source();
        } catch (Throwable $e) {
            self::$awaySince[$key] ??= time();
            Log::error('a held copy cannot be read from its table: the last one stays', [
                'metric' => 'held_copy.source_away', 'name' => $name, 'exception' => $e::class,
            ]);

            return $this->hold($key, $held['value'] ?? $this->shared($key.':last') ?? []);
        }

        unset(self::$awaySince[$key]);
        $this->share($key, $value, $sharedSeconds, $mark);

        return $this->hold($key, $value);
    }

    /** After the commit of a write, never before it: a reader in between would hold the old value again. */
    public function forget(string $name): void
    {
        $key = $this->key($name);
        unset(self::$here[$key]);
        try {
            ChangeMark::change(Redis::connection('volatile'), $key);
        } catch (Throwable $e) {
            Log::warning('a held copy could not be dropped, it ends by itself', ['name' => $name, 'exception' => $e::class]);
        }
    }

    /** Unix time since when the source does not answer, or null when the last read was good. */
    public function awaySince(string $name): ?int
    {
        return self::$awaySince[$this->key($name)] ?? null;
    }

    /** Each test begins with nothing held. */
    public static function flushHere(): void
    {
        self::$here = [];
        self::$awaySince = [];
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private function hold(string $key, array $value): array
    {
        self::$here[$key] = ['at' => hrtime(true) / 1e9, 'value' => $value];

        return $value;
    }

    /** @return array<array-key, mixed>|null */
    private function shared(string $key): ?array
    {
        try {
            $raw = Redis::connection('volatile')->get($key);
        } catch (Throwable) {
            return null;
        }
        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($decoded) ? $decoded : null;
    }

    /** @return string|null null: Redis does not answer, so nothing is kept there either */
    private function mark(string $key): ?string
    {
        try {
            return ChangeMark::now(Redis::connection('volatile'), $key);
        } catch (Throwable) {
            return null;
        }
    }

    /** @param array<array-key, mixed> $value */
    private function share(string $key, array $value, int $seconds, ?string $mark): void
    {
        if ($mark === null) {
            return;
        }
        try {
            $json = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            ChangeMark::keep(Redis::connection('volatile'), $key, $mark, $json, [$key => $seconds, $key.':last' => self::LAST_SECONDS]);
        } catch (Throwable) {
            // The table answered; a copy that cannot be kept costs time, not truth.
        }
    }

    private function key(string $name): string
    {
        return sprintf('t:%s:held:%s', $this->context->tenantId(), $name);
    }
}
