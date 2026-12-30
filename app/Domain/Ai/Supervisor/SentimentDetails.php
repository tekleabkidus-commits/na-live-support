<?php

declare(strict_types=1);

namespace App\Domain\Ai\Supervisor;

use App\Domain\Tickets\Storage\TicketScope;
use App\Models\User;
use App\Support\Rbac\CapabilityMapProvider;
use Illuminate\Support\Facades\DB;

/**
 * Doc 15 SEC-05 — "supervisor-feed alerts elide out-of-scope object details": what a viewer may read about the
 * conversations that the sentiment alerts name. A conversation is in scope when one of its tickets is, as at the
 * thread door. Outside the scope only the department of the ticket is left, and not even that when it would tell a
 * person without the RG key that the ticket is with the RG team (Doc 08 BR-03).
 */
final class SentimentDetails
{
    public function __construct(
        private readonly TicketScope $tickets,
        private readonly CapabilityMapProvider $maps,
    ) {}

    /**
     * @param  list<string>  $conversationIds
     * @return array<string, array{visible: bool, holder: ?string, department: ?string}>
     */
    public function for(User $viewer, array $conversationIds): array
    {
        $map = $this->maps->mapFor($viewer);
        $all = $map->scopeFor('tickets') === 'All';

        // Newest ticket first: the first one that is seen here names the holder.
        $holders = [];
        foreach ($this->tickets->query($viewer)->whereIn('conversation_id', $conversationIds)->orderByDesc('created_at')->toBase()->get(['conversation_id', 'assignee_id']) as $ticket) {
            $holders[self::text($ticket->conversation_id) ?? ''] ??= [self::text($ticket->assignee_id)];
        }
        $names = DB::table('users')->whereIn('id', array_filter(array_column($holders, 0)))->pluck('name', 'id');

        $departments = [];
        $hidden = $all ? [] : array_values(array_diff($conversationIds, array_keys($holders)));
        if ($hidden !== []) {
            $rows = DB::table('tickets as t')->leftJoin('departments as d', 'd.id', '=', 't.department_id')
                ->whereIn('t.conversation_id', $hidden)->orderByDesc('t.created_at')
                ->get(['t.conversation_id', 'd.name', DB::raw('EXISTS (SELECT 1 FROM queues q WHERE q.department_id = d.id AND q.is_rg) AS is_rg')]);
            foreach ($rows as $row) {
                $departments[self::text($row->conversation_id) ?? ''] ??= [
                    $row->is_rg && ! $map->allows('customers.rg_flag.view') ? null : self::departmentName(self::text($row->name)),
                ];
            }
        }

        $out = [];
        foreach ($conversationIds as $id) {
            $holder = $holders[$id][0] ?? null;
            $out[$id] = [
                'visible' => $all || isset($holders[$id]),
                'holder' => $holder === null ? null : self::text($names->get($holder)),
                'department' => $departments[$id][0] ?? null,
            ];
        }

        return $out;
    }

    private static function departmentName(?string $json): ?string
    {
        $names = $json === null ? null : json_decode($json, true);
        $name = is_array($names) ? ($names[app()->getLocale()] ?? $names['en'] ?? null) : null;

        return self::text($name);
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
