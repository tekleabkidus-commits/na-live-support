<?php

declare(strict_types=1);

namespace App\Domain\Reports\Dashboards;

use RuntimeException;

/** Why a dashboard is not saved. Nothing of it was written; the person's work is still on their screen. */
final class BoardRefused extends RuntimeException
{
    /**
     * @param  'conflict'|'layout'|'widgets'|'name'|'teams'|'tv'|'range'|'screens'  $reason
     * @param  array<string, list<array<string, mixed>>>  $widgets  by widget id: the registry's faults, each with its sentence
     */
    public function __construct(public readonly string $reason, string $message, public readonly array $widgets = [], public readonly ?int $version = null)
    {
        parent::__construct($message);
    }
}
