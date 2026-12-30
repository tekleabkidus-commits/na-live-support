<?php

declare(strict_types=1);

namespace App\Domain\Automation\Actions;

use InvalidArgumentException;

/**
 * Doc 12 §8 — an action card cannot be saved like this. It names the field, so the editor can
 * show the error at the card: `$field` is the key on the card, `$problem` one of the codes below.
 */
final class ActionCardRefused extends InvalidArgumentException
{
    public const UNKNOWN_FIELD = 'unknown_field';

    public const FIELD_MISSING = 'field_missing';

    /** The card names a row (a queue, a person, …) that does not exist. */
    public const UNKNOWN_TARGET = 'unknown_target';

    public const UNKNOWN_TASK = 'unknown_task';

    public function __construct(string $message, public readonly string $field, public readonly string $problem, public readonly int $position = 0)
    {
        parent::__construct($message);
    }

    /** The same refusal, for the action at this place in the rule's list. */
    public function at(int $position): self
    {
        return new self($this->getMessage(), $this->field, $this->problem, $position);
    }

    /** @return array<string, list<string>> the `errors` of the problem answer (C-04) */
    public function errors(): array
    {
        return [sprintf('actions.%d.%s', $this->position, $this->field) => [$this->problem]];
    }
}
