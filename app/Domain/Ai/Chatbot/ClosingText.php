<?php

declare(strict_types=1);

namespace App\Domain\Ai\Chatbot;

/**
 * CLAUDE.md N-07 / Doc 09 FR-19b for the closing text of a `resolve`: it says goodbye and nothing
 * else. A closing text that names money, a transaction or a number, or that says something arrived
 * or was approved, is not carried out (ActionSchema).
 *
 * A word list and not a judgement: it does not read whether the sentence is true, a question or a
 * claim, so it also refuses some harmless goodbyes. The price of that is one repair try and then a
 * person, never a wrong statement.
 */
final class ClosingText
{
    private const NUMBER = '/[0-9\x{1369}-\x{137C}]/u';

    /** Whole words, so that "better", "feel" and "wonderful" stay what they are. */
    private const ENGLISH = '/\b(?:deposit|withdraw|withdrew|payout|payment|paid|refund|balance|transaction|transfer|bonus|bet|stake|wager|winning|won|jackpot|voucher|money|cash|cashout|amount|fee|limit|account|birr|etb|telebirr|arrived|received|sent|credit|debit|processed|approved|confirmed|completed|verified|successful|pending|reversed|rejected|declined|cancelled|canceled)(?:s|es|d|n|ed|red|al|als|ing|ting)?\b(?![\'’]t)/iu';

    /** Stems, each with the usual prefixes (of, to, in, from, about, as) and any ending. */
    private const AMHARIC = '/(?<!\p{L})(?:የ|ለ|በ|ከ|ስለ|እንደ)?(?:ገቢ|ተቀማጭ|ወጪ|ማውጣት|ክፍያ|ተከፍ|ከፍለ|ሂሳብ|ሒሳብ|ሂሣብ|ገንዘብ|ብር(?![ሃሀቱታድ])|ቴሌብር|ግብይት|ዝውውር|ውርርድ|ጉርሻ|ቦነስ|ተመላሽ|ደርሷል|ደርሶ|ደረሰ|ተልኳል|ተላል[ፈፏ]|ጸድቋል|ፀድቋል|ጸደቀ|ፀደቀ|ገብቷል|ገብቶ|ገባ(?![ኝንች])|ተመልሷል|ተጠናቋል|ተሳክቷል|ልከናል|ልኬ|ውድቅ|ተሰርዟል|ተቀባይነት|ሽልማት|አሸን|ካርድ|ተረጋግጧል|ተቀብለናል)/u';

    public static function statesMoreThanAGoodbye(string $text): bool
    {
        foreach ([self::NUMBER, self::ENGLISH, self::AMHARIC] as $pattern) {
            if (preg_match($pattern, $text) !== 0) {
                return true; // a match, and also a text that cannot be read (broken UTF-8)
            }
        }

        return false;
    }
}
