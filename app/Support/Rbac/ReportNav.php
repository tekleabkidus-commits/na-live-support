<?php

declare(strict_types=1);

namespace App\Support\Rbac;

use App\Domain\Reports\Pages\ReportBook;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Doc 15 §8: the menu of the report area, and the one row "Reports" in the menus around it. Finished links only, made
 * for this person on the server: the page never learns a permission key and never guesses one (Doc 03 T-04).
 */
final class ReportNav
{
    /** Inside the report area the whole menu travels; on these pages only the way in. */
    private const AROUND = ['admin', 'admin/*', 'conversations/*', 'inbox', 'inbox/*'];

    private const AREA = ['reports', 'reports/*'];

    /** How many of one's own dashboards the menu lists; the page Dashboards has them all. */
    private const SAVED = 5;

    public function __construct(private readonly CapabilityMapProvider $maps) {}

    /** @return array{entry: array{href: string, label: string}, back?: array{href: string, label: string}|null, groups?: list<array{key: string, label: string, links: list<array{key: string, href: string, label: string}>}>}|null */
    public function for(Request $request): ?array
    {
        $inside = $request->is(...self::AREA);
        $user = $inside || $request->is(...self::AROUND) ? $request->user('staff') : null;
        if (! $user instanceof User) {
            return null;
        }
        $map = $this->maps->mapFor($user);
        if (! $map->allows('reports.view')) {
            return null;
        }
        $entry = ['href' => '/reports', 'label' => $this->word('nav.entry')];
        if (! $inside) {
            return ['entry' => $entry];
        }

        $links = [
            ['live', '/reports/live', $map->allows('reports.supervisor.live')],
            ['rescue', '/inbox?view=rescue', $map->allows('reports.supervisor.live') && $map->allows('tickets.view')], // the view itself is the inbox's (Batch 1)
            ['home', '/reports', true],
            ['dashboards', '/reports/dashboards', true],
            ['exports', '/reports/exports', true], // a scheduled file reaches people who may not make one themselves
            ['schedules', '/reports/schedules', $map->allows('reports.schedule')],
            ['organization', '/admin/organization', $map->allows('org.queues.manage')],
        ];
        $families = array_filter(ReportBook::families(), static fn (string $family): bool => $family !== 'platform' || $map->scopeFor('reports') === 'All');

        return [
            'entry' => $entry,
            'back' => $map->allows('tickets.view') ? ['href' => '/inbox', 'label' => $this->word('nav.back')] : null,
            'groups' => array_values(array_filter([
                ['key' => 'supervision', 'label' => $this->word('nav.supervision'), 'links' => array_values(array_map(
                    fn (array $link): array => ['key' => $link[0], 'href' => $link[1], 'label' => $this->word('nav.'.$link[0])],
                    array_filter($links, static fn (array $link): bool => $link[2]),
                ))],
                ['key' => 'families', 'label' => $this->word('nav.families'), 'links' => array_values(array_map(
                    fn (string $family): array => ['key' => $family, 'href' => '/reports/'.$family, 'label' => $this->word('family.'.$family.'.name')],
                    $families,
                ))],
                ['key' => 'saved', 'label' => $this->word('nav.saved'), 'links' => $this->saved($user)],
            ], static fn (array $group): bool => $group['links'] !== [])),
        ];
    }

    /** @return list<array{key: string, href: string, label: string}> the person's own dashboards, the last changed first */
    private function saved(User $user): array
    {
        $out = [];
        foreach (DB::table('report_dashboards')->where('owner_id', $user->identifier())->whereNull('deleted_at')->orderByDesc('updated_at')->limit(self::SAVED)->pluck('name', 'id') as $id => $name) {
            $out[] = ['key' => 'dashboard:'.$id, 'href' => '/reports/dashboards/'.$id, 'label' => is_string($name) ? $name : ''];
        }

        return $out;
    }

    private function word(string $key): string
    {
        $word = __('reports_pages.'.$key);

        return is_string($word) ? $word : $key;
    }
}
