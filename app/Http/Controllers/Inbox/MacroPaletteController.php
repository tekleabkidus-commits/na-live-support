<?php

declare(strict_types=1);

namespace App\Http\Controllers\Inbox;

use App\Domain\Inbox\ReadModels\ListReadModel;
use App\Domain\Macros\PaletteReader;
use App\Domain\Tickets\Storage\TicketScope;
use App\Http\Controllers\Controller;
use App\Models\TicketListItem;
use App\Models\User;
use App\Support\Problem\ErrorCode;
use App\Support\Problem\ProblemDetails;
use App\Support\Rbac\CapabilityMapProvider;
use App\Support\Rbac\Scopes\ScopeSets;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * The ready answers in the reply box (Doc 07 FR-19, Doc 12 FR-16, frame B12-S03). It hands words to the
 * box and counts the use. NOTHING HERE SENDS: the send stays the agent's own press at the composer's
 * door, which refuses a placeholder nobody filled in (Doc 12 BR-04).
 *
 * `tickets.reply`: the palette is a part of answering. The two macros.* keys are about WRITING macros.
 */
final class MacroPaletteController extends Controller
{
    public function __construct(
        private readonly PaletteReader $palette,
        private readonly ScopeSets $scopes,
        private readonly TicketScope $tickets,
        private readonly CapabilityMapProvider $capabilities,
    ) {}

    public function index(Request $request, string $conversationId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $this->mayRead($user, $conversationId)) {
            return $this->notFound();
        }
        $query = $request->query('q');
        $mayWrite = $this->capabilities->mapFor($user)->allows('macros.personal.manage');

        return new JsonResponse($this->palette->offer($user, is_string($query) ? mb_substr($query, 0, 100) : '') + [
            // Where a macro is written: only for a person who may open that page.
            'manage_href' => $mayWrite ? route('workflow.macros', absolute: false) : null,
        ]);
    }

    public function show(Request $request, string $conversationId, string $macroId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $card = $this->mayRead($user, $conversationId)
            ? $this->palette->card($user, $macroId, $this->ticketOf($user, $conversationId, $request->query('ticket_id')))
            : null;

        return $card === null ? $this->notFound() : new JsonResponse($card);
    }

    /** The words once more, resolved now, and the use counted — once for one insertion. */
    public function insert(Request $request, string $conversationId, string $macroId): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $this->mayRead($user, $conversationId)) {
            return $this->notFound();
        }
        $insertion = $request->input('insertion_id');
        if (! is_string($insertion) || ! Str::isUuid($insertion)) {
            return ProblemDetails::response(ErrorCode::ValidationFailed, 422, (string) __(ErrorCode::ValidationFailed->titleI18nKey()));
        }
        $ticketId = $this->ticketOf($user, $conversationId, $request->input('ticket_id'));
        $card = $this->palette->card($user, $macroId, $ticketId);
        if ($card === null) {
            return $this->notFound();
        }
        $this->palette->recordUse($macroId, $ticketId, $insertion);

        return new JsonResponse($card);
    }

    /** The ticket on the page, when it is one of this chat and in the person's scope; else no ticket value is filled in. */
    private function ticketOf(User $user, string $conversationId, mixed $ticketId): ?string
    {
        if (! is_string($ticketId) || ! Str::isUuid($ticketId)) {
            return null;
        }

        return $this->tickets->query($user)->whereKey($ticketId)->where('conversation_id', $conversationId)->exists() ? $ticketId : null;
    }

    private function mayRead(User $user, string $conversationId): bool
    {
        if (! Str::isUuid($conversationId)) {
            return false;
        }
        $query = TicketListItem::query()->where('conversation_id', $conversationId);
        $this->scopes->apply($query, 'tickets', $user, ListReadModel::columns());

        return $query->exists();
    }

    /** C-10; NotFoundCounter writes the metric's line. */
    private function notFound(): JsonResponse
    {
        return ProblemDetails::response(ErrorCode::ResourceNotFound, 404, 'not found', extra: ['search_instead' => '/inbox']);
    }
}
