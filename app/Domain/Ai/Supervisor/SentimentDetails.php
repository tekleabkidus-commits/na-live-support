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
 * thread door; when its newest ticket is not, the holder is not named. Outside the scope only the department of the ticket is left, and not even that when it would tell a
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
     * @return array<string, array{visible: bool, holder: ?string, holder_hidden: bool, department: ?string}>
     */
    public function for(User $viewer, array $conversationIds): array
    {
        $map = $this->maps->mapFor($viewer);
        $all = $map->scopeFor('tickets') === 'All';

        // The newest ticket speaks for the conversation: it names the holder, or the department when nothing is in scope.
        $newest = $seen = [];
        $rows = DB::table('tickets as t')->leftJoin('departments as d', 'd.id', '=', 't.department_id')->leftJoin('users as u', 'u.id', '=', 't.assignee_id')
            ->whereIn('t.conversation_id', $conversationIds)->orderByDesc('t.created_at')->orderByDesc('t.id')
            ->get(['t.id', 't.conversation_id', 'u.name as holder', 'd.name as department', DB::raw('EXISTS (SELECT 1 FROM queues q WHERE q.department_id = d.id AND q.is_rg) AS is_rg')]);
        $inScope = $all ? [] : array_flip($this->tickets->query($viewer)->whereIn('conversation_id', $conversationIds)->toBase()->pluck('id')->map(self::text(...))->filter()->all());
        foreach ($rows as $row) {
            $conversation = self::text($row->conversation_id) ?? '';
            $visible = $all || isset($inScope[self::text($row->id) ?? '']);
            $newest[$conversation] ??= ['visible' => $visible, 'row' => $row];
            $seen[$conversation] = $visible || ($seen[$conversation] ?? false);
        }

        $out = [];
        foreach ($conversationIds as $id) {
            $ticket = $newest[$id] ?? null;
            $visible = $all || ($seen[$id] ?? false);
            $nameless = $ticket === null || $visible || ($ticket['row']->is_rg && ! $map->allows('customers.rg_flag.view'));
            $out[$id] = [
                'visible' => $visible,
                'holder' => $ticket !== null && $ticket['visible'] ? self::text($ticket['row']->holder) : null,
                'holder_hidden' => $visible && $ticket !== null && ! $ticket['visible'],
                'department' => $nameless ? null : self::departmentName(self::text($ticket['row']->department)),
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
