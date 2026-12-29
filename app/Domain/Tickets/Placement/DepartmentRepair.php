<?php

declare(strict_types=1);

namespace App\Domain\Tickets\Placement;

use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The one-time repair for tickets placed before PlaceInQueue filled the department (ruling of
 * 2026-12-29, extending A-49): the same rule, applied to the bound tenant's old tickets.
 *
 * It writes tickets.department_id where it is EMPTY and nothing else: no status, no queue, no
 * updated_at, and no event — these tickets did not move, so nothing may route them again or tell
 * a customer. Left alone and counted: the gambling-help queue (queues.is_rg, Doc 08 BR-03), a
 * queue or department that was deleted, and tickets that are in no queue.
 */
final class DepartmentRepair
{
    public const CHUNK = 200;

    public function __construct(private readonly AuditLogger $audit) {}

    /** @return array{filled: int, customer_ids: list<string>} this chunk; filled 0 = nothing left to fill */
    public function fillChunk(): array
    {
        return DB::transaction(function (): array {
            /** @var list<string> $ids */
            $ids = $this->fillable()->orderBy('t.id')->limit(self::CHUNK)->pluck('t.id')->all();
            if ($ids === []) {
                return ['filled' => 0, 'customer_ids' => []];
            }

            // IS NULL again, in the statement itself: a transfer that ran meanwhile wins.
            $marks = implode(',', array_fill(0, count($ids), '?'));
            /** @var list<object{id: string, customer_id: string|null}> $filled */
            $filled = DB::select(
                "UPDATE tickets SET department_id = q.department_id FROM queues q
                  WHERE q.id = tickets.queue_id AND NOT q.is_rg AND tickets.department_id IS NULL AND tickets.id IN ({$marks})
              RETURNING tickets.id, tickets.customer_id",
                $ids,
            );
            if ($filled !== []) {
                $this->audit->record('ticket.department_repaired', 'ticket', null, AuditActor::System, [
                    'filled' => count($filled), 'ticket_ids' => array_column($filled, 'id'),
                ]);
            }

            return ['filled' => count($filled), 'customer_ids' => array_values(array_unique(array_filter(array_column($filled, 'customer_id'))))];
        });
    }

    /** @return array{gambling_help: int, deleted_queue: int, no_queue: int} tickets that keep an empty department */
    public function leftAlone(): array
    {
        $empty = fn (): Builder => DB::table('tickets as t')->leftJoin('queues as q', 'q.id', '=', 't.queue_id')
            ->leftJoin('departments as d', 'd.id', '=', 'q.department_id')->whereNull('t.department_id');

        return [
            'gambling_help' => $empty()->where('q.is_rg', true)->count(),
            'deleted_queue' => $empty()->where('q.is_rg', false)
                ->where(fn (Builder $w) => $w->whereNotNull('q.deleted_at')->orWhereNotNull('d.deleted_at'))->count(),
            'no_queue' => $empty()->whereNull('t.queue_id')->count(),
        ];
    }

    private function fillable(): Builder
    {
        return DB::table('tickets as t')->join('queues as q', 'q.id', '=', 't.queue_id')
            ->join('departments as d', 'd.id', '=', 'q.department_id')
            ->whereNull('t.department_id')->where('q.is_rg', false)
            ->whereNull('q.deleted_at')->whereNull('d.deleted_at');
    }
}
