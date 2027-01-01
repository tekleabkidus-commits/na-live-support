<?php

declare(strict_types=1);

namespace App\Http\Controllers\Telegram;

use App\Domain\Telegram\Direct\TemplateEditor;
use App\Domain\Telegram\Direct\TemplateResolver;
use App\Domain\Telegram\Direct\TypedText;
use App\Domain\Telegram\Direct\WordingRefused;
use App\Domain\Translations\Languages;
use App\Http\Controllers\Telegram\Concerns\ActsOnOneBot;
use App\Support\Audit\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** FR-28's door behind the messages screen (B6-S05). Permission: telegram.bots.manage. */
final class TemplateAdminController
{
    use ActsOnOneBot;

    public function __construct(
        private readonly TemplateEditor $templates,
        private readonly AuditLogger $audit,
    ) {}

    public function publish(Request $request, string $botId): JsonResponse
    {
        $bot = $this->bot($botId);
        /** @var array{changes: list<array{language: string, key: string, reset?: bool, body?: string|null, seen?: string|null}>} $input */
        $input = $request->validate([
            'changes' => ['required', 'list', 'min:1', 'max:'.(count(app(Languages::class)->enabled()) * count(TemplateResolver::REQUIRED_KEYS))],
            'changes.*.language' => ['required', 'string', Rule::in(app(Languages::class)->enabled())],
            'changes.*.key' => ['required', 'string', Rule::in(TemplateResolver::REQUIRED_KEYS)],
            // TemplateEditor checks the words and answers in the reader's language. An empty box reaches us as
            // null, so going back to the shipped wording is said by itself.
            'changes.*.reset' => ['sometimes', 'boolean'],
            'changes.*.body' => ['present', 'nullable', 'string'],
            'changes.*.seen' => ['present', 'nullable', 'string'],
        ]);
        $changes = array_map(static fn (array $change): array => [
            'language' => $change['language'], 'key' => $change['key'],
            'body' => ($change['reset'] ?? false) ? null : TypedText::of($change['body'] ?? null), 'seen' => $change['seen'] ?? null,
        ], $input['changes']);

        try {
            $done = DB::transaction(function () use ($request, $bot, $changes): array {
                $done = $this->templates->publish($bot, $this->actorId($request), $changes);
                $this->record($request, $this->audit, 'telegram.templates_published', $bot, ['changes' => $done]);

                return $done;
            });
        } catch (WordingRefused $e) {
            return $this->refused($e);
        }

        return new JsonResponse(['changed' => count($done)]);
    }
}
