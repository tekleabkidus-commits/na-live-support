<?php

declare(strict_types=1);

namespace App\Domain\Telegram\Direct;

use App\Domain\Telegram\ModePolicy;
use App\Models\TelegramBot;
use App\Support\Tenancy\TenantContext;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The words a bot sends, edited by the company (Doc 05 FR-28, BR-06, §14; frames E07, E08, E11).
 *
 * All changes of one press go live together or not at all: a greeting that is new in English and old in
 * Amharic is what the publish dialog promises not to do. TemplateResolver reads the rows without a cache,
 * so the next message to a customer has the new words (NFR-05).
 *
 * @phpstan-type Change array{language: string, key: string, body: string|null, seen: string|null}
 */
final class TemplateEditor
{
    public const LANGUAGES = ['en', 'am'];

    /** FR-28: what may stand in double braces, with the longest text each can become. */
    public const VARIABLES = ['first_name' => 64, 'queue_wait' => 64];

    /** Telegram's limit for one message (Doc 05 T-01). It holds for the text with its variables filled in. */
    public const MAX_LENGTH = 4096;

    public function __construct(
        private readonly ShippedTemplates $shipped,
        private readonly ModePolicy $mode,
        private readonly TenantContext $context,
    ) {}

    /**
     * Every message in every language: the wording in force, the shipped one, and who changed it last.
     *
     * @return array<string, array<string, array{body: string|null, shipped: string|null, edited: bool, by: string|null, at: string|null}>>
     */
    public function state(TelegramBot $bot): array
    {
        $rows = DB::table('telegram_templates as t')->leftJoin('users as u', 'u.id', '=', 't.updated_by')->where('t.bot_id', $bot->id)
            ->get(['t.language', 't.template_key', 't.body', 't.updated_by', 't.updated_at', 't.created_at', 'u.name as by'])
            ->keyBy(static fn (object $row): string => self::string($row->language).'.'.self::string($row->template_key));

        $state = [];
        foreach (self::LANGUAGES as $language) {
            foreach (TemplateResolver::REQUIRED_KEYS as $key) {
                $row = $rows->get($language.'.'.$key);
                $shipped = $this->shipped->text($bot->id, $language, $key);
                $state[$language][$key] = [
                    'body' => $row === null ? $shipped : self::string($row->body),
                    'shipped' => $shipped,
                    'edited' => $row !== null && $row->updated_by !== null,
                    'by' => $row !== null && is_string($row->by) ? $row->by : null,
                    'at' => $row === null || $row->updated_by === null ? null : self::string($row->updated_at ?? $row->created_at),
                ];
            }
        }

        return $state;
    }

    /**
     * @param  list<Change>  $changes  `body` null = back to the shipped wording; `seen` = the wording the page showed
     * @return list<array{language: string, template_key: string, old: string|null, new: string|null}> what changed
     *
     * @throws WordingRefused
     */
    public function publish(TelegramBot $bot, string $userId, array $changes): array
    {
        foreach ($changes as $change) {
            if ($change['body'] !== null) {
                $this->check($bot, $change['key'], $change['body'], self::field($change));
            } elseif ($this->shipped->text($bot->id, $change['language'], $change['key']) === null) {
                throw new WordingRefused('template_no_shipped', self::field($change));
            }
        }

        return DB::transaction(function () use ($bot, $userId, $changes): array {
            // One lock for the bot's messages: two presses at once must see each other.
            DB::table('telegram_bots')->where('id', $bot->id)->lockForUpdate()->value('id');

            $done = [];
            foreach ($changes as $change) {
                $row = DB::table('telegram_templates')->where('bot_id', $bot->id)
                    ->where('language', $change['language'])->where('template_key', $change['key']);
                $old = (clone $row)->value('body');
                $old = is_string($old) ? $old : null;
                $shipped = $this->shipped->text($bot->id, $change['language'], $change['key']);
                if ($change['seen'] !== ($old ?? $shipped)) {
                    throw WordingRefused::changedMeanwhile();
                }

                $new = $change['body'] === $shipped ? null : $change['body'];
                if ($new === null) {
                    (clone $row)->delete();
                } else {
                    DB::table('telegram_templates')->upsert([[
                        'id' => (string) Str::uuid7(), 'tenant_id' => $this->context->tenantId(), 'bot_id' => $bot->id,
                        'language' => $change['language'], 'template_key' => $change['key'], 'body' => $new,
                        'updated_by' => $userId, 'updated_at' => DB::raw('clock_timestamp()'),
                    ]], ['tenant_id', 'bot_id', 'language', 'template_key'], ['body', 'updated_by', 'updated_at']);
                }
                if ($old !== $new) {
                    $done[] = ['language' => $change['language'], 'template_key' => $change['key'], 'old' => $old ?? $shipped, 'new' => $new ?? $shipped];
                }
            }

            return $done;
        });
    }

    /** @throws WordingRefused */
    private function check(TelegramBot $bot, string $key, string $body, string $field): void
    {
        if (trim($body) === '') {
            throw new WordingRefused('template_empty', $field);
        }

        $length = mb_strlen($body);
        preg_match_all('/\{\{(.*?)(?:\}\}|$)/su', $body, $found, PREG_SET_ORDER);
        foreach ($found as [$whole, $name]) {
            $max = str_ends_with($whole, '}}') ? (self::VARIABLES[trim($name)] ?? null) : null;
            if ($max === null) {
                throw new WordingRefused('template_variable', $field, ['variable' => mb_substr($whole, 0, 40)]);
            }
            $length += $max - mb_strlen($whole);
        }
        if ($length > self::MAX_LENGTH) {
            throw new WordingRefused('template_long', $field, ['max' => self::MAX_LENGTH]);
        }

        if ($key === 'redirect') {
            // A link to this bot itself leads the customer round in a circle.
            $name = preg_quote($bot->username, '~');
            $without = (string) preg_replace("~(?:https?://)?t\.me/{$name}\b|@{$name}\b~i", '', $body);
            try {
                $this->mode->assertRedirectHasLink($without);
            } catch (DomainException) {
                throw new WordingRefused('template_dead_end', $field);
            }
        }
    }

    /** @param Change $change */
    private static function field(array $change): string
    {
        return $change['language'].'.'.$change['key'];
    }

    private static function string(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
