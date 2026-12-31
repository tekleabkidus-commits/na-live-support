<?php

declare(strict_types=1);

namespace App\Domain\Reports\Sources;

use App\Domain\Reports\Store\Fact;

/**
 * One kind of object that numbers are counted from. `facts()` reads the truth as it is NOW and answers every fact
 * the object stands for — never "what this event adds" (ADR 0060). An object that no longer counts answers [].
 */
interface FactSource
{
    /** The word in report_touches.source_type and report_facts.source_type. */
    public function type(): string;

    /** @return list<Fact> */
    public function facts(string $sourceId): array;

    /** SQL that lists every source id of the bound company — for the first filling and for a rebuild. */
    public function allIdsSql(): string;

    /** The condition that narrows allIdsSql() to what a stretch of time can touch; its two values are the end and the beginning. */
    public function within(): string;
}
