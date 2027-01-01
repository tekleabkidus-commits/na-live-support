<?php

declare(strict_types=1);

namespace App\Domain\Reports\Dashboards;

use App\Domain\Reports\Query\ReportViewer;

/** What a wall may show at this moment: a dashboard (null = the live floor) with its maker's scope and without any person's figures. */
final readonly class TvScreen
{
    public function __construct(public string $id, public string $label, public ?Board $board, public ReportViewer $viewer, public string $language) {}
}
