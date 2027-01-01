<?php

declare(strict_types=1);

namespace App\Domain\Reports\Query;

use RuntimeException;

/** Why a number is not shown. The surface turns the reason into its own honest state; nothing is quietly left out. */
final class MetricRefused extends RuntimeException
{
    public const PEOPLE = 'individual_metrics';

    public const SCOPE = 'no_scope';

    public const COMPANY = 'company_wide';

    public const DIMENSION = 'dimension';

    public const LIVE = 'live_tier';

    private function __construct(public readonly string $reason, string $message, public readonly ?string $detail = null)
    {
        parent::__construct($message);
    }

    public static function people(string $key): self
    {
        return new self(self::PEOPLE, sprintf('"%s" names people and needs reports.agents.individual', $key));
    }

    public static function scope(): self
    {
        return new self(self::SCOPE, 'this person has no scope for reports');
    }

    public static function company(string $key): self
    {
        return new self(self::COMPANY, sprintf('"%s" belongs to no department and is shown to the scope All only', $key));
    }

    public static function dimension(string $key, string $dimension): self
    {
        return new self(self::DIMENSION, sprintf('"%s" cannot be cut by "%s"', $key, $dimension), $dimension);
    }

    public static function live(string $key): self
    {
        return new self(self::LIVE, sprintf('"%s" is a live number and never part of a report (BR-03)', $key));
    }
}
