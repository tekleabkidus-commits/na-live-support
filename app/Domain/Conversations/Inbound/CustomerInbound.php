<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Inbound;

use Illuminate\Support\Facades\DB;

/**
 * Did the CUSTOMER write this message?
 *
 * `message.received` is published for everything that arrives on a channel, and that includes
 * what the account owner types on the phone: direction=in, but author_type=agent, a staff
 * reply (Doc 05 FR-11/T-03/BR-03). Every rule in the documents that says "customer message" —
 * the Doc 06 FR-08 reopen, the Doc 12 FR-01 trigger, the next_response clock — asks here
 * before it acts. The event's name and the direction do not answer the question.
 */
final class CustomerInbound
{
    public static function wrote(mixed $messageId): bool
    {
        return is_string($messageId) && DB::table('messages')->where('id', $messageId)->value('author_type') === 'customer';
    }

    /**
     * Does this message want something from the support team? Not when staff wrote it, and not when
     * the channel's self-service took it — unless the customer asked there for a person.
     */
    public static function asksSupport(mixed $messageId): bool
    {
        if (! self::wrote($messageId)) {
            return false;
        }
        $mark = SelfService::markOf($messageId);

        return $mark === null || ($mark['for_staff'] ?? false) === true;
    }
}
