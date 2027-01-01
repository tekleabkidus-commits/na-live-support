<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Revisions;

use DomainException;

/** A sent message stays as it is, and why (the page has a sentence for each reason). Nothing was changed. */
final class RevisionRefused extends DomainException
{
    public const AI = 'ai';

    public const NOT_YOURS = 'not_yours';

    public const NOT_ALLOWED = 'not_allowed';

    public const NOT_SENT = 'not_sent';

    public const CHANNEL_CANNOT = 'channel_cannot';

    public const TOO_LATE = 'too_late';

    public const TOO_LONG = 'too_long';

    public const BLOCKED = 'blocked';

    /** "Hold everything we send" is on (Doc 16, B6-S16). */
    public const HELD = 'held';

    /** The module of the channel is off (Doc 16 FR-12). */
    public const CHANNEL_OFF = 'channel_off';

    /** The channel was asked and said no. */
    public const CHANNEL_REFUSED = 'channel_refused';

    /** The channel gave no answer: the customer may see the change already. Asking again is safe. */
    public const NO_ANSWER = 'no_answer';

    private const WHY = [
        self::AI => 'AI messages are never edited or deleted post-send (FR-23, Doc 09 honesty rule) — send a correction instead.',
        self::NOT_YOURS => 'only the person who wrote a reply changes its words, and only a reply of a person can be taken back (FR-22).',
        self::NOT_ALLOWED => 'telegram.message.delete is required to delete a sent message (FR-22, Doc 03 catalog).',
        self::NOT_SENT => 'only a SENT outbound message can be edited or deleted (FR-22); pre-send content changes are composes.',
        self::CHANNEL_CANNOT => 'this channel cannot do that to a sent message (capability off) — FR-22.',
        self::TOO_LATE => 'the time in which this channel changes a sent message is over (FR-22).',
        self::TOO_LONG => 'the new text is longer than this channel takes in one message.',
        self::BLOCKED => 'conversation_blocked: nothing goes to a blocked conversation (BR-02).',
        self::HELD => 'sends are held: a changed text is something the customer gets.',
        self::CHANNEL_OFF => 'the module of this channel is off.',
        self::CHANNEL_REFUSED => 'the channel refused the change.',
        self::NO_ANSWER => 'the channel did not answer.',
    ];

    public function __construct(public readonly string $reason)
    {
        parent::__construct(self::WHY[$reason] ?? $reason);
    }
}
