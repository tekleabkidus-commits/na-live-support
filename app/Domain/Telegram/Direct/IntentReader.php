<?php

declare(strict_types=1);

namespace App\Domain\Telegram\Direct;

use App\Domain\Conversations\Adapters\NormalizedInbound;
use App\Domain\Conversations\Inbound\SelfService;
use App\Domain\Conversations\Messages\MessageKind;
use App\Models\Conversation;
use App\Models\Message;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RedisException;

/**
 * Is this customer message for the bot itself? Asked in the transaction that saves the message
 * (CustomerMessageHooks), so it only reads and decides; BotTurn answers, in a job of its own.
 *
 * In the bot's own chat (direct and hybrid bots): the five commands (FR-25), a label of the menu
 * (FR-27), and the answer to what the bot asked last (Offers).
 *
 * On a business account the customer writes to a person. There the bot only acts on what the
 * operator set up and the customer asked for: `/menu` when a menu is published, and the answer to a
 * numbered text the bot sent. The commands are a direct-mode surface (FR-25); typed there they are
 * ordinary messages. Nothing is ever sent there unasked.
 *
 * A bot in business mode that is written to directly answers with the redirect (FR-05), if the
 * operator switched it on. Without it, and in any chat where a ticket is open, the message goes to the
 * team as before: silence would be the dead end that BR-06 forbids.
 */
final class IntentReader
{
    private const COMMAND = '~^/(start|menu|status|human|language)(?:@\w+)?(?:\s|$)~i';

    /** Ethiopic digits: a phone set to Amharic may type them. */
    private const ETHIOPIC = ['፩' => 1, '፪' => 2, '፫' => 3, '፬' => 4, '፭' => 5, '፮' => 6, '፯' => 7, '፰' => 8, '፱' => 9, '፲' => 10, '፲፩' => 11, '፲፪' => 12];

    public function __construct(
        private readonly PublishedMenu $menus,
        private readonly Offers $offers,
        private readonly OperatorTexts $texts,
    ) {}

    public function take(Conversation $conversation, NormalizedInbound $inbound, Message $message): void
    {
        try {
            $mark = $this->read($conversation, $inbound);
        } catch (RedisException) {
            // Redis is away. The menu is then read from the database; whatever else may have asked for it must
            // not cost a message (C-07): it goes to the team.
            Log::warning('telegram self-service skipped: the cache did not answer', ['metric' => 'telegram.self_service.skipped']);

            return;
        }

        if ($mark !== null) {
            SelfService::take($message->identifier(), $mark);
        }
    }

    /** @return array<string, mixed>|null */
    private function read(Conversation $conversation, NormalizedInbound $inbound): ?array
    {
        $botId = $conversation->channel_ref_id;
        $mode = Str::isUuid($botId) ? DB::table('telegram_bots')->where('id', $botId)->value('mode') : null;
        if ($mode === null) {
            return null; // no bot of ours: nobody could answer
        }
        $business = BotReply::onBusinessLine($conversation);

        $text = $inbound->kind === MessageKind::Text ? trim((string) $inbound->body) : '';
        $command = preg_match(self::COMMAND, $text, $m) === 1 ? strtolower($m[1]) : null;

        if ($mode === 'business' && ! $business) {
            return $conversation->open_ticket_id === null && $this->texts->text($conversation, 'redirect') !== null
                ? ['act' => 'redirect'] + ($text !== '' && $command === null ? ['words' => true] : [])
                : null;
        }
        if ($mode === 'direct' && $business) {
            return null; // FR-05: a line this bot is not set up for
        }

        if (! $business) {
            if ($command !== null) {
                return ['act' => $command] + ($command === 'human' ? ['for_staff' => true] : []);
            }
            $key = $text === '' ? null : $this->menus->targetOf($botId, $text);
            if ($key !== null) {
                return ['act' => 'target', 'key' => $key] + ($this->asksForPerson($botId, $key) ? ['for_staff' => true] : []);
            }
        } elseif ($command === 'menu' && $this->menus->exists($botId)) {
            return ['act' => 'menu'];
        }

        return $this->answerToOffer($conversation, $inbound, $text, $command);
    }

    /** @return array<string, mixed>|null */
    private function answerToOffer(Conversation $conversation, NormalizedInbound $inbound, string $text, ?string $command): ?array
    {
        // A comment on a survey is only what the customer writes as a reply to that question. Any other
        // text can be the next problem, and a problem must reach a person.
        if ($text !== '' && $inbound->replyToExternalMessageId !== null) {
            $asked = $this->offers->byTelegramId($conversation, $inbound->replyToExternalMessageId);
            if ($asked !== null && $asked['expects'] === 'comment') {
                return ['act' => 'comment', 'offer' => $asked['id'], 'words' => true];
            }
        }

        $offer = $this->offers->latest($conversation);
        if ($offer === null) {
            return null;
        }

        // A survey is answered for as long as it says itself (72 hours); the rest is about now.
        $n = $offer['fresh'] || $offer['token'] !== null ? self::choiceNumber($offer, $text) : null;
        if ($n !== null) {
            $choice = $offer['choices'][$n - 1] ?? [];
            $person = ($choice['act'] ?? null) === 'human'
                || (($choice['act'] ?? null) === 'target' && $this->asksForPerson($conversation->channel_ref_id, $choice['ref'] ?? null));

            return ['act' => 'choice', 'offer' => $offer['id'], 'n' => $n] + ($person ? ['for_staff' => true] : []);
        }

        if ($offer['expects'] === 'form' && $offer['fresh'] && $this->formIsOpen($conversation, $offer['form'])) {
            return $command === 'human'
                ? ['act' => 'human', 'for_staff' => true]
                : ['act' => 'form', 'offer' => $offer['id'], 'words' => $inbound->kind === MessageKind::Text];
        }

        return null;
    }

    /**
     * The choice a typed text means: its number, or its words.
     *
     * @param  array{choices: list<array<string, mixed>>, numbers: bool}  $offer
     */
    private static function choiceNumber(array $offer, string $text): ?int
    {
        if ($text === '' || mb_strlen($text) > 64) {
            return null;
        }
        if ($offer['numbers'] && preg_match('/^([0-9]{1,2}|[፩-፲]{1,2})\s*[.)]?$/u', $text, $m) === 1) {
            $n = self::ETHIOPIC[$m[1]] ?? (int) $m[1];

            return isset($offer['choices'][$n - 1]) ? $n : null;
        }
        foreach ($offer['choices'] as $i => $choice) {
            if (is_string($choice['text'] ?? null) && ! ctype_digit($choice['text']) && mb_strtolower($choice['text']) === mb_strtolower($text)) {
                return $i + 1;
            }
        }

        return null;
    }

    /** "Talk to a person" on the menu is the same wish as /human, and starts the same reply clock. */
    private function asksForPerson(string $botId, mixed $targetKey): bool
    {
        return is_string($targetKey)
            && DB::table('telegram_flow_targets')->where('bot_id', $botId)->where('key', $targetKey)->value('target_type') === 'human_handoff';
    }

    /** @param array<string, mixed> $form */
    private function formIsOpen(Conversation $conversation, array $form): bool
    {
        return is_string($form['checkpoint_id'] ?? null) && DB::table('form_flow_checkpoints')
            ->where('id', $form['checkpoint_id'])->where('conversation_id', $conversation->identifier())->whereNull('outcome')->exists();
    }
}
