<?php

declare(strict_types=1);

namespace App\Domain\Reports\Dashboards;

use App\Domain\Reports\Query\MetricQuery;
use App\Domain\Reports\Query\MetricRefused;
use App\Domain\Reports\Query\ReportViewer;
use App\Domain\Reports\Registry\MetricRegistry;
use App\Domain\Reports\Support\Cast;
use App\Models\User;
use App\Support\Rbac\CapabilityMapProvider;
use App\Support\Tenancy\TenantContext;
use InvalidArgumentException;

/**
 * What the people it is shared with will see (EC-05, B5-H07): how many cannot open it at all, how many find a lock on a
 * part. Each person is asked for as if they opened it now, with the same check the numbers go through.
 */
final class ShareHealth
{
    /** @var array<string, ReportViewer|null> by user id; null = has no right to reports */
    private array $viewers = [];

    public function __construct(
        private readonly TenantContext $context,
        private readonly MetricRegistry $registry,
        private readonly MetricQuery $query,
        private readonly CapabilityMapProvider $maps,
    ) {}

    /**
     * @param  list<BoardWidget>  $widgets
     * @param  list<string>  $teamIds
     * @return array{people: int, shut_out: int, partly: int, widgets: list<array{id: string, people: int}>}
     */
    public function of(string $ownerId, string $sharing, array $teamIds, array $widgets): array
    {
        $out = ['people' => 0, 'shut_out' => 0, 'partly' => 0, 'widgets' => []];
        $perWidget = [];
        foreach ($this->audience($ownerId, $sharing, $teamIds) as $person) {
            $out['people']++;
            $viewer = $this->viewer($person);
            if ($viewer === null) {
                $out['shut_out']++;

                continue;
            }
            $locked = array_filter($widgets, fn (BoardWidget $widget): bool => $this->locked($widget, $viewer));
            $out['partly'] += $locked === [] ? 0 : 1;
            foreach ($locked as $widget) {
                $perWidget[$widget->id] = ($perWidget[$widget->id] ?? 0) + 1;
            }
        }
        foreach ($perWidget as $id => $people) {
            $out['widgets'][] = ['id' => (string) $id, 'people' => $people];
        }

        return $out;
    }

    /** True when this viewer gets a lock instead of the widget. */
    public function locked(BoardWidget $widget, ReportViewer $viewer): bool
    {
        try {
            $spec = $widget->panel();
            if ($spec->live($this->registry)) {
                return $viewer->scope === 'None';
            }
            foreach ($spec->known($this->registry) as $metric) {
                $this->query->permit($metric, $spec->by, $spec->filters, $viewer);
            }
        } catch (MetricRefused $e) {
            return $e->reason !== MetricRefused::DIMENSION;
        } catch (InvalidArgumentException) {
            return false; // it "needs update" for everybody; that is no question of rights
        }

        return false;
    }

    private function viewer(User $person): ?ReportViewer
    {
        $id = $person->identifier();
        if (! array_key_exists($id, $this->viewers)) {
            $this->viewers[$id] = $this->maps->mapFor($person)->allows('reports.view') ? ReportViewer::of($person) : null;
        }

        return $this->viewers[$id];
    }

    /**
     * @param  list<string>  $teamIds
     * @return iterable<User>
     */
    private function audience(string $ownerId, string $sharing, array $teamIds): iterable
    {
        if ($sharing === 'private') {
            return [];
        }
        $people = User::query()->whereNull('disabled_at')->whereNull('service_account_at')->where('id', '!=', $ownerId);
        if ($sharing === 'team') {
            $people->whereRaw('id IN (SELECT m.user_id FROM team_members m WHERE m.tenant_id = ? AND m.team_id = ANY(?::uuid[]))', [$this->context->tenantId(), Cast::toPgArray($teamIds)]);
        }

        return $people->orderBy('id')->lazyById(200);
    }
}
