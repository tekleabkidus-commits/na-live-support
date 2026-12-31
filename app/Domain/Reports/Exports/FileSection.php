<?php

declare(strict_types=1);

namespace App\Domain\Reports\Exports;

/** One part of a file: a panel as PanelReader answered it, and the same numbers as a table. */
final readonly class FileSection
{
    /** @param array<string, mixed>|null $panel for the drawn file; null for the list behind a number */
    public function __construct(public string $title, public FileTable $table, public ?array $panel = null, public ?string $note = null) {}
}
