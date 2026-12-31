<?php

declare(strict_types=1);

namespace App\Http\Controllers\Telegram\Concerns;

use App\Domain\Telegram\Direct\WordingRefused;
use App\Models\TelegramBot;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Problem\ErrorCode;
use App\Support\Problem\ProblemDetails;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** What the admin doors for one bot share: find it, say no in words, write the trail. */
trait ActsOnOneBot
{
    /** C-10: another company's bot, an archived one and a malformed id all read as "not here". */
    private function bot(string $botId): TelegramBot
    {
        abort_unless(Str::isUuid($botId), 404);

        return TelegramBot::query()->where('status', 'active')->findOrFail($botId);
    }

    private function actorId(Request $request): string
    {
        $id = $request->user()?->getAuthIdentifier();

        return is_scalar($id) ? (string) $id : '';
    }

    /** @param array<string, mixed> $details */
    private function record(Request $request, AuditLogger $audit, string $action, TelegramBot $bot, array $details): void
    {
        $audit->record(
            actionKey: $action,
            entity: 'telegram_bot',
            entityId: $bot->id,
            actorType: AuditActor::Staff,
            payload: ['route' => $request->route()?->getName(), 'username' => $bot->username] + $details,
            actorId: $this->actorId($request),
        );
    }

    private function refused(WordingRefused $e): JsonResponse
    {
        $message = (string) __('telegram.error.'.$e->reason, $e->values);

        return $e->isConflict()
            ? ProblemDetails::response(ErrorCode::TelegramSaveConflict, 409, $message)
            : ProblemDetails::response(ErrorCode::ValidationFailed, 422, $message, errors: [$e->field => [$message]]);
    }
}
