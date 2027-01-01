<?php

declare(strict_types=1);

namespace App\Domain\Reports\Live;

use App\Domain\Reports\Query\ReportViewer;

/**
 * Which part of the company's floor one person sees: the same scope as in the reports (MetricQuery::scope), so that the
 * live number and tomorrow's number count the same work. A responsible-gaming queue is absent, not hidden, for whoever may
 * not see such cases (P15-14).
 *
 * @phpstan-import-type Picture from FloorTruth
 * @phpstan-import-type Queue from FloorTruth
 * @phpstan-import-type Agent from FloorTruth
 */
final readonly class FloorScope
{
    /** @var array<string, list<string>> */
    private array $teamsOf;

    /** @var array<string, true> */
    private array $rgQueues;

    /** The second limit of a viewer who has two (ReportViewer::and). */
    private ?self $within;

    /**
     * @param  Picture  $picture
     * @param  string|null  $only  one department, chosen on the screen
     */
    public function __construct(private ReportViewer $viewer, array $picture, private ?string $only = null)
    {
        $this->within = $viewer->within === null ? null : new self($viewer->within, $picture, $only);
        $this->teamsOf = array_column($picture['agents'], 'teams', 'id');
        $this->rgQueues = array_fill_keys(array_column(array_filter($picture['queues'], static fn (array $queue): bool => $queue['is_rg']), 'id'), true);
    }

    /** Does this department belong to the person's part? A department that is not chosen now still does. */
    public function reaches(?string $department): bool
    {
        if ($this->within?->reaches($department) === false) {
            return false;
        }

        return match ($this->viewer->scope) {
            'All' => true,
            'Dept', 'Team' => $department !== null && in_array($department, $this->viewer->departmentIds, true),
            default => false,
        };
    }

    /** @param Queue $queue */
    public function seesQueue(array $queue): bool
    {
        return $this->reaches($queue['department']) && $this->chosen($queue['department']) && ! $this->hidesQueue($queue['id']);
    }

    public function seesRg(): bool
    {
        return $this->viewer->seesRg;
    }

    public function hidesQueue(?string $queue): bool
    {
        return $queue !== null && isset($this->rgQueues[$queue]) && ! $this->viewer->seesRg;
    }

    /** Work somebody holds, or work that waits (agent = null). */
    public function seesWork(?string $department, ?string $queue, ?string $agent): bool
    {
        if ($this->hidesQueue($queue) || ! $this->chosen($department) || $this->within?->seesWork($department, $queue, $agent) === false) {
            return false;
        }

        return match ($this->viewer->scope) {
            'All' => true,
            'Own' => $agent === $this->viewer->userId,
            'Team' => ($teams = $agent === null ? [] : ($this->teamsOf[$agent] ?? [])) !== [] ? array_intersect($teams, $this->viewer->teamIds) !== [] : $this->reaches($department),
            default => $this->reaches($department),
        };
    }

    /** @param Agent $agent */
    public function seesAgent(array $agent): bool
    {
        if (($this->only !== null && ! in_array($this->only, $agent['departments'], true)) || $this->within?->seesAgent($agent) === false) {
            return false;
        }

        return match ($this->viewer->scope) {
            'All' => true,
            'Own' => $agent['id'] === $this->viewer->userId,
            'Team' => $agent['id'] === $this->viewer->userId || array_intersect($agent['teams'], $this->viewer->teamIds) !== [],
            'Dept' => $agent['id'] === $this->viewer->userId || array_intersect($agent['departments'], $this->viewer->departmentIds) !== [],
            default => false,
        };
    }

    public function chosen(?string $department): bool
    {
        return $this->only === null || $department === $this->only;
    }
}
