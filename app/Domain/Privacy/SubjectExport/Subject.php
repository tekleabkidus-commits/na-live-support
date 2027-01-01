<?php

declare(strict_types=1);

namespace App\Domain\Privacy\SubjectExport;

/** Whose data a package holds, and what the person who asked for it may hand over. */
final readonly class Subject
{
    /**
     * @param  list<string>  $customers  the profile, and those that were merged into it
     * @param  bool  $rg  whoever asked may see the responsible-gaming flag (Doc 08 BR-03)
     */
    public function __construct(public string $customerId, public array $customers, public bool $rg) {}
}
