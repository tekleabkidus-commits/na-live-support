<?php

declare(strict_types=1);

namespace App\Domain\Reports\Registry;

use InvalidArgumentException;

/** One side of a formula: which fact, which of its rows, and how they become a number. */
final readonly class Measure
{
    public const OPS = ['count', 'sum', 'avg', 'median', 'p90', 'max', 'running'];

    /** @param array<string, string|int|bool|list<string>> $where family dimensions the rows must have; a list = any of them; "channel" is the column */
    public function __construct(public string $fact, public string $op = 'count', public array $where = [])
    {
        if (! in_array($op, self::OPS, true)) {
            throw new InvalidArgumentException(sprintf('"%s" is no way to count', $op));
        }
    }
}
