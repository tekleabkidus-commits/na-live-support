<?php

declare(strict_types=1);

namespace App\Domain\Telegram\Direct;

use App\Domain\Ai\Chatbot\HandoffDecision;
use App\Domain\Conversations\Storage\MessageRepository;
use App\Domain\Customers\Blocking\CustomerSendGuard;
use App\Domain\Forms\SubmissionWriter;
use App\Domain\Tickets\Reopen\ReturningCustomer;
use App\Domain\Tickets\Tags\TicketTags;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Ticket;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * "I want to talk to a person" (Doc 05 FR-25), and a finished form that goes to one (Doc 12 FR-20).
 * It ends in ONE open ticket and ONE answer, with the AI on or off:
 *
 *   - a ticket is open already → nothing new is made (Doc 04 BR-05); the customer hears its number;
 *   - an ended ticket that Doc 06 takes up again → reopened, or its successor (ReturningCustomer);
 *   - otherwise Doc 09's handoff makes the ticket (FR-12: "customer requests a human (… or Doc 05
 *     /human)") and sends the handoff text.
 *
 * A form is new work: it does not reopen an old ticket, it makes its own or joins the open one.
 *
 * Safe to run twice (C-09): the answer has the key `handoff:{event}`, and it is written in the
 * transaction that makes or opens the ticket. The form is looked for on the ticket before it is
 * written.
 */
final class HandoffRequest
{
    public function __construct(
        private readonly HandoffDecision $handoffs,
        private readonly ReturningCustomer $returning,
        private readonly SubmissionWriter $submissions,
        private readonly TicketTags $tags,
        private readonly MessageRepository $messages,
        private readonly CustomerLanguage $languages,
        private readonly BotReply $reply,
        private readonly CustomerSendGuard $customers,
    ) {}

    public function carryOut(string $eventId, string $conversationId, ?string $messageId, ?string $checkpointId): void
    {
        $conversation = Conversation::query()->find($conversationId);
        if ($conversation === null || $conversation->isBlocked() || $this->customers->refuses($conversation->customer_id)) {
            return;
        }
        $messageId ??= $this->lastWord($conversation);
        if ($messageId === null) {
            return;
        }
        $form = $checkpointId === null ? null : $this->form($checkpointId, $conversation);

        if (! $this->messages->findByIdempotencyKey($conversation, 'handoff:'.$eventId) instanceof Message) {
            $this->toAPerson($conversation, $eventId, $messageId, $form);
        }
        if ($form !== null) {
            $this->attach($conversation->refresh(), $form);
        }
    }

    /** @param array{form_id: string, version_id: string, answers: array<string, mixed>, complete: bool, department_id: string|null, priority: string|null, tags: list<string>}|null $form */
    private function toAPerson(Conversation $conversation, string $eventId, string $messageId, ?array $form): void
    {
        $language = $this->languages->of($conversation);

        $answered = DB::transaction(function () use ($conversation, $eventId, $messageId, $form, $language): bool {
            $locked = Conversation::query()->whereKey($conversation->identifier())->lockForUpdate()->firstOrFail();
            $open = $locked->open_ticket_id === null ? null : Ticket::query()->find($locked->open_ticket_id);
            if ($open instanceof Ticket) {
                $this->reply->send($locked, $language, 'handoff:'.$eventId, 'with_person',
                    (string) __($form === null ? 'telegram.bot.with_person' : 'telegram.bot.form_added', ['number' => $open->number], $language));

                return true;
            }
            if ($form === null && $this->returning->takeUp($locked, $messageId, $eventId) instanceof Ticket) {
                $this->reply->send($locked, $language, 'handoff:'.$eventId, 'handoff', $this->handoffs->wording($locked, $language));

                return true;
            }

            return false;
        });
        if ($answered) {
            return;
        }

        // Outside a transaction of ours: the summary may ask the AI, and nobody may wait for that lock.
        $this->handoffs->handoff(
            $form !== null && $form['complete'] ? 'form_route' : 'customer_request',
            $eventId,
            $conversation->refresh(),
            $messageId,
            $language,
            ['intent' => 'other', 'confidence' => 1.0, 'sentiment' => 0, 'urgency' => 1],
            formData: $form === null ? null : array_intersect_key($form, ['form_id' => 1, 'version_id' => 1, 'answers' => 1, 'complete' => 1]),
            departmentId: $form['department_id'] ?? null,
            priority: $form['priority'] ?? null,
        );
    }

    /** @param array{form_id: string, version_id: string, answers: array<string, mixed>, complete: bool, department_id: string|null, priority: string|null, tags: list<string>} $form */
    private function attach(Conversation $conversation, array $form): void
    {
        $ticket = $conversation->open_ticket_id === null ? null : Ticket::query()->find($conversation->open_ticket_id);
        if (! $ticket instanceof Ticket || $this->isAttached($ticket, $form)) {
            return;
        }
        DB::transaction(function () use ($ticket, $form): void {
            try {
                $this->submissions->record($ticket->identifier(), $form['version_id'], $form['answers'], 'telegram', $form['complete']);
            } catch (DomainException) {
                // "missing_required": the answers are kept as they are, and say so.
                $this->submissions->record($ticket->identifier(), $form['version_id'], $form['answers'], 'telegram', complete: false);
            }
            if ($form['tags'] !== []) {
                $this->tags->addBySystem($ticket, $form['tags'], 'form:'.$form['form_id']);
            }
        });
    }

    /** @param array{version_id: string, answers: array<string, mixed>, ...} $form */
    private function isAttached(Ticket $ticket, array $form): bool
    {
        return DB::selectOne(
            <<<'SQL'
                SELECT 1 FROM tickets t
                 WHERE t.id = ? AND t.form_data->>'version_id' = ? AND t.form_data->'answers' = ?::jsonb
                   AND (EXISTS (SELECT 1 FROM outbox o WHERE o.name = 'form.submitted' AND o.payload->>'ticket_id' = t.id::text AND o.payload->>'version_id' = t.form_data->>'version_id')
                     OR EXISTS (SELECT 1 FROM events e WHERE e.name = 'form.submitted' AND e.payload->>'ticket_id' = t.id::text AND e.payload->>'version_id' = t.form_data->>'version_id'))
                SQL,
            [$ticket->identifier(), $form['version_id'], json_encode((object) $form['answers'], JSON_THROW_ON_ERROR)],
        ) !== null;
    }

    /** @return array{form_id: string, version_id: string, answers: array<string, mixed>, complete: bool, department_id: string|null, priority: string|null, tags: list<string>}|null */
    private function form(string $checkpointId, Conversation $conversation): ?array
    {
        /** @var object{form_id: string, version_id: string, answers: string, outcome: string|null, entity_bindings: string|null, schema: string}|null $row */
        $row = DB::table('form_flow_checkpoints as c')->join('forms as f', 'f.id', '=', 'c.form_id')->join('form_versions as v', 'v.id', '=', 'c.version_id')
            ->where('c.id', $checkpointId)->where('c.conversation_id', $conversation->identifier())
            ->first(['c.form_id', 'c.version_id', 'c.answers', 'c.outcome', 'f.entity_bindings', 'v.schema']);
        if ($row === null) {
            return null;
        }
        /** @var array<string, mixed> $answers */
        $answers = json_decode($row->answers, true, 16, JSON_THROW_ON_ERROR);
        $complete = $row->outcome === 'completed';
        if ($answers === [] && ! $complete) {
            return null; // asked for a person before the first answer: there is nothing to attach
        }
        $bindings = json_decode((string) $row->entity_bindings, true);
        $bindings = is_array($bindings) ? $bindings : [];
        $schema = json_decode($row->schema, true);
        $completion = is_array($schema) && is_array($schema['completion'] ?? null) ? $schema['completion'] : [];
        $departmentId = $bindings['department_id'] ?? null;
        $priority = $completion['priority'] ?? $bindings['priority'] ?? null;
        $tags = [];
        foreach ($complete ? [$completion['route_tag'] ?? null, ...(is_array($completion['tags'] ?? null) ? $completion['tags'] : [])] : [] as $tag) {
            if (is_string($tag) && $tag !== '' && ! in_array($tag, $tags, true)) {
                $tags[] = $tag;
            }
        }

        return [
            'form_id' => $row->form_id,
            'version_id' => $row->version_id,
            'answers' => $answers,
            'complete' => $complete,
            'department_id' => is_string($departmentId) && DB::table('departments')->where('id', $departmentId)->whereNull('deleted_at')->where('is_active', true)->exists() ? $departmentId : null,
            'priority' => in_array($priority, ['low', 'normal', 'high', 'urgent'], true) ? $priority : null,
            'tags' => $tags,
        ];
    }

    private function lastWord(Conversation $conversation): ?string
    {
        $id = DB::table('messages')->where('conversation_id', $conversation->identifier())->where('direction', 'in')->where('author_type', 'customer')
            ->orderByDesc('created_at')->orderByDesc('id')->value('id');

        return is_string($id) ? $id : null;
    }
}
