<?php

declare(strict_types=1);

namespace App\Domain\Audit\Reading;

use App\Domain\Privacy\SubjectExport\Subject;
use App\Domain\Privacy\SubjectExport\SubjectCollector;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** What was done with the customer's data and when. Staff appear as a role: "an agent", "a supervisor". */
final class CollectHistory implements SubjectCollector
{
    /** The company's own roles have names that can point at a person; only the platform's own ones are read. */
    private const SUPERVISORS = ['Super Admin', 'Admin', 'Manager', 'Team Leader'];

    public function section(): string
    {
        return 'history';
    }

    public function file(): string
    {
        return 'history.json';
    }

    public function columns(): array
    {
        return ['at', 'action', 'by'];
    }

    public function rows(Subject $subject): iterable
    {
        /** @var array<string, string> $phrases */
        $phrases = (array) __('audit_actions');
        [$absence, $absent] = Absence::sql();
        /** @var literal-string $absence its parts are constants; what varies is bound */
        /** @var iterable<object{action_key: string, actor_type: string, supervisor: bool|null, at: string}> $rows */
        $rows = DB::table('audit_log AS a')->leftJoin('users AS u', 'u.id', '=', 'a.actor_id')->leftJoin('roles AS r', 'r.id', '=', 'u.role_id')
            ->where(static function (Builder $q) use ($subject): void {
                $q->where(static fn (Builder $w) => $w->where('a.entity', 'customer')->whereIn('a.entity_id', $subject->customers));
                foreach ($subject->customers as $id) {
                    $q->orWhereRaw('a.secondary_objects @> ?::jsonb', [json_encode([['type' => 'customer', 'id' => $id]], JSON_THROW_ON_ERROR)]);
                }
            })
            ->when(! $subject->rg, static fn (Builder $q) => $q->whereRaw($absence, $absent))
            ->orderBy('a.occurred_at')->orderBy('a.id')->select(['a.action_key', 'a.actor_type', DB::raw('(r.is_system AND r.name IN ('.implode(',', array_fill(0, count(self::SUPERVISORS), '?')).')) AS supervisor'), DB::raw('a.occurred_at::text AS at')])
            ->addBinding(self::SUPERVISORS, 'select')->cursor();
        foreach ($rows as $row) {
            yield ['at' => $row->at, 'action' => $phrases[$row->action_key] ?? $row->action_key, 'by' => $row->actor_type === 'staff' ? ($row->supervisor ? 'supervisor' : 'agent') : $row->actor_type];
        }
    }
}
