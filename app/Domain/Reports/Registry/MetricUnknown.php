<?php

declare(strict_types=1);

namespace App\Domain\Reports\Registry;

use InvalidArgumentException;

final class MetricUnknown extends InvalidArgumentException
{
    public static function key(string $key): self
    {
        return new self(sprintf('the dictionary has no number called "%s"', $key));
    }
}
