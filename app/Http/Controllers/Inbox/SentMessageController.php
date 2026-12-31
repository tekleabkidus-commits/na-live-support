<?php

declare(strict_types=1);

namespace App\Http\Controllers\Inbox;

use App\Domain\Conversations\Revisions\MessageEditing;
use App\Domain\Conversations\Revisions\RevisionRefused;
use App\Domain\Conversations\Storage\MessageRepository;
use App\Domain\Inbox\ReadModels\ConversationInScope;
use App\Domain\Macros\MacroGuard;
use App\Http\Controllers\Controller;
use App\Models\Message;
use App\Models\User;
use App\Support\Problem\ErrorCode;
use App\Support\Problem\ProblemDetails;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Change or take back a reply that was sent (Doc 04 FR-22, B12-S02). RevisionRules decides; this is the door. */
final class SentMessageController extends Controller
{
    public function __construct(
        private readonly ConversationInScope $conversations,
        private readonly MessageRepository $messages,
        private readonly MessageEditing $editing,
    ) {}

    public function update(Request $request, string $conversationId, string $messageId): JsonResponse
    {
        return $this->change($request, $conversationId, $messageId, function (Message $message, User $user) use ($request): Message|JsonResponse {
            try {
                /** @var array{body: string} $input */
                $input = $request->validate(['body' => ['required', 'string', 'max:16384']]);
            } catch (ValidationException $e) {
                /** @var array<string, list<string>> $errors */
                $errors = $e->errors();

                return ProblemDetails::response(ErrorCode::ValidationFailed, 422, (string) __(ErrorCode::ValidationFailed->titleI18nKey()), errors: $errors);
            }
            if (MacroGuard::unresolvedIn($input['body']) !== []) {
                return $this->refused('blank_variable', 422); // Doc 12 BR-04, as for a new reply
            }
            if ($message->body === $input['body']) {
                $request->attributes->set('audit.noop', true);
            }

            return $this->editing->staffEdit($message, $user, $input['body']);
        });
    }

    public function destroy(Request $request, string $conversationId, string $messageId): JsonResponse
    {
        return $this->change($request, $conversationId, $messageId, function (Message $message, User $user) use ($request): Message {
            if ($message->deleted_at !== null) {
                $request->attributes->set('audit.noop', true);
            }

            return $this->editing->staffDelete($message, $user);
        });
    }

    /** @param Closure(Message, User): (Message|JsonResponse) $how */
    private function change(Request $request, string $conversationId, string $messageId, Closure $how): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $conversation = $this->conversations->find($user, $conversationId);
        $message = $conversation === null || ! Str::isUuid($messageId) ? null : $this->messages->findInConversation($conversation, $messageId);
        if ($message === null || $message->is_internal || $message->quarantined || $message->direction !== 'out') {
            return ProblemDetails::response(ErrorCode::ResourceNotFound, 404, 'not found');
        }

        try {
            $changed = $how($message, $user);
        } catch (RevisionRefused $refused) {
            return $this->refused($refused->reason, $refused->reason === RevisionRefused::NO_ANSWER ? 503 : 422);
        }

        return $changed instanceof JsonResponse ? $changed : new JsonResponse([
            'message_id' => $changed->identifier(),
            'edited_at' => $changed->edited_at?->toIso8601String(),
            'deleted_at' => $changed->deleted_at?->toIso8601String(),
        ]);
    }

    private function refused(string $reason, int $status): JsonResponse
    {
        return ProblemDetails::response(ErrorCode::RevisionRefused, $status, (string) __(ErrorCode::RevisionRefused->titleI18nKey()), extra: ['refusal_code' => $reason]);
    }
}
