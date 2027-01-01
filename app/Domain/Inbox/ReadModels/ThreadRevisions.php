<?php

declare(strict_types=1);

namespace App\Domain\Inbox\ReadModels;

use App\Domain\Conversations\Revisions\RevisionRules;
use App\Models\Conversation;
use App\Models\User;
use App\Support\Rbac\CapabilityMapProvider;
use Illuminate\Support\Facades\DB;

/**
 * What a page of messages says about changes (B12-S02, Doc 04 FR-21, FR-22, BR-03): the actions this person has
 * on a sent reply, how many versions an edited message has, and who took a deleted one back.
 *
 * Never an earlier text. The number of versions goes only to a person who may open them; everybody else sees
 * the word "edited" and nothing to open.
 */
final class ThreadRevisions
{
    public function __construct(
        private readonly RevisionRules $rules,
        private readonly CapabilityMapProvider $verdicts,
    ) {}

    /**
     * @param  list<object>  $rows  the page's rows: id, direction, author_type, edited_at, deleted_at
     * @return array<string, array<string, mixed>>
     */
    public function of(Conversation $conversation, User $viewer, array $rows): array
    {
        $replies = [];
        $changed = [];
        foreach ($rows as $row) {
            /** @var object{id: string, direction: string, author_type: string, edited_at: string|null, deleted_at: string|null} $row */
            if ($row->direction === 'out' && $row->author_type === 'agent' && $row->deleted_at === null) {
                $replies[] = $row->id;
            }
            if ($row->edited_at !== null || $row->deleted_at !== null) {
                $changed[] = $row->id;
            }
        }

        $out = [];
        foreach ($this->rules->of($conversation, $viewer, $replies) as $id => $rule) {
            $out[$id]['revision'] = $rule;
        }
        if ($changed === []) {
            return $out;
        }

        $mayRead = $this->verdicts->verdictFor($viewer, 'conversations.history.full')->allowed;
        /** @var list<object{message_id: string, edits: int, taken_back: bool, by_name: string|null}> $marks */
        $marks = DB::table('message_revisions as r')
            ->leftJoin('users as u', 'u.id', '=', 'r.actor_id')
            ->whereIn('r.message_id', $changed)
            ->groupBy('r.message_id')
            ->selectRaw("r.message_id, count(*) FILTER (WHERE r.revision_kind = 'edit')::int AS edits,
                bool_or(r.revision_kind = 'delete' AND r.source = 'staff') AS taken_back,
                max(u.name) FILTER (WHERE r.revision_kind = 'delete' AND r.source = 'staff') AS by_name")
            ->get()->all();

        foreach ($marks as $mark) {
            $out[$mark->message_id]['versions'] = $mayRead && $mark->edits > 0 ? $mark->edits + 1 : null;
            $out[$mark->message_id]['deleted_by'] = $mark->taken_back ? 'staff' : 'customer';
            $out[$mark->message_id]['deleted_by_name'] = $mark->by_name;
        }

        return $out;
    }
}
