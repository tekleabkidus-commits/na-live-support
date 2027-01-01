<?php

declare(strict_types=1);

namespace App\Domain\Privacy\SubjectExport;

/**
 * What a module holds about a customer, for the customer's own eyes (Doc 17 FR-14, T-06).
 *
 * Nothing internal and nobody of the staff by name: a note is about the customer but written for
 * colleagues, and "an agent" answers who did something.
 */
interface SubjectCollector
{
    /** The section's key: `privacy.package.section.*`, and the name of its list in the file. */
    public function section(): string;

    /** The file it stands in. */
    public function file(): string;

    /** @return list<string> the fields for the readable report (`privacy.package.field.*`) */
    public function columns(): array;

    /** @return iterable<array<string, scalar|list<string>|null>> */
    public function rows(Subject $subject): iterable;
}
