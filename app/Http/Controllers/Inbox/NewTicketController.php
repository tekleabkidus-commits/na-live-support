<?php

declare(strict_types=1);

namespace App\Http\Controllers\Inbox;

use App\Domain\Conversations\Storage\OpenTicketExists;
use App\Domain\Customers\Access\ScopedCustomer;
use App\Domain\Customers\Profile\CustomerNames;
use App\Domain\Inbox\ReadModels\ListProjector;
use App\Domain\Org\Directory\DepartmentDirectory;
use App\Domain\Tickets\Creation\CreateByHand;
use App\Domain\Tickets\Creation\SequenceContention;
use App\Domain\Tickets\Storage\TicketScope;
use App\Domain\Tickets\Transfer\TransferTicket;
use App\Domain\Tickets\Transitions\TransitionRefused;
use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Problem\ErrorCode;
use App\Support\Problem\ProblemDetails;
use App\Support\Rbac\CapabilityMapProvider;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * "+ New ticket" (Doc 07 FR-03) — Doc 06 FR-12: from a conversation, never without one. The platform
 * does not write first to a customer (Doc 05 BR-02), so a person who has never written has no
 * conversation and gets no ticket here; the page says so.
 *
 * Which conversations a person may take: one that holds a ticket of their scope, as everywhere in the
 * inbox; one with no ticket at all only for scope All (the ruling for a customer without a ticket).
 * Anything else answers as if it did not exist (C-10).
 */
final class NewTicketController extends Controller
{
    /** The newest conversations of one customer; one customer has one per channel, rarely more (Doc 04). */
    private const CONVERSATIONS_MAX = 20;

    public function __construct(
        private readonly TicketScope $scope,
        private readonly CapabilityMapProvider $capabilities,
        private readonly CustomerNames $names,
    ) {}

    /** The places this person may choose. No department in the list: routing decides. */
    public function options(Request $request, DepartmentDirectory $directory, TransferTicket $transfers): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return new JsonResponse([
            'departments' => array_values(array_filter(
                $directory->live(),
                static fn (array $department): bool => $transfers->seesDepartment($user, $department['id']),
            )),
        ]);
    }

    /** The conversations a ticket can be made in: of one customer, or one conversation the page has open. */
    public function conversations(Request $request, ScopedCustomer $customers): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $conversationId = $request->query('conversation_id');
        if (is_string($conversationId)) {
            $conversation = $this->conversationFor($user, $conversationId);

            return $conversation === null ? $this->notFound() : $this->answer([$conversation], $user, $conversation->customer_id);
        }

        $customerId = $request->query('customer_id');
        if (! is_string($customerId) || ! Str::isUuid($customerId) || ! $customers->visible($user, $customerId)) {
            return $this->notFound();
        }
        /** @var list<Conversation> $rows */
        $rows = Conversation::query()->where('customer_id', $customerId)
            ->orderByRaw('last_customer_message_at DESC NULLS LAST')->orderByDesc('id')->limit(self::CONVERSATIONS_MAX)->get()->all();

        return $this->answer(array_values(array_filter($rows, fn (Conversation $row): bool => $this->mayUse($user, $row->identifier()))), $user, $customerId);
    }

    /** One press, one ticket: the key makes a second press answer with the first one's ticket. */
    public function store(Request $request, CreateByHand $creator, ListProjector $projector): JsonResponse
    {
        try {
            /** @var array{conversation_id: string, key: string, subject?: ?string, priority?: ?string, department_id?: ?string, queue_id?: ?string, tags?: ?list<string>, note?: ?string} $input */
            $input = $request->validate(PlaceFields::rules(departmentRequired: false) + [
                'conversation_id' => ['required', 'uuid'],
                'key' => ['required', 'uuid'],
                'subject' => ['sometimes', 'nullable', 'string', 'max:120'],
                'priority' => ['sometimes', 'nullable', 'in:low,normal,high,urgent'],
                'tags' => ['sometimes', 'nullable', 'array', 'max:20'],
                'tags.*' => ['string'],
                'note' => ['sometimes', 'nullable', 'string', 'max:4000'],
            ]);
        } catch (ValidationException $e) {
            /** @var array<string, list<string>> $errors */
            $errors = $e->errors();

            return ProblemDetails::response(ErrorCode::ValidationFailed, 422, (string) __(ErrorCode::ValidationFailed->titleI18nKey()), errors: $errors);
        }

        /** @var User $user */
        $user = $request->user();
        $conversation = $this->conversationFor($user, $input['conversation_id']);
        if ($conversation === null) {
            return $this->notFound();
        }

        try {
            $ticket = $creator->create($user, $conversation, $input, $input['key']);
        } catch (OpenTicketExists) {
            return ProblemDetails::response(
                ErrorCode::OpenTicketExists, 409, (string) __(ErrorCode::OpenTicketExists->titleI18nKey()),
                extra: ['open_ticket' => $this->openTicket($conversation->refresh(), $user)],
            );
        } catch (SequenceContention) {
            // Doc 06 FS-03: nothing was made; the number counter is busy for a moment.
            return ProblemDetails::response(ErrorCode::RateLimited, 429, (string) __(ErrorCode::RateLimited->titleI18nKey()))->header('Retry-After', '1');
        } catch (TransitionRefused $refused) {
            return ProblemDetails::response(ErrorCode::ValidationFailed, 422, (string) __(ErrorCode::ValidationFailed->titleI18nKey()), extra: ['refusal_code' => $refused->refusalCode]);
        } catch (InvalidArgumentException $e) {
            return ProblemDetails::response(ErrorCode::ValidationFailed, 422, $e->getMessage());
        }

        if ($ticket->conversation_id !== $conversation->identifier()) {
            return ProblemDetails::response(ErrorCode::IdempotencyKeyReused, 422, (string) __(ErrorCode::IdempotencyKeyReused->titleI18nKey()));
        }
        if (! $ticket->wasRecentlyCreated) {
            $request->attributes->set('audit.noop', true); // A-37: the first press wrote the entry
        }
        $projector->recomputeTicket($ticket->identifier());

        return new JsonResponse([
            'ticket_id' => $ticket->identifier(),
            'number' => $ticket->getAttribute('number'),
            'conversation_id' => $ticket->conversation_id,
            'replayed' => ! $ticket->wasRecentlyCreated,
            // Who sees only their own tickets does not see this one until it is theirs: the page says where it went.
            'visible' => $this->scope->visible($user, $ticket->identifier()),
        ], $ticket->wasRecentlyCreated ? 201 : 200);
    }

    private function conversationFor(User $user, string $conversationId): ?Conversation
    {
        $conversation = Str::isUuid($conversationId) ? Conversation::query()->find($conversationId) : null;

        return $conversation !== null && $this->mayUse($user, $conversationId) ? $conversation : null;
    }

    private function mayUse(User $user, string $conversationId): bool
    {
        return $this->scope->query($user)->where('conversation_id', $conversationId)->exists()
            || ($this->capabilities->mapFor($user)->scopeFor('tickets') === 'All'
                && ! Ticket::query()->where('conversation_id', $conversationId)->exists());
    }

    /** @param  list<Conversation>  $conversations */
    private function answer(array $conversations, User $user, ?string $customerId): JsonResponse
    {
        return new JsonResponse([
            'customer' => ['id' => $customerId, 'name' => $this->names->of($customerId)],
            'conversations' => array_map(fn (Conversation $conversation): array => [
                'id' => $conversation->identifier(),
                'channel' => $this->channelName((string) $conversation->channel),
                'last_customer_message_at' => $conversation->last_customer_message_at?->toIso8601String(),
                'open_ticket' => $this->openTicket($conversation, $user),
            ], $conversations),
        ]);
    }

    /**
     * FR-12: blocked by the open one, with a way to it — for a person who may open it. Another person
     * hears only that there is one.
     *
     * @return array{id: string|null, number: int|string|null, subject: string|null}|null
     */
    private function openTicket(Conversation $conversation, User $user): ?array
    {
        $openId = $conversation->open_ticket_id;
        if (! is_string($openId)) {
            return null;
        }
        /** @var object{number: int|string, subject: string|null}|null $row */
        $row = $this->scope->query($user)->whereKey($openId)->toBase()->first(['number', 'subject']);

        return ['id' => $row === null ? null : $openId, 'number' => $row->number ?? null, 'subject' => $row->subject ?? null];
    }

    /** The channel by the name the catalogue has for it, else its own. */
    private function channelName(string $channel): string
    {
        return Lang::has('perm_module.'.$channel) ? (string) __('perm_module.'.$channel) : $channel;
    }

    private function notFound(): JsonResponse
    {
        Log::info('inbox new-ticket 404-pattern served', ['metric' => 'security.cross_tenant_probe']);

        return ProblemDetails::response(ErrorCode::ResourceNotFound, 404, 'not found', extra: ['search_instead' => '/inbox']);
    }
}
