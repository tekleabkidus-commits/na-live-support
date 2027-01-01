<?php

declare(strict_types=1);

namespace App\Domain\Reports\Exports;

use DateTimeImmutable;

/**
 * Everything a file says. Once it is in somebody's mail nobody can look at the filter bar, so what the screen would tell is
 * written into it: range, filters, scope, who asked and when, how far the numbers were checked, and what was left out (FR-16).
 */
final readonly class FileContent
{
    /**
     * @param  list<array{key: string, label: string, value: string}>  $facts  the stamp, in the order in which it is written
     * @param  list<FileSection>  $sections
     * @param  list<array{title: string, reason: string, text: string}>  $skipped
     * @param  list<array{key: string, version: int, label: string, sentence: string}>  $numbers  the dictionary entries that were used
     */
    public function __construct(
        public string $title,
        public string $language,
        public string $watermark,
        public string $reference,
        public DateTimeImmutable $made,
        public array $facts,
        public array $sections,
        public array $skipped,
        public array $numbers,
    ) {}

    public function fact(string $key): ?string
    {
        foreach ($this->facts as $fact) {
            if ($fact['key'] === $key) {
                return $fact['value'];
            }
        }

        return null;
    }
}
