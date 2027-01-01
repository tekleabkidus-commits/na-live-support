<?php

declare(strict_types=1);

namespace App\Http\Controllers\Inbox;

use App\Domain\Conversations\Files\FileRefused;
use App\Domain\Conversations\Files\FileTypes;
use App\Domain\Conversations\Files\ReplyFileIntake;
use App\Domain\Conversations\Files\ReplyFiles;
use App\Domain\Conversations\Media\MediaStore;
use App\Domain\Inbox\ReadModels\ConversationInScope;
use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\MessageUpload;
use App\Models\User;
use App\Support\Problem\ErrorCode;
use App\Support\Problem\ProblemDetails;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * The files of a person's reply box (Doc 07 FR-18, ADR 0083): add, look at, take away. Sending them is the
 * reply door's business. A file is found only together with its person and a chat in that person's scope;
 * everything else is the one 404 (C-10).
 */
final class ReplyFilesController extends Controller
{
    public function __construct(
        private readonly ConversationInScope $conversations,
        private readonly ReplyFiles $files,
        private readonly ReplyFileIntake $intake,
        private readonly MediaStore $store,
    ) {}

    public function index(Request $request, string $conversationId): JsonResponse
    {
        $user = $this->user($request);
        $conversation = $this->conversations->find($user, $conversationId);
        if ($conversation === null) {
            return $this->notFound();
        }

        return new JsonResponse([
            'files' => array_map(self::present(...), $this->files->waiting($conversation, $user)),
            // 0: this channel takes no files.
            'max_bytes' => $this->intake->maxBytes($conversation->channel),
            'most' => ReplyFiles::MOST,
            'kept_days' => ReplyFiles::KEPT_DAYS,
            'endings' => FileTypes::endings(),
        ]);
    }

    public function store(Request $request, string $conversationId): JsonResponse
    {
        $user = $this->user($request);
        $conversation = $this->conversations->find($user, $conversationId);
        if ($conversation === null) {
            return $this->notFound();
        }

        $file = $request->file('file');
        $key = $request->input('upload_key');
        if (! $file instanceof UploadedFile || ! is_string($key) || ! Str::isUuid($key)) {
            return ProblemDetails::response(ErrorCode::ValidationFailed, 422, (string) __(ErrorCode::ValidationFailed->titleI18nKey()));
        }

        try {
            [$upload, $brought] = $this->intake->store($conversation, $user, $file, $key);
        } catch (FileRefused $refused) {
            return $this->refused($refused, $conversation);
        }
        if (! $brought) {
            $request->attributes->set('audit.noop', true); // the first request with this key has written the entry
        }

        return new JsonResponse(self::present($upload), 201);
    }

    /** The file itself, for the small picture in the reply box. The link is signed now and dies in minutes (Doc 04 T-04). */
    public function show(Request $request, string $conversationId, string $uploadId): RedirectResponse|JsonResponse
    {
        $upload = $this->find($request, $conversationId, $uploadId);

        return $upload === null
            ? $this->notFound()
            : (new RedirectResponse($this->store->signedUrl($upload->storage_key, 'clean'), 302))
                ->header('Cache-Control', 'no-store, private')
                ->header('Referrer-Policy', 'no-referrer');
    }

    public function destroy(Request $request, string $conversationId, string $uploadId): Response
    {
        $upload = $this->find($request, $conversationId, $uploadId);
        if ($upload === null) {
            return $this->notFound();
        }
        if (! $this->files->remove($upload, $this->user($request))) {
            $request->attributes->set('audit.noop', true); // a message carries it: it stays with the message
        }

        return new Response('', 204);
    }

    private function find(Request $request, string $conversationId, string $uploadId): ?MessageUpload
    {
        $user = $this->user($request);
        $conversation = $this->conversations->find($user, $conversationId);

        return $conversation === null || ! Str::isUuid($uploadId) ? null : $this->files->find($conversation, $user, $uploadId);
    }

    private function refused(FileRefused $refused, Conversation $conversation): JsonResponse
    {
        return ProblemDetails::response(
            ErrorCode::FileRefused,
            match ($refused->reason) {
                FileRefused::TOO_LARGE => 413,
                FileRefused::NOT_CHECKED => 503,
                default => 422,
            },
            (string) __(ErrorCode::FileRefused->titleI18nKey()),
            extra: ['refusal_code' => $refused->reason, 'max_bytes' => $this->intake->maxBytes($conversation->channel)],
        );
    }

    /** @return array{id: string, key: string, name: string, kind: string, mime: string, bytes: int} never the storage key */
    private static function present(MessageUpload $upload): array
    {
        return ['id' => $upload->identifier(), 'key' => $upload->client_key, 'name' => $upload->file_name, 'kind' => $upload->kind, 'mime' => $upload->mime, 'bytes' => $upload->bytes];
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }

    private function notFound(): JsonResponse
    {
        return ProblemDetails::response(ErrorCode::ResourceNotFound, 404, 'not found');
    }
}
