<?php

declare(strict_types=1);

namespace App\Domain\Reports\Registry;

use Closure;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Doc 15 §4.1 — the one dictionary (BR-01). A family file adds entries; nothing else in the product may define a number.
 *
 * Every entry is made only when it is asked for: one that fails breaks its own card and no other (FS-05).
 */
final class MetricRegistry
{
    /** The eight families of FR-02, and the platform's own numbers (Doc 17 R-02 "Doc 15's platform family"). */
    public const FAMILIES = ['agent', 'team', 'customer', 'ai', 'telegram', 'livechat', 'sms', 'sla', 'platform'];

    /** @var array<string, Closure(): Metric>|null */
    private ?array $entries = null;

    /** @var array<string, Metric> */
    private array $made = [];

    /** @var array<string, true> those whose fault is in the log already */
    private array $broken = [];

    public function has(string $key): bool
    {
        return isset($this->entries()[$key]);
    }

    public function get(string $key): Metric
    {
        $make = $this->entries()[$key] ?? throw MetricUnknown::key($key);

        return $this->made[$key] ??= $make();
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys($this->entries());
    }

    /** @return list<Metric> */
    public function family(string $family): array
    {
        return array_values(array_filter(array_map($this->get(...), $this->keys()), static fn (Metric $metric): bool => $metric->family === $family));
    }

    /** @return list<Metric> */
    public function all(): array
    {
        return array_map($this->get(...), $this->keys());
    }

    /**
     * The entry, or null when it is unknown or its class fails. For everything that only wants to name a number or walk past
     * it: one broken class takes itself out and is named in the log, and the others stay (FS-05). `get()` and `all()` stay
     * strict, so that the card of that number, and every gate, sees the fault.
     */
    public function find(string $key): ?Metric
    {
        try {
            return $this->has($key) ? $this->get($key) : null;
        } catch (Throwable $e) {
            if (! isset($this->broken[$key])) {
                $this->broken[$key] = true;
                Log::error('reports: a number cannot be built', ['metric' => 'reports.metric_broken', 'keys' => [$key], 'exception' => $e::class, 'error' => $e->getMessage()]);
            }

            return null;
        }
    }

    /** @return list<Metric> all that can be built */
    public function working(): array
    {
        return array_values(array_filter(array_map($this->find(...), $this->keys())));
    }

    /** For a test or a later module: one more entry, never a second meaning for a key (FR-03). */
    public function add(string $key, Closure $make): void
    {
        $entries = $this->entries();
        if (isset($entries[$key])) {
            throw new \LogicException(sprintf('the key "%s" is taken; a number is deprecated and replaced, never redefined', $key));
        }
        /** @var Closure(): Metric $make */
        $entries[$key] = $make;
        $this->entries = $entries;
    }

    /** @return array<string, Closure(): Metric> */
    private function entries(): array
    {
        if ($this->entries === null) {
            $book = new MetricBook;
            Families\People::write($book);
            Families\Customers::write($book);
            Families\Ai::write($book);
            Families\Channels::write($book);
            Families\Service::write($book);
            Families\Platform::write($book);
            Families\Live::write($book);
            $this->entries = $book->entries();
        }

        return $this->entries;
    }
}
