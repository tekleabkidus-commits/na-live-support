<?php

declare(strict_types=1);

namespace App\Domain\Privacy\Erasure;

/**
 * One table's part of an erasure: which rows still hold something, and what is done to them.
 * `$left` must be false for a row once the step has done its work, or the run would never end.
 */
final readonly class TableStep
{
    /**
     * @param  string  $class  the line of the report it counts in (`privacy.class.*`)
     * @param  string  $left  SQL condition on `x`
     * @param  string|null  $set  SQL of an UPDATE's SET; null deletes the row
     */
    public function __construct(
        public string $class,
        public string $table,
        public string $left,
        public ?string $set = null,
        public string $key = 'id',
    ) {}
}
