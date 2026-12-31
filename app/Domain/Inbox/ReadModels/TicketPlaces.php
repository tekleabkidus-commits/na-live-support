<?php

declare(strict_types=1);

namespace App\Domain\Inbox\ReadModels;

use App\Domain\Org\Directory\DepartmentDirectory;
use App\Domain\Tickets\Escalation\EscalationPath;
use App\Models\User;
use App\Support\Rbac\CapabilityMapProvider;
use Illuminate\Support\Facades\DB;

/**
 * Doc 06 §8's department / queue row, by name. The special queue is named only to people who may see
 * that flag (Doc 08 BR-03: absence, no trace); for everybody else the ticket has no queue here.
 */
final class TicketPlaces
{
    public function __construct(
        private readonly DepartmentDirectory $directory,
        private readonly CapabilityMapProvider $capabilities,
    ) {}

    /**
     * @param  list<object{id: string, department_id: string|null, queue_id: string|null, escalation: string|null}>  $tickets
     * @return array{departments: array<string, string>, tickets: array<string, array{department_name: string|null, queue_id: string|null, queue_name: string|null}>}
     */
    public function of(array $tickets, User $user): array
    {
        $seesFlag = $this->capabilities->mapFor($user)->allows('customers.rg_flag.view');
        /** @var array<string, object{id: string, name: string, department_id: string, is_rg: bool}> $queues */
        $queues = DB::table('queues')->whereIn('id', array_filter(array_column($tickets, 'queue_id')))
            ->when(! $seesFlag, static fn ($query) => $query->where('is_rg', false))
            ->get(['id', 'name', 'department_id', 'is_rg'])->keyBy('id')->all();

        $departmentIds = array_merge(array_filter(array_column($tickets, 'department_id')), array_column($queues, 'department_id'));
        foreach ($tickets as $ticket) {
            /** @var array{path?: string, target?: string|null} $escalation */
            $escalation = (array) json_decode((string) $ticket->escalation, true, 4);
            if (($escalation['path'] ?? null) === EscalationPath::DEPARTMENT && is_string($escalation['target'] ?? null)) {
                $departmentIds[] = $escalation['target'];
            }
        }
        $departments = $this->directory->names(array_values(array_unique($departmentIds)));

        $out = [];
        foreach ($tickets as $ticket) {
            $queue = $queues[$ticket->queue_id ?? ''] ?? null;
            $out[$ticket->id] = [
                // Routing places the queue and leaves the ticket's own department as it is (Doc 11 FR-08).
                'department_name' => $departments[$ticket->department_id ?? $queue->department_id ?? ''] ?? null,
                'queue_id' => $queue->id ?? null,
                'queue_name' => $queue->name ?? null,
            ];
        }

        return ['departments' => $departments, 'tickets' => $out];
    }
}
