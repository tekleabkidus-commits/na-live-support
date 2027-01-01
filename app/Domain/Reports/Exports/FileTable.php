<?php

declare(strict_types=1);

namespace App\Domain\Reports\Exports;

use Closure;
use DateTimeImmutable;

/**
 * Rows for a spreadsheet, read one at a time so that a long list never stands in memory. A value is a number, a text, an
 * instant or null; a number is exactly the one the page got, never rounded.
 */
final readonly class FileTable
{
    /**
     * @param  list<FileColumn>  $columns
     * @param  Closure(): iterable<list<string|int|float|DateTimeImmutable|null>>  $rows
     */
    public function __construct(public array $columns, public Closure $rows) {}
}
