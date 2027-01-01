<?php

declare(strict_types=1);

namespace App\Domain\Telegram\Direct;

use App\Models\Conversation;
use Illuminate\Support\Facades\DB;

/**
 * Doc 12 FR-24/FR-25 on Telegram: "solved — how did we do?" with five score buttons in the bot's own
 * chat, or with a number to type on a business account (T-08).
 *
 * Nothing is asked (null) when
 *   - the company has not switched `resolved_csat` on for this bot. That text is FR-28's "resolved + CSAT
 *     prompt", and publishing it is what switches the survey on: no company starts to write to its
 *     customers by itself (ADR 0080, ADR 0082);
 *   - the chat or the customer is blocked (Doc 04 BR-02);
 *   - the reply window of a business chat is closed, or its account does not send now: the question
 *     would fail, and still start the cooldown.
 */
final class SurveyPrompt
{
    /** The data of a score button: `csat:{token}:{score}`, 55 of Telegram's 64 bytes. */
    public const BUTTON = 'csat:';

    public const SCORES = [1, 2, 3, 4, 5];

    public function __construct(private readonly OperatorTexts $texts) {}

    /** @return array{body: string, meta: array<string, mixed>}|null */
    public function for(Conversation $conversation, string $token): ?array
    {
        if (! $this->reachable($conversation)) {
            return null;
        }
        $own = $this->texts->find($conversation, 'resolved_csat');
        if ($own === null) {
            return null;
        }

        $business = BotReply::onBusinessLine($conversation);
        $scale = __($business ? 'telegram.bot.survey_number' : 'telegram.bot.survey_scale', [], $own['language']);

        return [
            'body' => $own['text']."\n\n".$scale,
            'meta' => [
                'bot' => [
                    'says' => 'survey',
                    'numbers' => true,
                    'choices' => self::choices(),
                ],
            ] + ($business ? [] : [
                'buttons' => array_map(static fn (int $score): array => ['text' => (string) $score, 'value' => self::BUTTON.$token.':'.$score], self::SCORES),
            ]),
        ];
    }

    /** @return list<array{text: string, act: string, score: int}> */
    public static function choices(): array
    {
        return array_map(static fn (int $score): array => ['text' => (string) $score, 'act' => 'score', 'score' => $score], self::SCORES);
    }

    private function reachable(Conversation $conversation): bool
    {
        return DB::selectOne(
            <<<'SQL'
                SELECT 1 FROM conversations c JOIN customers p ON p.id = c.customer_id
                 WHERE c.id = ? AND c.state = 'active' AND NOT p.blocked
                   AND (c.business_connection_id IS NULL OR (
                            c.reply_window_expires_at > clock_timestamp()
                        AND EXISTS (SELECT 1 FROM telegram_business_connections k
                                     WHERE k.connection_id = c.business_connection_id AND k.state = 'active' AND k.can_reply)))
                SQL,
            [$conversation->identifier()],
        ) !== null;
    }
}
