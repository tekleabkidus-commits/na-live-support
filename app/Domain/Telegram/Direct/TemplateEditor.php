<?php

declare(strict_types=1);

namespace App\Domain\Telegram\Direct;

use App\Domain\Telegram\ModePolicy;
use App\Domain\Translations\Languages;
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
    /** FR-28: what may stand in double braces, with the longest text each can become. */
    public const VARIABLES = ['first_name' => 64, 'queue_wait' => 64];

    /** Telegram's limit for one message (Doc 05 T-01). It holds for the text with its variables filled in. */
    public const MAX_LENGTH = 4096;

    public function __construct(
        private readonly ShippedTemplates $shipped,
        private readonly ModePolicy $mode,
        private readonly TenantContext $context,
        private readonly Languages $languages,
    ) {}

    /**
     * Every message in every language this company works in (Doc 16 FR-07): the words in force (null while the message is off, or has none in this
     * language), the shipped ones, and who changed it last.
     *
     * @return array<string, array<string, array{body: string|null, shipped: string|null, on: bool, own: bool, edited: bool, by: string|null, at: string|null}>>
     */
    public function state(TelegramBot $bot): array
    {
        $rows = DB::table('telegram_templates as t')->leftJoin('users as u', 'u.id', '=', 't.updated_by')->where('t.bot_id', $bot->id)
            ->get(['t.language', 't.template_key', 't.body', 't.updated_by', 't.updated_at', 't.created_at', 'u.name as by'])
            ->keyBy(static fn (object $row): string => self::string($row->language).'.'.self::string($row->template_key));
        $written = $rows->pluck('template_key')->all();

        $state = [];
        foreach ($this->languages->enabled() as $language) {
            foreach (TemplateResolver::REQUIRED_KEYS as $key) {
                $row = $rows->get($language.'.'.$key);
                $shipped = $this->shipped->text($bot->id, $language, $key);
                $on = ! in_array($key, TemplateResolver::SWITCHED, true) || in_array($key, $written, true);
                $state[$language][$key] = [
                    'body' => $row !== null ? self::string($row->body) : ($on ? $shipped : null),
                    'shipped' => $shipped,
                    'on' => $on,
                    'own' => $row !== null,
                    'edited' => $row !== null && $row->updated_by !== null,
                    'by' => $row !== null && is_string($row->by) ? $row->by : null,
                    'at' => $row === null || $row->updated_by === null ? null : self::string($row->updated_at ?? $row->created_at),
                ];
            }
        }

        return $state;
    }

    /**
     * @param  list<Change>  $changes  `body` null = the company's words go: the shipped ones are back in force, and a
     *                                 message that has to be switched on is off without any; `seen` = the words the page showed
     * @return list<array{language: string, template_key: string, old: string|null, new: string|null}> what changed, as the words in force
     *
     * @throws WordingRefused
     */
    public function publish(TelegramBot $bot, string $userId, array $changes): array
    {
        foreach ($changes as $change) {
            if ($change['body'] !== null) {
                $this->check($bot, $change['key'], $change['body'], self::field($change));
            }
        }

        return DB::transaction(function () use ($bot, $userId, $changes): array {
            // One lock for the bot's messages: two presses at once must see each other.
            DB::table('telegram_bots')->where('id', $bot->id)->lockForUpdate()->value('id');

            $before = $this->state($bot);
            foreach ($changes as $change) {
                ['body' => $inForce, 'shipped' => $shipped] = $before[$change['language']][$change['key']];
                if ($change['seen'] !== $inForce) {
                    throw WordingRefused::changedMeanwhile();
                }

                // A switched message with the shipped words has to be written down: that is what switches it on.
                $new = $change['body'] === $shipped && ! in_array($change['key'], TemplateResolver::SWITCHED, true) ? null : $change['body'];
                if ($new === null) {
                    DB::table('telegram_templates')->where('bot_id', $bot->id)
                        ->where('language', $change['language'])->where('template_key', $change['key'])->delete();
                } else {
                    DB::table('telegram_templates')->upsert([[
                        'id' => (string) Str::uuid7(), 'tenant_id' => $this->context->tenantId(), 'bot_id' => $bot->id,
                        'language' => $change['language'], 'template_key' => $change['key'], 'body' => $new,
                        'updated_by' => $userId, 'updated_at' => DB::raw('clock_timestamp()'),
                    ]], ['tenant_id', 'bot_id', 'language', 'template_key'], ['body', 'updated_by', 'updated_at']);
                }
            }

            $after = $this->state($bot);
            $done = [];
            foreach (array_keys($after) as $language) {
                foreach (TemplateResolver::REQUIRED_KEYS as $key) {
                    if ($before[$language][$key]['body'] !== $after[$language][$key]['body']) {
                        $done[] = ['language' => $language, 'template_key' => $key, 'old' => $before[$language][$key]['body'], 'new' => $after[$language][$key]['body']];
                    }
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
