<?php

declare(strict_types=1);

namespace App\Domain\Reports\Query;

/**
 * One answer: a value, on how many things it rests, and for a rate its two sides (BR-06). `value` is null when there is
 * nothing to speak of — a median of nothing is not zero.
 */
final readonly class MetricRow
{
    /** @param array<string, string|null> $group dimension → value, empty for a total */
    public function __construct(public array $group, public ?float $value, public int $n, public ?float $of = null, public ?float $per = null, public ?string $at = null) {}
}
