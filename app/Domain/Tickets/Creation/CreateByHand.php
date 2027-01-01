<?php

declare(strict_types=1);

namespace App\Domain\Tickets\Creation;

use App\Domain\Conversations\Notes\NotesWriter;
use App\Domain\Tickets\Guards\Move;
use App\Domain\Tickets\Guards\TicketNotActionable;
use App\Domain\Tickets\Placement\PlaceInQueue;
use App\Domain\Tickets\Tags\TicketTags;
use App\Domain\Tickets\Transfer\TransferTicket;
use App\Domain\Tickets\Transitions\TransitionRefused;
use App\Models\Conversation;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Database\OwnRow;
use App\Support\Rbac\CapabilityMapProvider;
use Illuminate\Support\Facades\DB;

/**
 * Doc 06 FR-12, the agent's own door over CreateTicket (FR-13: one creation path): the ticket, its
 * place and its first note are one act, so a refusal leaves nothing behind.
 *
 * What a person may SET is what they may set on a ticket that exists: the priority, the tags and the
 * note each keep their own permission, and a department must be one their scope reaches (SEC-01). Who
 * sees only their own tickets chooses no department: routing does.
 */
final class CreateByHand
{
    public function __construct(
        private readonly CreateTicket $tickets,
        private readonly PlaceInQueue $placement,
        private readonly TransferTicket $transfers,
        private readonly TicketTags $tags,
        private readonly NotesWriter $notes,
        private readonly CapabilityMapProvider $capabilities,
    ) {}

    /**
     * @param  array{subject?: ?string, priority?: ?string, department_id?: ?string, queue_id?: ?string, tags?: ?list<string>, note?: ?string}  $input
     * @param  string  $key  one key is one ticket: a second press finds the first one's
     *
     * @throws \App\Domain\Conversations\Storage\OpenTicketExists FR-10
     * @throws SequenceContention FS-03
     * @throws TransitionRefused a field or a place that is not this person's to choose
     * @throws \InvalidArgumentException a tag that is none (FR-19)
     */
    public function create(User $actor, Conversation $conversation, array $input, string $key): Ticket
    {
        $subject = trim($input['subject'] ?? '');
        $note = trim($input['note'] ?? '');
        $priority = $input['priority'] ?? 'normal';
        $tags = $input['tags'] ?? [];
        $tags = $tags === [] ? [] : $this->tags->normalise($tags);
        $departmentId = $input['department_id'] ?? null;
        $queueId = $input['queue_id'] ?? null;

        $this->assertMaySet($actor, ['tickets.priority.change' => $priority !== 'normal', 'tickets.tags.manage' => $tags !== [], 'tickets.note' => $note !== '']);
        $this->assertPlace($actor, $departmentId, $queueId);

        return DB::transaction(function () use ($actor, $conversation, $key, $subject, $note, $priority, $tags, $departmentId, $queueId): Ticket {
            $ticket = $this->tickets->create(new NewTicket(
                conversation: $conversation,
                source: TicketSource::Agent,
                actor: $actor,
                subject: $subject === '' ? null : $subject,   // FR-03: an empty one is written later
                priority: $priority,
                departmentId: $departmentId,
                tags: $tags,
                idempotencyKey: 'staff:'.$actor->identifier().':'.$key,
            ));
            if (! $ticket->wasRecentlyCreated) {
                return $ticket;
            }

            if ($queueId !== null) {
                try {
                    $this->placement->place($ticket, $queueId, $actor, 'created', Move::StaffTransfer);
                } catch (TicketNotActionable) {
                    // N-11: this ticket's queue is not a person's choice. Routing places it.
                }
            }
            if ($note !== '') {
                $this->notes->addNote($conversation, $actor, $note);
            }

            return $ticket;
        });
    }

    /** @param  array<string, bool>  $used  permission => the person has set that field */
    private function assertMaySet(User $actor, array $used): void
    {
        $map = $this->capabilities->mapFor($actor);
        foreach (array_keys(array_filter($used)) as $permission) {
            if (! $map->allows($permission)) {
                throw new TransitionRefused('field_not_permitted', $permission.' is required for a field of this ticket (Doc 03).');
            }
        }
    }

    private function assertPlace(User $actor, ?string $departmentId, ?string $queueId): void
    {
        if ($departmentId === null) {
            if ($queueId !== null) {
                throw new TransitionRefused('queue_not_found', 'a queue is chosen inside its department');
            }

            return;
        }
        if (! OwnRow::exists('departments', $departmentId)) {
            throw new TransitionRefused('department_not_found', 'unknown department');
        }
        if (! $this->transfers->seesDepartment($actor, $departmentId)) {
            throw new TransitionRefused('target_out_of_scope', 'the department is outside your scope (SEC-01).');
        }
        if ($queueId !== null && (! OwnRow::exists('queues', $queueId) || DB::table('queues')->where('id', $queueId)->value('department_id') !== $departmentId)) {
            throw new TransitionRefused('queue_not_found', 'unknown queue');
        }
    }
}
