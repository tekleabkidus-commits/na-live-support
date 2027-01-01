<?php

declare(strict_types=1);

namespace App\Http\Controllers\Telegram;

use App\Domain\Telegram\Direct\MenuEditor;
use App\Domain\Telegram\Direct\TypedText;
use App\Domain\Telegram\Direct\WordingRefused;
use App\Http\Controllers\Telegram\Concerns\ActsOnOneBot;
use App\Support\Audit\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * FR-27's doors behind the menu designer (B6-S04). Permission: telegram.bots.manage. Every one answers 409 when
 * the menu changed since the page was loaded (`seen`), and commits its audit entry together with the change.
 */
final class MenuAdminController
{
    use ActsOnOneBot;

    public function __construct(
        private readonly MenuEditor $menus,
        private readonly AuditLogger $audit,
    ) {}

    public function saveDraft(Request $request, string $botId): JsonResponse
    {
        $bot = $this->bot($botId);
        $input = $this->rows($request);

        try {
            DB::transaction(function () use ($request, $bot, $input): void {
                $this->menus->saveDraft($bot->id, $input['rows'], $input['seen']);
                $this->record($request, $this->audit, 'telegram.menu_draft_saved', $bot, [
                    'buttons' => array_sum(array_map(static fn (mixed $row): int => is_array($row) && is_array($row['buttons'] ?? null) ? count($row['buttons']) : 0, $input['rows'])),
                ]);
            });
        } catch (WordingRefused $e) {
            return $this->refused($e);
        }

        return new JsonResponse(['saved' => true]);
    }

    public function publish(Request $request, string $botId): JsonResponse
    {
        $bot = $this->bot($botId);
        $input = $this->rows($request);
        /** @var array{note?: string|null} $extra */
        $extra = $request->validate(['note' => ['sometimes', 'nullable', 'string', 'max:'.MenuEditor::MAX_NOTE]]);
        $note = trim(TypedText::of($extra['note'] ?? null));

        try {
            $version = DB::transaction(function () use ($request, $bot, $input, $note): int {
                $version = $this->menus->publish($bot->id, $this->actorId($request), $input['rows'], $input['seen'], $note === '' ? null : $note);
                $this->record($request, $this->audit, 'telegram.menu_published', $bot, ['version' => $version, 'note' => $note]);

                return $version;
            });
        } catch (WordingRefused $e) {
            return $this->refused($e);
        }

        return new JsonResponse(['version' => $version], 201);
    }

    public function restore(Request $request, string $botId): JsonResponse
    {
        $bot = $this->bot($botId);
        /** @var array{version: int, seen: string} $input */
        $input = $request->validate(['version' => ['required', 'integer', 'min:1', 'max:2147483647'], 'seen' => ['required', 'string', 'max:64']]);

        try {
            DB::transaction(function () use ($request, $bot, $input): void {
                $this->menus->restore($bot->id, (int) $input['version'], $input['seen']);
                $this->record($request, $this->audit, 'telegram.menu_restored', $bot, ['version' => (int) $input['version']]);
            });
        } catch (WordingRefused $e) {
            return $this->refused($e);
        }

        return new JsonResponse(['version' => (int) $input['version']]);
    }

    /** @return array{rows: array<array-key, mixed>, seen: string} */
    private function rows(Request $request): array
    {
        /** @var array{rows: array<array-key, mixed>, seen: string} $input MenuEditor checks what is inside the rows, and says it in words */
        $input = $request->validate(['rows' => ['present', 'array', 'max:50'], 'seen' => ['required', 'string', 'max:64']]);

        return $input;
    }
}
