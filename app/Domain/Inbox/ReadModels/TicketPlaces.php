<?php

declare(strict_types=1);

namespace App\Domain\Inbox\ReadModels;

use App\Domain\Org\Directory\DepartmentDirectory;
use App\Domain\Tickets\Escalation\EscalationPath;
use App\Domain\Tickets\Placement\PlaceVisibility;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Doc 06 §8's department / queue row, by name. A place that PlaceVisibility does not let this person
 * know is not there (Doc 08 BR-03: absence, no trace).
 */
final class TicketPlaces
{
    public function __construct(
        private readonly DepartmentDirectory $directory,
        private readonly PlaceVisibility $visibility,
    ) {}

    /**
     * @param  list<object{id: string, department_id: string|null, queue_id: string|null, escalation: string|null}>  $tickets
     * @return array{departments: array<string, string>, tickets: array<string, array{department_id: string|null, department_name: string|null, queue_id: string|null, queue_name: string|null}>}
     */
    public function of(array $tickets, User $user): array
    {
        /** @var array<string, object{id: string, name: string, department_id: string, is_rg: bool}> $queues */
        $queues = DB::table('queues')->whereIn('id', array_filter(array_column($tickets, 'queue_id')))
            ->get(['id', 'name', 'department_id', 'is_rg'])->keyBy('id')->all();

        $departmentIds = array_merge(array_filter(array_column($tickets, 'department_id')), array_column($queues, 'department_id'));
        foreach ($tickets as $ticket) {
            /** @var array{path?: string, target?: string|null} $escalation */
            $escalation = (array) json_decode((string) $ticket->escalation, true, 4);
            if (($escalation['path'] ?? null) === EscalationPath::DEPARTMENT && is_string($escalation['target'] ?? null)) {
                $departmentIds[] = $escalation['target'];
            }
        }
        $departmentIds = array_values(array_unique($departmentIds));
        $hidden = array_values(array_filter($departmentIds, fn (string $id): bool => ! $this->visibility->mayNameDepartment($user, $id)));
        $departments = $this->directory->names(array_values(array_diff($departmentIds, $hidden)));

        $out = [];
        foreach ($tickets as $ticket) {
            $queue = $queues[$ticket->queue_id ?? ''] ?? null;
            // A move that keeps the assignee leaves the old department's queue on the ticket: it waits in none.
            $left = $queue !== null && ! $queue->is_rg && $ticket->department_id !== null && $ticket->department_id !== $queue->department_id;
            if ($left || in_array($queue?->department_id, $hidden, true)) {
                $queue = null;
            }
            $out[$ticket->id] = [
                'department_id' => in_array($ticket->department_id, $hidden, true) ? null : $ticket->department_id,
                // A ticket that lies in a queue without a department of its own: it is the queue's.
                'department_name' => $departments[$ticket->department_id ?? $queue->department_id ?? ''] ?? null,
                'queue_id' => $queue->id ?? null,
                'queue_name' => $queue->name ?? null,
            ];
        }

        return ['departments' => $departments, 'tickets' => $out];
    }
}
