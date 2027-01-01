<?php

declare(strict_types=1);

namespace App\Http\Controllers\Telegram;

use App\Domain\Telegram\Api\TelegramApiError;
use App\Domain\Telegram\Api\TelegramTransportError;
use App\Domain\Telegram\Bots\BotProvisioner;
use App\Domain\Telegram\Bots\BotRefused;
use App\Domain\Telegram\Direct\TemplateEditor;
use App\Domain\Telegram\Direct\TemplateResolver;
use App\Domain\Translations\Languages;
use App\Domain\Telegram\ModePolicy;
use App\Models\TelegramBot;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Problem\ErrorCode;
use App\Support\Problem\ProblemDetails;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * FR-01/FR-03/FR-04/FR-06's server side, behind the B6-S01 screen. Permission:
 * telegram.bots.manage. Every success is audited here; the `audit:` route
 * middleware only checks that it happened.
 *
 * SEC-01: the token is accepted on CREATE and never returned by any
 * response — TelegramBot's $hidden holds; changing a token is re-entry
 * (a fresh store call), never a read-modify-write. It never reaches the
 * audit payload or a log line either.
 */
final class BotAdminController
{
    public function __construct(
        private readonly BotProvisioner $provisioner,
        private readonly AuditLogger $audit,
    ) {}

    public function store(Request $request): JsonResponse
    {
        /** @var array{bot_token: string, mode: string} $input */
        $input = $request->validate([
            'bot_token' => ['required', 'string', 'regex:/^\d{6,12}:[A-Za-z0-9_-]{30,}$/'],
            'mode' => ['required', Rule::in(['direct', 'business', 'hybrid'])],
        ], [
            // C-08: the framework's own messages exist in English only.
            'bot_token' => (string) __('telegram.error.token_format'),
            'mode' => (string) __('telegram.error.mode'),
        ]);

        try {
            $result = $this->provisioner->register($input['bot_token'], $input['mode']);
        } catch (BotRefused $e) {
            return $this->invalid($e->reason, $e->reason === BotRefused::OTHER_MODE ? 'mode' : 'bot_token');
        } catch (TelegramApiError|TelegramTransportError $e) {
            return $this->telegramFailed($e, 'token_rejected', 'bot_token');
        }

        $this->record($request, 'telegram.bot_registered', $result['bot'], ['verified' => $result['verified']]);

        return new JsonResponse([
            'bot' => $result['bot'],
            'webhook_verified' => $result['verified'],
        ], 201);
    }

    public function reRegister(Request $request, string $botId): JsonResponse
    {
        $bot = $this->activeBot($botId);

        try {
            $result = $this->provisioner->reRegister($bot);
        } catch (TelegramApiError|TelegramTransportError $e) {
            return $this->telegramFailed($e, 'token_dead');
        }

        $this->record($request, 'telegram.bot_webhook_reregistered', $bot, ['verified' => $result['verified']]);

        return new JsonResponse(['webhook_verified' => $result['verified']]);
    }

    /** FR-06: another connection method for a bot that is live. Nothing is disconnected and Telegram is not asked. */
    public function changeMethod(Request $request, string $botId, ModePolicy $modes, TemplateResolver $templates): JsonResponse
    {
        $bot = $this->activeBot($botId);

        /** @var array{mode: string, confirmed?: bool} $input */
        $input = $request->validate([
            'mode' => ['required', Rule::in(['direct', 'business', 'hybrid'])],
            'confirmed' => ['sometimes', 'boolean'],
        ], ['mode' => (string) __('telegram.error.mode')]);

        try {
            DB::transaction(function () use ($request, $bot, $input, $modes): void {
                $before = $modes->changeMode($bot->id, $input['mode'], (bool) ($input['confirmed'] ?? false));
                if ($before === $input['mode']) {
                    $request->attributes->set('audit.noop', true); // a second press: nothing changed, nothing to write down

                    return;
                }
                $this->record($request, 'telegram.bot_mode_changed', $bot->refresh(), ['mode_before' => $before]);
            });
        } catch (BotRefused $e) {
            return $this->invalid($e->reason, 'confirmed');
        }

        return new JsonResponse([
            'mode' => $input['mode'],
            // BR-06: a business bot answers who writes to it directly with this message. Without it they get no answer.
            'redirect_missing' => $input['mode'] === 'business' && array_any(
                app(Languages::class)->forCustomers(),
                static fn (string $language): bool => in_array('redirect', $templates->missing($bot->id, $language), true),
            ),
        ]);
    }

    public function destroy(Request $request, string $botId): JsonResponse
    {
        $bot = $this->activeBot($botId);

        /** @var array{cascade_acknowledged?: bool} $input */
        $input = $request->validate([
            'cascade_acknowledged' => ['sometimes', 'boolean'],
        ]);
        $acknowledged = (bool) ($input['cascade_acknowledged'] ?? false);

        try {
            $this->provisioner->archive($bot, $acknowledged);
        } catch (BotRefused $e) {
            return $this->invalid($e->reason, 'cascade_acknowledged');
        } catch (TelegramApiError|TelegramTransportError $e) {
            return $this->telegramFailed($e, 'token_dead');
        }

        $this->record($request, 'telegram.bot_archived', $bot, ['cascade_acknowledged' => $acknowledged]);

        return new JsonResponse(['archived' => true]);
    }

    /** C-10: another tenant's bot, an archived one and a malformed id all read as "not here". */
    private function activeBot(string $botId): TelegramBot
    {
        abort_unless(Str::isUuid($botId), 404);

        return TelegramBot::query()->where('status', 'active')->findOrFail($botId);
    }

    /** @param array<string, bool|string> $extra */
    private function record(Request $request, string $action, TelegramBot $bot, array $extra): void
    {
        $actorId = $request->user()?->getAuthIdentifier();

        $this->audit->record(
            actionKey: $action,
            entity: 'telegram_bot',
            entityId: $bot->id,
            actorType: AuditActor::Staff,
            payload: [
                'route' => $request->route()?->getName(),
                'username' => $bot->username,
                'mode' => $bot->mode,
            ] + $extra,
            actorId: is_string($actorId) ? $actorId : null,
        );
    }

    private function invalid(string $reason, string $field): JsonResponse
    {
        $message = (string) __('telegram.error.'.$reason);

        return ProblemDetails::response(ErrorCode::ValidationFailed, 422, $message, errors: [$field => [$message]]);
    }

    /** Telegram refused or could not be reached. Its own words go to the log, plain words to the admin. */
    private function telegramFailed(TelegramApiError|TelegramTransportError $e, string $deadToken, string $field = 'bot'): JsonResponse
    {
        Log::warning('telegram admin action failed', [
            'metric' => 'telegram.admin.failed',
            'method' => $e->method,
            'reason' => $e instanceof TelegramApiError ? $e->errorCode.' '.$e->description : $e->failureClass,
        ]);

        if ($e instanceof TelegramApiError && BotProvisioner::isDeadToken($e)) {
            return $this->invalid($deadToken, $field);
        }

        $reason = match (true) {
            $e instanceof TelegramTransportError, $e->errorCode >= 500 => 'unreachable',
            $e->errorCode === 429 => 'busy',
            default => 'webhook_refused',
        };

        return ProblemDetails::response(ErrorCode::TelegramUnavailable, 503, (string) __('telegram.error.'.$reason));
    }
}
