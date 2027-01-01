<?php

declare(strict_types=1);

namespace App\Domain\Reports\Exports;

/** One column of a table in a file: the dictionary key for a machine, the words for a person (R-05, B5-I03). */
final readonly class FileColumn
{
    /** @param 'text'|'date'|'datetime'|'count'|'seconds'|'percent'|'score'|'money'|'ratio' $type */
    public function __construct(public string $key, public string $label, public string $type = 'text') {}

    public function isNumber(): bool
    {
        return ! in_array($this->type, ['text', 'date', 'datetime'], true);
    }
}
