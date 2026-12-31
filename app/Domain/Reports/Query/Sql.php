<?php

declare(strict_types=1);

namespace App\Domain\Reports\Query;

/** A piece of SQL with its values, in the order the question marks stand. */
final class Sql
{
    /** @param list<mixed> $bindings */
    public function __construct(public string $text = '', public array $bindings = []) {}

    public function add(string $text, mixed ...$bindings): self
    {
        $this->text .= $text;
        array_push($this->bindings, ...array_values($bindings));

        return $this;
    }

    public function append(self $other): self
    {
        $this->text .= $other->text;
        array_push($this->bindings, ...$other->bindings);

        return $this;
    }
}
