<?php

declare(strict_types=1);

namespace App\Http\Controllers\Inbox;

use App\Domain\Conversations\Drafts\DraftStore;
use App\Domain\Conversations\Files\FileGone;
use App\Domain\Conversations\Files\ReplyFiles;
use App\Domain\Conversations\Notes\NotesWriter;
use App\Domain\Conversations\Outbound\BodyTooLong;
use App\Domain\Conversations\Outbound\ComposeOutbound;
use App\Domain\Conversations\Outbound\DeliveryState;
use App\Domain\Conversations\Outbound\MessageNotFailed;
use App\Domain\Conversations\Outbound\RetryOutbound;
use App\Domain\Conversations\Storage\MessageRepository;
use App\Domain\Conversations\Storage\OpenTicketExists;
use App\Domain\Inbox\ReadModels\ListProjector;
use App\Domain\Inbox\ReadModels\ListReadModel;
use App\Domain\Macros\BundledActions;
use App\Domain\Macros\MacroGuard;
use App\Domain\Macros\PaletteReader;
use App\Domain\Tickets\Transitions\TicketStatus;
use App\Domain\Tickets\Transitions\TicketTransitionService;
use App\Domain\Tickets\Transitions\TransitionContext;
use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Problem\ErrorCode;
use App\Support\Problem\ProblemDetails;
use App\Support\Rbac\Scopes\ScopeSets;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The composer's doors (S07 step 11).
 *
 * MODE SAFETY IS STRUCTURAL (FR-17/BR-02, N-04/N-09 posture): REPLY and
 * NOTE are SEPARATE ROUTES to SEPARATE SERVICES — ComposeOutbound REFUSES
 * kind=note in its own body (Doc 04 SEC-07), and NotesWriter has no
 * adapter path AT ALL. A confused client cannot turn a note into a send:
 * there is no parameter on the note door that reaches an adapter, and the
 * reply door cannot carry a note. Sabotage #14 tries to route a note
 * toward the adapter path and the Doc 04 AC-04 integration proof goes red.
 *
 * FR-21 (the split button): reply THEN transition, atomically-IN-ORDER —
 * the reply STAYS SENT when the transition is refused; the refusal comes
 * back as transition_rejected with the reply id so the client renders the
 * rollback message + B12-A01 AC-05's one-tap retry (the /transition door).
 *
 * Doc 06 EC-08 (the closing row's prompt): replying on a RESOLVED ticket
 * requires confirm_reopen — without it the door answers 409
 * reopen_confirmation_required (the dialog's shape); with it the ticket
 * reopens through the SOLE writer FIRST, then the reply sends.
 *
 * A REPEATED SEND (Doc 07 FR-29, Doc 04 T-03; owner rulings 2026-12-29). The page
 * sends again under the SAME key when it never got the answer. The message did
 * arrive, so the repeat is answered with it — 201, `replayed: true` — and NOTHING
 * else happens: no reopen question, no reopen, no second status change, no claim.
 * Only the draft of this very text is cleared, as the first answer would have (a
 * newer text keeps its draft). `transition` then tells the truth about the ticket NOW; when it
 * is not in the status the first attempt asked for, the page shows its strip with
 * the retry button and the agent decides. A key belongs to ONE exact text by ONE
 * author: any other use is refused (422 idempotency_key_reused), nothing sent.
 */
final class ComposerController extends Controller
{
    public function __construct(
        private readonly ScopeSets $scopes,
        private readonly ComposeOutbound $compose,
        private readonly RetryOutbound $retryOutbound,
        private readonly MessageRepository $messages,
        private readonly NotesWriter $notes,
        private readonly DraftStore $drafts,
        private readonly TicketTransitionService $transitions,
        private readonly ListProjector $projector,
        private readonly \App\Domain\Tickets\Assignment\AssignTicket $assign,
        // COUNTERSIGNED CORE EDIT (S09 step 10 packet): Doc 09's send-time seam —
        // FR-15's original-in-metadata + FR-16's verdict ride the agent's send.
        private readonly \App\Domain\Ai\Copilot\CopilotSendMeta $copilot,
        private readonly \App\Domain\Tickets\Storage\TicketScope $ticketScope,
        private readonly PaletteReader $palette,
        private readonly BundledActions $bundled,
        private readonly ReplyFiles $replyFiles,
    ) {}

    public function reply(Request $request, string $conversationId): JsonResponse
    {
        /** @var array{body?: string|null, files?: list<string>, idempotency_key?: string, queued_by?: string, stale_draft?: string|null, supersedes?: string|list<string>, then?: string, ticket_id?: string|null, confirm_reopen?: bool, ai_artifact_id?: string, macros?: list<string>}|JsonResponse $input */
        $input = $this->validInput($request, [
            'body' => ['required_without:files', 'nullable', 'string', 'max:16384'],
            // Doc 07 FR-18: files this person has uploaded in this chat (ReplyFilesController), in their order.
            'files' => ['sometimes', 'list', 'min:1', 'max:'.ReplyFiles::MOST],
            'files.*' => ['uuid', 'distinct'],
            'idempotency_key' => ['sometimes', 'string', 'max:64'],
            // Who put this send into the browser's waiting list — a user id, only ever
            // COMPARED with the signed-in person, by RefuseForeignQueuedSend in front of
            // this door (routes/web.php). Never a tenant (N-02).
            'queued_by' => ['sometimes', 'string', 'max:64'],
            // The draft this page had saved when it was an EARLIER state of this text (null:
            // none). With it the door clears only that draft or the sent text itself.
            'stale_draft' => ['sometimes', 'nullable', 'string', 'max:16384'],
            // The keys of the texts this one replaces, when the page never learned
            // whether they arrived (answered in `superseded`). One key, or a short list.
            ...self::supersedesRules(),
            'then' => ['sometimes', 'string', 'in:resolve,pending_customer'],
            // ADR 0045: the ticket `then` is about (several can be live in one chat).
            'ticket_id' => ['sometimes', 'nullable', 'uuid'],
            'confirm_reopen' => ['sometimes', 'boolean'],
            // Doc 09 FR-15/FR-16 (countersigned packet): the Copilot artifact this body came from.
            'ai_artifact_id' => ['sometimes', 'uuid'],
            // Doc 12 FR-14: the macros in this text whose extra steps go with the send.
            'macros' => ['sometimes', 'array', 'max:10'],
            'macros.*' => ['uuid'],
        ]);
        if ($input instanceof JsonResponse) {
            return $input;
        }

        /** @var User $user */
        $user = $request->user();
        $conversation = $this->resolveScoped($user, $conversationId);
        if ($conversation === null) {
            return $this->notFound();
        }

        $body = $input['body'] ?? '';
        $files = $input['files'] ?? [];
        $key = $input['idempotency_key'] ?? null;
        $then = $input['then'] ?? null;
        $about = $input['ticket_id'] ?? null;
        $supersedes = self::keys($input['supersedes'] ?? null);

        // FR-29: a key the server already knows is answered BEFORE anything can
        // refuse or change — the message is in the thread whatever happened since.
        $known = $key === null ? null : $this->messages->findByIdempotencyKey($conversation, $key);
        if ($known !== null) {
            return $this->replayedReply($conversation, $user, $known, $body, $files, $then, $about, $supersedes, $input['stale_draft'] ?? null, $input['macros'] ?? []);
        }

        // Doc 12 BR-04, asked before anything changes: a reply with an open placeholder must not reopen
        // the ticket and then stay unsent. ComposeOutbound refuses it as well.
        $blank = MacroGuard::unresolvedIn($body);
        if ($blank !== []) {
            return ProblemDetails::response(ErrorCode::BlankVariable, 422, (string) __(ErrorCode::BlankVariable->titleI18nKey()), extra: ['unresolved' => $blank]);
        }

        // Doc 16 FR-12: the module of this chat is off, so nothing new is taken for it. The text stays
        // with the person who wrote it; the same words go when the module is on again.
        $module = app(\App\Domain\Modules\ModuleGate::class)->offModuleOf($conversation->channel);
        if ($module !== null) {
            return app(\App\Domain\Modules\ModuleOffAnswer::class)->problem($module);
        }

        // ADR 0045: the ticket on the page, else the newest live one — inside the person's scope. A
        // ticket outside it is not claimed, not opened again and not named (C-10).
        $ticket = $this->ticketFor($user, $conversationId, $about);
        if ($ticket === null && $about !== null && $then === null) {
            $this->countNotFound(); // with `then`, ticketNotFound() below counts it
        }

        // Doc 06 EC-08: a reply on a RESOLVED ticket prompts; confirmed →
        // the resolved→open door (the sole writer) BEFORE the send.
        // Only when no ticket of the chat is live: another one holds the chat's one place
        // (Doc 06 FR-10), and the reply is sent without a question.
        if ($ticket !== null && $ticket->getAttribute('status') === 'resolved' && ! $this->hasLiveTicket($conversationId)) {
            // The first attempt of THIS send may have landed, and resolved the
            // ticket, between the lookup above and the ticket read: look once more
            // before asking a question about (or reopening for) the agent's own reply.
            $known = $key === null ? null : $this->messages->findByIdempotencyKey($conversation, $key);
            if ($known !== null) {
                return $this->replayedReply($conversation, $user, $known, $body, $files, $then, $about, $supersedes, $input['stale_draft'] ?? null, $input['macros'] ?? []);
            }
            if (($input['confirm_reopen'] ?? false) !== true) {
                return ProblemDetails::response(ErrorCode::ReopenConfirmationRequired, 409, 'the ticket is resolved — confirm to reopen and send');
            }
            if (! $this->replyFiles->allThere($conversation, $user, $files)) {
                return $this->fileGone(); // asked before the ticket is opened for a reply that could not go
            }
            try {
                $this->transitions->transition($ticket, TicketStatus::Open, TransitionContext::staff($user, 'reply on resolved (Doc 06 EC-08)'));
            } catch (OpenTicketExists) {
                // Another ticket of the chat came alive in this moment: as above, the reply is sent as it is.
            } catch (\App\Domain\Tickets\Transitions\TransitionNotPermitted|\App\Domain\Tickets\Transitions\IllegalTransition|DomainException|\LogicException $e) {
                return ProblemDetails::response(ErrorCode::TransitionRejected, 422, $e->getMessage());
            }
            $this->projector->recomputeTicket($ticket->identifier());
        }

        // Doc 09 FR-15 (countersigned packet): a translate artifact carries its
        // ORIGINAL into the message's channel_meta at compose time — one write,
        // same row; FR-16's send-time verdict rides the same call. Doc 09 owns
        // the mapping: an unknown / foreign / non-insertable artifact, or a
        // caller without ai.copilot.insert_draft, yields [] and the reply
        // proceeds exactly as without the parameter.
        $channelMeta = isset($input['ai_artifact_id'])
            ? $this->copilot->channelMetaForSend($user, $input['ai_artifact_id'], $conversation->identifier(), $body)
            : [];

        try {
            $composed = $this->compose->composeOnce($conversation, 'agent', $user->identifier(), 'text', $body, $key, $channelMeta, $files);
        } catch (BodyTooLong) {
            return $this->tooLong();
        } catch (FileGone) {
            return $this->fileGone();
        } catch (DomainException $e) {
            return ProblemDetails::response(ErrorCode::ConversationBlocked, 422, $e->getMessage());
        }
        $message = $composed->message;

        // Two requests with one key at the same moment: this one waited for the
        // other and found its row. It is a repeat like any other.
        if (! $composed->created) {
            return $this->replayedReply($conversation, $user, $message, $body, $files, $then, $about, $supersedes, $input['stale_draft'] ?? null, $input['macros'] ?? []);
        }

        // FR-22: a successful send clears the sender's draft (tombstone). A page that
        // says what its draft was (`stale_draft`, null for "the sent text itself") keeps
        // a draft the agent wrote AFTER pressing send.
        if ($body === '') {
            // Files without a text: the draft is not theirs to clear.
        } elseif (array_key_exists('stale_draft', $input)) {
            $this->drafts->clearSent($user, $conversation, $body, $input['stale_draft']);
            if ($key !== null) {
                $this->drafts->cutSent($user, $conversation, $body, $key);
            }
        } else {
            $this->drafts->clearOnSend($user, $conversation);
        }

        // Doc 09 FR-16 (countersigned packet): the verdict against the message
        // that actually went out — after the row exists, never before.
        if (isset($input['ai_artifact_id'])) {
            $this->copilot->recordSent($user, $input['ai_artifact_id'], $message->identifier());
        }

        // Doc 06 FR-05/BR-03 (ruling (c), step 14): the first staff public
        // reply IS a claim — through the owning service's own door, honoring
        // tickets.implicit_claim; a lost race or a scope refusal leaves the
        // reply standing and only the claim declined (the service's
        // contract). The claim's ticket.assigned event + audit ride the
        // service's write path, same as every other assignment.
        $implicitClaim = false;
        // ADR 0045: a ticket that is not live is not claimed.
        if ($ticket !== null && TicketStatus::from($ticket->refresh()->status)->isOpenFamily()) {
            $implicitClaim = $this->assign->implicitClaimOnReply($ticket, $user);
            if ($implicitClaim) {
                $this->projector->recomputeTicket($ticket->identifier());
            }
        }

        $macroActions = $this->macroActions($user, $conversationId, $about, $input['macros'] ?? [], $then !== null);

        // FR-21: the transition half, IN ORDER, after the send — a refusal
        // leaves the reply SENT and reports for the one-tap retry.
        $transition = null;
        if ($then !== null) {
            $to = $then === 'resolve' ? TicketStatus::Resolved : TicketStatus::PendingCustomer;
            $ticket = $this->ticketFor($user, $conversationId, $about);
            try {
                if ($ticket === null) {
                    $transition = $this->ticketNotFound($to);
                } else {
                    $this->transitions->transition($ticket->refresh(), $to, TransitionContext::staff($user, 'send-and-set-status (FR-21)'));
                    $this->projector->recomputeTicket($ticket->identifier());
                    $transition = ['ok' => true, 'to' => $to->value];
                }
            } catch (\App\Domain\Tickets\Transitions\TransitionNotPermitted|\App\Domain\Tickets\Transitions\IllegalTransition|DomainException|\LogicException $e) {
                $transition = ['ok' => false, 'to' => $to->value, 'code' => 'transition_rejected', 'detail' => $e->getMessage()];
            }
        }

        return new JsonResponse([
            'message_id' => $message->identifier(),
            'delivery_state' => $message->getAttribute('delivery_state'),
            'transition' => $transition,
            'macro_actions' => $macroActions,
            // BR-01: the claim that rode this reply is visible, not implied.
            'implicit_claim' => $implicitClaim,
            'replayed' => false,
            'superseded' => $this->superseded($conversation, $user, $supersedes, false),
        ], 201);
    }

    /**
     * Doc 12 FR-14 / EC-09: what the macros in this reply do beside their words — after the reply, on the
     * ticket the page shows, each through its own door as this person. What was not done is said. With
     * "Send and resolve" the person has named the status themselves: the macro's own is left out.
     *
     * @param  list<string>  $macroIds
     * @return list<array{label: string, outcome: string}>
     */
    private function macroActions(User $user, string $conversationId, ?string $about, array $macroIds, bool $statusNamed): array
    {
        $actions = $this->macroSteps($user, $macroIds, $statusNamed);
        if ($actions === []) {
            return [];
        }
        $ticket = $this->ticketFor($user, $conversationId, $about);
        $results = $ticket === null ? [] : $this->bundled->applyOnSend($ticket, $actions, $user);
        if ($ticket !== null) {
            $this->projector->recomputeTicket($ticket->identifier());
        }

        return array_map(static fn (array $action, int $i): array => [
            'label' => BundledActions::label($action),
            'outcome' => match ($results[$i]['notice_key'] ?? ($ticket === null ? 'workflow.macros.bundled_failed' : null)) {
                null => 'applied',
                'workflow.macros.bundled_skipped' => 'not_permitted',
                default => 'failed',
            },
        ], $actions, array_keys($actions));
    }

    /**
     * @param  list<string>  $macroIds
     * @return list<array{type: string, value: mixed}>
     */
    private function macroSteps(User $user, array $macroIds, bool $statusNamed): array
    {
        $actions = $macroIds === [] ? [] : $this->palette->actionsOf($user, $macroIds);

        return $statusNamed
            ? array_values(array_filter($actions, static fn (array $action): bool => $action['type'] !== 'set_status'))
            : $actions;
    }

    /**
     * The answer to a send whose key the server already knows (FR-29): the stored
     * message. No message, event or status change is written; only the draft of this
     * very text is cleared. Refused when the key was used by another author or for
     * another text or other files — "sent" would be a lie about what the page holds.
     *
     * @param  list<string>  $files
     * @param  list<string>  $supersedes
     * @param  list<string>  $macroIds
     */
    private function replayedReply(Conversation $conversation, User $user, \App\Models\Message $known, string $body, array $files, ?string $then, ?string $about, array $supersedes, ?string $staleDraft = null, array $macroIds = []): JsonResponse
    {
        if ($known->getAttribute('author_id') !== $user->identifier() || ! $this->compose->carriesText($conversation, $known, $body, $files)) {
            return ProblemDetails::response(ErrorCode::IdempotencyKeyReused, 422, (string) __(ErrorCode::IdempotencyKeyReused->titleI18nKey()));
        }
        // "Sent" must be true: if the first attempt wrote the row but never reached the
        // lane (the answer then was a server error), the row goes onto its lane now.
        $this->compose->pushAgain($conversation, $known);
        // And the draft of THIS text goes, as the first answer would have cleared it (the
        // page may have saved the text again when that answer was lost). A newer text
        // the agent is writing is another text and keeps its draft.
        $key = $known->getAttribute('client_idempotency_key');
        if ($body !== '') {
            $this->drafts->clearSent($user, $conversation, $body, $staleDraft);
        }
        if ($body !== '' && is_string($key)) {
            $this->drafts->cutSent($user, $conversation, $body, $key);
        }

        return new JsonResponse([
            'message_id' => $known->identifier(),
            'delivery_state' => $known->getAttribute('delivery_state'),
            'transition' => $this->transitionTruth($user, $conversation->identifier(), $then, $about),
            // The first attempt did these, or did not: nobody knows here, and nothing is done twice.
            'macro_actions' => array_map(
                static fn (array $action): array => ['label' => BundledActions::label($action), 'outcome' => 'check'],
                $this->macroSteps($user, $macroIds, $then !== null),
            ),
            'implicit_claim' => false,
            'replayed' => true,
            'superseded' => $this->superseded($conversation, $user, $supersedes, false),
        ], 201);
    }

    /**
     * The two send doors answer invalid input as a problem the page can READ (C-04,
     * 422 validation_failed). Laravel's own answer outside `api/*` is a redirect; a
     * waiting send would take that for "no clear answer" and try again for ten minutes.
     *
     * @param  array<string, list<mixed>>  $rules
     * @return array<string, mixed>|JsonResponse
     */
    private function validInput(Request $request, array $rules): array|JsonResponse
    {
        try {
            /** @var array<string, mixed> $input */
            $input = $request->validate($rules);

            return $input;
        } catch (ValidationException $e) {
            /** @var array<string, list<string>> $errors */
            $errors = $e->errors();

            return ProblemDetails::response(
                ErrorCode::ValidationFailed,
                422,
                (string) __(ErrorCode::ValidationFailed->titleI18nKey()),
                errors: $errors,
            );
        }
    }

    /**
     * Did the EARLIER text arrive? The page asks when the agent changed a text whose
     * first send was never answered: the changed text is a new message, and the agent
     * must be told when the customer (or the note list) now holds both. Only a message
     * of the same door, in this conversation, by the signed-in person counts.
     *
     * The page names every key it never got a clear answer for (the newest last);
     * the answer is the newest one that arrived, or "none arrived".
     *
     * @param  list<string>  $keys
     * @return array{key: string, arrived: bool, waiting: bool, message_id: string|null}|null
     */
    private function superseded(Conversation $conversation, User $user, array $keys, bool $note): ?array
    {
        if ($keys === []) {
            return null;
        }

        $waiting = null;
        foreach (array_reverse($keys) as $key) {
            $earlier = $note
                ? $this->messages->findNoteByIdempotencyKey($conversation, $key)
                : $this->messages->findByIdempotencyKey($conversation, $key);
            if ($earlier === null || $earlier->getAttribute('author_id') !== $user->identifier()) {
                continue;
            }
            // A note is saved, and that is all there is to it. A reply "arrived" only
            // once it has left for the customer.
            $raw = $earlier->getAttribute('delivery_state');
            $state = $note ? DeliveryState::Sent : (is_string($raw) ? DeliveryState::tryFrom($raw) : null);
            if ($state === DeliveryState::Sent || $state === DeliveryState::Delivered) {
                return ['key' => $key, 'arrived' => true, 'waiting' => false, 'message_id' => $earlier->identifier()];
            }
            if ($waiting === null && in_array($state, [DeliveryState::Queued, DeliveryState::Sending, DeliveryState::FailedRetryable], true)) {
                $waiting = ['key' => $key, 'message' => $earlier];
            }
            // Failed for good, or cancelled: the customer does not get it. Nothing to say.
        }

        if ($waiting !== null) {
            // Still on its way — and if its lane push was lost, it goes onto its lane again.
            $this->compose->pushAgain($conversation, $waiting['message']);

            return ['key' => $waiting['key'], 'arrived' => false, 'waiting' => true, 'message_id' => $waiting['message']->identifier()];
        }

        return ['key' => $keys[count($keys) - 1], 'arrived' => false, 'waiting' => false, 'message_id' => null];
    }

    /**
     * `supersedes`: one key, or a short list of keys (the newest last).
     *
     * @return array<string, list<mixed>>
     */
    private static function supersedesRules(): array
    {
        return [
            'supersedes' => ['sometimes', static function (string $attribute, mixed $value, \Closure $fail): void {
                $fits = is_string($value)
                    ? strlen($value) <= 64
                    : is_array($value) && array_is_list($value) && count($value) <= 8;
                if (! $fits) {
                    $fail((string) __('validation.max.array', ['attribute' => $attribute, 'max' => 8]));
                }
            }],
            'supersedes.*' => ['string', 'max:64'],
        ];
    }

    /**
     * `supersedes` as the page sends it — one key or a short list — as a list.
     *
     * @return list<string>
     */
    private static function keys(mixed $supersedes): array
    {
        return array_values(array_filter(
            is_array($supersedes) ? $supersedes : [$supersedes],
            static fn (mixed $key): bool => is_string($key) && $key !== '',
        ));
    }

    private function fileGone(): JsonResponse
    {
        return ProblemDetails::response(ErrorCode::FileGone, 422, (string) __(ErrorCode::FileGone->titleI18nKey()));
    }

    /** The text, or one part of it, is longer than one message may be (bytes): C-04, 422. */
    private function tooLong(): JsonResponse
    {
        return ProblemDetails::response(
            ErrorCode::ValidationFailed,
            422,
            (string) __(ErrorCode::ValidationFailed->titleI18nKey()),
            errors: ['body' => [(string) __('validation.max.string', ['attribute' => 'body', 'max' => MessageRepository::MAX_BODY_BYTES])]],
        );
    }

    /**
     * What a repeated send reports about its status half: the truth about the
     * ticket NOW. Nothing is run — the first attempt ran it, or a colleague or the
     * customer has moved the ticket since, and overriding that is the agent's call
     * (the strip's retry button), never the server's.
     *
     * @return array{ok: bool, to: string, code?: string, detail?: string, current?: string}|null
     */
    private function transitionTruth(User $user, string $conversationId, ?string $then, ?string $about): ?array
    {
        if ($then === null) {
            return null;
        }

        $to = $then === 'resolve' ? TicketStatus::Resolved : TicketStatus::PendingCustomer;
        $ticket = $this->ticketFor($user, $conversationId, $about);
        if ($ticket === null) {
            return $this->ticketNotFound($to);
        }
        $current = $ticket->status()->value;
        $reached = $then === 'resolve'
            ? in_array($current, [TicketStatus::Resolved->value, TicketStatus::Closed->value], true)
            : $current === TicketStatus::PendingCustomer->value;

        if ($reached) {
            return ['ok' => true, 'to' => $to->value];
        }

        return [
            'ok' => false,
            'to' => $to->value,
            'code' => ErrorCode::TransitionNotApplied->value,
            'detail' => (string) __('inbox.composer.transition_not_applied', ['state' => (string) __('tickets.status.'.$current)]),
            'current' => $current,
        ];
    }

    /**
     * C-10 inside "send and set status": the reply is sent, its ticket cannot be found.
     *
     * @return array{ok: bool, to: string, code: string, detail: string}
     */
    private function ticketNotFound(TicketStatus $to): array
    {
        $this->countNotFound();

        return ['ok' => false, 'to' => $to->value, 'code' => 'transition_rejected', 'detail' => (string) __(ErrorCode::ResourceNotFound->titleI18nKey())];
    }

    /**
     * Doc 04 FR-13's manual retry: a failed reply goes back into the queue, as the same
     * message. `tickets.reply` — it is a send. A split text resumes at its failed part.
     */
    public function retry(Request $request, string $conversationId, string $messageId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $conversation = $this->resolveScoped($user, $conversationId);
        $message = $conversation === null ? null : $this->messages->findById($messageId);
        if ($conversation === null || $message === null || $message->conversation_id !== $conversationId) {
            return $this->notFound();
        }

        try {
            $message = $this->retryOutbound->retry($conversation, $message, $user);
        } catch (MessageNotFailed) {
            return ProblemDetails::response(ErrorCode::MessageNotFailed, 409, (string) __('messaging.retry.not_failed'));
        } catch (DomainException $e) {
            return ProblemDetails::response(ErrorCode::ConversationBlocked, 422, $e->getMessage());
        }

        return new JsonResponse(['message_id' => $message->identifier(), 'delivery_state' => $message->delivery_state], 202);
    }

    /**
     * The NOTE door — no adapter path exists beyond it (N-04, structural).
     *
     * A note is a send too (Doc 07 FR-29, owner ruling 2026-12-29): with a key, a
     * repeated note is answered with the first one and writes nothing — the declared
     * audit action has nothing to record, which is the documented no-op (A-37).
     */
    public function note(Request $request, string $conversationId): JsonResponse
    {
        /** @var array{body: string, idempotency_key?: string, queued_by?: string, stale_draft?: string|null, supersedes?: string|list<string>}|JsonResponse $input */
        $input = $this->validInput($request, [
            'body' => ['required', 'string', 'max:16384'],
            'idempotency_key' => ['sometimes', 'string', 'max:64'],
            'queued_by' => ['sometimes', 'string', 'max:64'],
            // The draft this page had saved when it was an EARLIER state of this text (null:
            // none). With it the door clears only that draft or the sent text itself.
            'stale_draft' => ['sometimes', 'nullable', 'string', 'max:16384'],
            ...self::supersedesRules(),
        ]);
        if ($input instanceof JsonResponse) {
            return $input;
        }

        /** @var User $user */
        $user = $request->user();
        $conversation = $this->resolveScoped($user, $conversationId);
        if ($conversation === null) {
            return $this->notFound();
        }

        if (strlen($input['body']) > MessageRepository::MAX_BODY_BYTES) {
            return $this->tooLong(); // a note is one row: its bytes are the table's limit
        }

        $key = $input['idempotency_key'] ?? null;
        $superseded = fn (): ?array => $this->superseded($conversation, $user, self::keys($input['supersedes'] ?? null), true);

        if ($key === null) {
            $note = $this->notes->addNote($conversation, $user, $input['body']);
            $this->drafts->clearSent($user, $conversation, $input['body']);

            return new JsonResponse(['message_id' => $note->identifier(), 'replayed' => false, 'superseded' => $superseded()], 201);
        }

        $result = $this->notes->addNoteOnce($conversation, $user, $input['body'], $key);
        if ($result->created) {
            // N-04/BR-02: the same text, or the beginning of it, does not stay behind as a
            // customer-reply draft. Nothing else is cleared here, whatever the page names
            // (`stale_draft` is still accepted from older pages and waiting rows, and ignored):
            // a reply the agent had begun keeps its draft when a note is added.
            $this->drafts->clearSent($user, $conversation, $input['body']);

            return new JsonResponse(['message_id' => $result->note->identifier(), 'replayed' => false, 'superseded' => $superseded()], 201);
        }

        // The key is known. It answers only its own author and its own text.
        $known = $result->note;
        $sameText = $known->getAttribute('edited_at') !== null || $known->getAttribute('deleted_at') !== null || $known->body === $input['body'];
        if ($known->getAttribute('author_id') !== $user->identifier() || ! $sameText) {
            return ProblemDetails::response(ErrorCode::IdempotencyKeyReused, 422, (string) __(ErrorCode::IdempotencyKeyReused->titleI18nKey()));
        }

        $request->attributes->set('audit.noop', true); // A-37: nothing written, nothing to audit

        return new JsonResponse(['message_id' => $known->identifier(), 'replayed' => true, 'superseded' => $superseded()], 201);
    }

    /**
     * FR-22 drafts, the READ half — DraftStore's own restore contract ("the
     * row simply persists"); the composer hydrates from here on thread open.
     * EC-12's executed form (a draft SURVIVING a merge, B12-A01 AC-08)
     * surfaced that nothing ever called it.
     */
    public function draftShow(Request $request, string $conversationId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $conversation = $this->resolveScoped($user, $conversationId);
        if ($conversation === null) {
            return $this->notFound();
        }

        $draft = $this->drafts->for($user, $conversation);
        $updatedAt = $draft?->getAttribute('updated_at');

        return new JsonResponse([
            'body' => $draft?->getAttribute('body'),
            // The reply on its way that this text begins with, if there is one.
            'reply_key' => $draft?->reply_key,
            // Whose it is: an old tab of another person on the same browser does not show it.
            'user_id' => $user->identifier(),
            'updated_at' => $updatedAt instanceof \DateTimeInterface
                ? CarbonImmutable::instance($updatedAt)->toIso8601String()
                : null,
        ]);
    }

    /** FR-22 drafts: LWW with the Doc 04 EC-06 conflict signal. */
    public function draft(Request $request, string $conversationId): JsonResponse
    {
        /** @var array{body: string|null, expected_updated_at?: string|null, queued_by?: string, unless_sent?: string, stale_draft?: string|null, sent_text?: string, only_clear?: bool, writer?: string, writer_seq?: int|string} $input */
        $input = $request->validate([
            'body' => ['present', 'nullable', 'string', 'max:16384'],
            'expected_updated_at' => ['sometimes', 'nullable', 'string', 'max:64'],
            // Who wrote it: compared, like a waiting send's, by RefuseForeignQueuedSend in front.
            'queued_by' => ['sometimes', 'string', 'max:64'],
            // The key of the reply this text is on its way as (a page that closes mid-send).
            'unless_sent' => ['sometimes', 'string', 'max:64'],
            // The state this page saved before (a letter typed after the send and taken back).
            'stale_draft' => ['sometimes', 'nullable', 'string', 'max:16384'],
            // The text goes on below that reply: these are the reply's own words, at its beginning.
            'sent_text' => ['sometimes', 'string', 'max:16384'],
            // The page only takes a sent text away: nothing is stored, whatever is known of it.
            'only_clear' => ['sometimes', 'boolean'],
            // Which page saves, and its how-manieth save this is: a later one is not undone.
            'writer' => ['required_with:writer_seq', 'string', 'max:64'],
            'writer_seq' => ['required_with:writer', 'integer', 'min:1'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $conversation = $this->resolveScoped($user, $conversationId);
        if ($conversation === null) {
            return $this->notFound();
        }

        $writer = $input['writer'] ?? null;
        $seq = isset($input['writer_seq']) ? (int) $input['writer_seq'] : null;
        $expectedRaw = $input['expected_updated_at'] ?? null;
        $expected = is_string($expectedRaw) ? CarbonImmutable::parse($expectedRaw) : null;

        $replyKey = $input['unless_sent'] ?? null;
        if ($replyKey === null) {
            return new JsonResponse($this->drafts->save($user, $conversation, $input['body'], $expected, $writer, $seq));
        }

        // FR-20: the text of a reply that HAS been sent is not a draft. One at a time with
        // that reply (Doc 04 T-03's lock): a draft stored just before the reply lands is
        // cleared by the reply itself; one that comes after it is not stored.
        return new JsonResponse(DB::transaction(function () use ($user, $conversation, $input, $expected, $replyKey, $writer, $seq): array {
            $this->messages->lockIdempotencyKey($conversation, $replyKey);
            // (Or the internal note that the text has become: N-04.)
            $sent = $this->messages->findByIdempotencyKey($conversation, $replyKey)
                ?? $this->messages->findNoteByIdempotencyKey($conversation, $replyKey);
            $sentText = $input['sent_text'] ?? null;
            if ($sent !== null && $sent->author_id === $user->identifier()) {
                if ($sentText !== null && $sentText !== $input['body']) {
                    // The next text, below that reply. (Not on a new line: it is all the next text.)
                    $next = DraftStore::below((string) $input['body'], $sentText) ?? $input['body'];

                    return $this->drafts->save($user, $conversation, $next, $expected, $writer, $seq);
                }
                // What the row still holds of it goes too; another text stays (another tab's).
                $this->drafts->clearSent($user, $conversation, (string) $input['body'], $input['stale_draft'] ?? null);

                return ['draft' => $this->drafts->for($user, $conversation), 'conflict' => false, 'sent' => true];
            }

            if (($input['only_clear'] ?? false) === true) {
                return ['draft' => $this->drafts->for($user, $conversation), 'conflict' => false];
            }

            return $this->drafts->save($user, $conversation, $input['body'], $expected, $writer, $seq, $sentText === null ? null : $replyKey);
        }));
    }

    /**
     * B12-A01 AC-05's one-tap retry: the TRANSITION alone, through the sole
     * writer — the reply already sent and stays sent.
     */
    public function transition(Request $request, string $conversationId): JsonResponse
    {
        /** @var array{to: string, ticket_id?: string|null, pending_reason?: string} $input */
        $input = $request->validate([
            'to' => ['required', 'string', 'in:resolve,pending_customer,pending_internal,open'],
            // ADR 0045: which ticket of the chat. Not named: the newest live one.
            'ticket_id' => ['sometimes', 'nullable', 'uuid'],
            // Doc 06 FR-01's enum, ridden on the transition (§4.2); the
            // service asserts the reason↔state pairing, the DB CHECK backs it.
            'pending_reason' => ['sometimes', 'string', 'in:awaiting_customer,awaiting_internal:department,awaiting_internal:named_user,awaiting_internal:external'],
        ]);

        /** @var User $user */
        $user = $request->user();
        if ($this->resolveScoped($user, $conversationId) === null) {
            return $this->notFound();
        }
        $ticket = $this->ticketFor($user, $conversationId, $input['ticket_id'] ?? null);
        if ($ticket === null) {
            return $this->notFound();
        }

        $to = match ($input['to']) {
            'resolve' => TicketStatus::Resolved,
            'pending_customer' => TicketStatus::PendingCustomer,
            'pending_internal' => TicketStatus::PendingInternal,
            default => TicketStatus::Open,
        };

        // The closed→open edge demands a REAL written reason (the matrix's
        // own rule) plus the reopen window check — both live behind the
        // dedicated reopen door (TicketOperationsController::reopen, over
        // ReopenTicket::reopenByStaff). Refusing here fixes the defect the
        // step-14 sweep found: this door used to satisfy the mandatory-reason
        // check with its own hardcoded origin string.
        if ($to === TicketStatus::Open && $ticket->getAttribute('status') === 'closed') {
            return ProblemDetails::response(
                ErrorCode::TransitionRejected,
                422,
                'reopening a closed ticket needs a written reason — use the reopen door (FR-08).',
                extra: ['refusal_code' => 'reopen_reason_required'],
            );
        }

        try {
            $context = TransitionContext::staff($user, 'composer transition (FR-21 retry)')
                ->withPendingReason($input['pending_reason'] ?? null);
            $result = $this->transitions->transition($ticket, $to, $context);
            $this->projector->recomputeTicket($ticket->identifier());
        } catch (OpenTicketExists) {
            // The chat has a newer open one (Doc 06 FR-10): the answer of the other doors (TicketOperationsController).
            return ProblemDetails::response(ErrorCode::TransitionRejected, 422, (string) __('tickets.fail.'.OpenTicketExists::CODE), extra: ['refusal_code' => OpenTicketExists::CODE]);
        } catch (\App\Domain\Tickets\Transitions\TransitionNotPermitted|\App\Domain\Tickets\Transitions\IllegalTransition|DomainException|\LogicException $e) {
            return ProblemDetails::response(ErrorCode::TransitionRejected, 422, $e->getMessage());
        }

        // D8 (EC-07's surface): two agents agreeing is not a conflict — the
        // noop is a SUCCESS the client may say quietly. A-37: the CAUSAL
        // noop declaration — set here and only here, tied to the OWNING
        // service's own noop return, so the audit verifier skips exactly
        // the documented no-write path and nothing else.
        if (! $result->changed) {
            $request->attributes->set('audit.noop', true);
        }

        return new JsonResponse(['ok' => true, 'to' => $to->value, 'noop' => ! $result->changed]);
    }

    /**
     * The ticket a status change is about: the one the page named, else the chat's newest live
     * one — in both cases only a ticket inside the person's scope. Null = not found (C-10).
     * Asked of the tickets themselves, as the panel is: the list row of a new ticket comes later.
     */
    private function ticketFor(User $user, string $conversationId, ?string $ticketId): ?Ticket
    {
        $inScope = $this->ticketScope->query($user);

        return $this->liveFirst($ticketId === null ? $inScope : $inScope->whereKey($ticketId), $conversationId);
    }

    /** Asked of ALL tickets of the chat; the answer never leaves this door. */
    private function hasLiveTicket(string $conversationId): bool
    {
        return Ticket::query()->where('conversation_id', $conversationId)
            ->whereIn('status', array_column(TicketStatus::openFamily(), 'value'))->exists();
    }

    /** @param \Illuminate\Database\Eloquent\Builder<Ticket> $tickets */
    private function liveFirst(\Illuminate\Database\Eloquent\Builder $tickets, string $conversationId): ?Ticket
    {
        return $tickets
            ->where('conversation_id', $conversationId)
            ->orderByRaw("CASE WHEN status IN ('new','open','pending_customer','pending_internal','escalated') THEN 0 WHEN status = 'resolved' THEN 1 ELSE 2 END")
            ->orderByDesc('created_at')
            ->first();
    }

    private function resolveScoped(User $user, string $conversationId): ?Conversation
    {
        $conversation = Conversation::query()->find($conversationId);
        if ($conversation === null) {
            return null;
        }
        $query = \App\Models\TicketListItem::query()->where('conversation_id', $conversationId);
        $this->scopes->apply($query, 'tickets', $user, ListReadModel::columns());

        return $query->exists() ? $conversation : null;
    }

    private function notFound(): JsonResponse
    {
        $this->countNotFound();

        return ProblemDetails::response(ErrorCode::ResourceNotFound, 404, 'not found', extra: ['search_instead' => '/inbox']);
    }

    private function countNotFound(): void
    {
        \Illuminate\Support\Facades\Log::info('inbox composer 404-pattern served', ['metric' => 'security.cross_tenant_probe']);
    }
}
