<?php

declare(strict_types=1);

namespace App\Domain\Customers\Repair;

use App\Domain\Conversations\Adapters\InboundSender;
use App\Domain\Customers\Identity\IdentityResolution;
use App\Domain\Customers\Merge\MergeLock;
use App\Domain\Customers\Merge\MergeNotDone;
use App\Domain\Customers\Merge\MergeRunning;
use App\Domain\Customers\Merge\ProfileTransaction;
use App\Domain\Customers\Rollups\CustomerRollups;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Events\EventPublisher;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * The customer of a Business chat is the person of that chat (Doc 05 FR-11; Doc 08 FR-10: a chat follows the identity
 * that anchors it, and that is the chat's own Telegram number).
 *
 * MOVED: conversations.customer_id and the customer of every ticket of the chat. COMPUTED AGAIN: the counters of both
 * profiles here; the inbox rows and the search documents from customer.updated. LEFT: history (audit, events, decisions,
 * messages, sent SMS, surveys) as it was written, and what staff entered on the first profile, because nothing says
 * which person a note or a field was about.
 */
final class ChatCustomerRepair
{
    /**
     * `for_a_person`: a mark, a block or an opt-out on either profile, a blocked chat, a ticket that is one with a ticket
     * of another chat, an SMS that still waits with the other profile's phone, or a target that was merged away. So is
     * a Business chat on a profile that has nothing to do with the account while its number belongs to another profile
     * or to none: somebody unlinked or joined profiles there.
     */
    private const FIND = <<<'SQL'
        WITH account AS (
            SELECT account_user_id::text AS number FROM telegram_business_connections
            UNION SELECT account_user_id::text FROM telegram_owner_phone_identities
        ), chat AS (
            SELECT c.id, c.external_chat_id AS number, c.customer_id AS from_id, own.customer_id AS to_id, c.state, acc.account AS on_account
              FROM conversations c
              LEFT JOIN customer_identities own ON own.type = 'telegram' AND own.value = c.external_chat_id
              CROSS JOIN LATERAL (SELECT EXISTS (SELECT 1 FROM customer_identities i JOIN account a ON a.number = i.value
                            WHERE i.type = 'telegram' AND i.customer_id = c.customer_id AND i.value <> c.external_chat_id) AS account) acc
             WHERE c.channel = 'telegram' AND c.external_chat_id ~ '^[1-9][0-9]*$'
               AND own.customer_id IS DISTINCT FROM c.customer_id
               AND (acc.account OR c.business_connection_id IS NOT NULL
                    OR EXISTS (SELECT 1 FROM messages b WHERE b.conversation_id = c.id AND b.channel_meta->>'connection_id' IS NOT NULL))
               AND (?::uuid IS NULL OR c.id = ?::uuid)
        )
        SELECT chat.id, chat.number, chat.from_id, chat.to_id,
               (SELECT count(*) FROM tickets t WHERE t.conversation_id = chat.id) AS tickets,
               (NOT chat.on_account OR chat.state = 'blocked'
                OR EXISTS (SELECT 1 FROM customers p WHERE p.id IN (chat.from_id, chat.to_id)
                              AND (p.rg_flag OR p.blocked OR p.merged_into_id IS NOT NULL))
                OR EXISTS (SELECT 1 FROM customer_marketing_suppressions s WHERE s.customer_id IN (chat.from_id, chat.to_id) AND s.cleared_at IS NULL)
                OR EXISTS (SELECT 1 FROM customer_identities p JOIN sms_optouts o ON o.phone = p.value AND o.restored_at IS NULL
                            WHERE p.type = 'phone' AND p.customer_id IN (chat.from_id, chat.to_id))
                OR EXISTS (SELECT 1 FROM tickets t JOIN tickets o ON o.merged_into = t.id OR t.merged_into = o.id
                            WHERE t.conversation_id = chat.id AND o.conversation_id <> chat.id)
                OR EXISTS (SELECT 1 FROM sms_messages m WHERE m.state IN ('queued', 'held')
                              AND (m.conversation_id = chat.id OR m.ticket_id IN (SELECT t.id FROM tickets t WHERE t.conversation_id = chat.id)))
               ) AS for_a_person
          FROM chat ORDER BY chat.id
        SQL;

    public function __construct(
        private readonly TenantContext $context,
        private readonly IdentityResolution $identities,
        private readonly CustomerRollups $rollups,
        private readonly EventPublisher $events,
        private readonly AuditLogger $audit,
        private readonly MergeLock $lock,
        private readonly ProfileTransaction $transaction,
    ) {}

    /** @return list<ChatToCheck> */
    public function find(?string $chatId = null): array
    {
        /** @var list<object{id: string, number: string, from_id: string, to_id: ?string, tickets: int, for_a_person: bool}> $rows */
        $rows = DB::select(self::FIND, [$chatId, $chatId]);

        return array_map(static fn (object $row): ChatToCheck => new ChatToCheck(
            $row->id, $row->number, $row->from_id, $row->to_id, $row->tickets, $row->for_a_person,
        ), $rows);
    }

    /**
     * One chat, one transaction, under the locks of a merge. Everything is asked again under them: a mark that was set
     * or a message that came since the list was read counts.
     *
     * @return ChatToCheck|null what was moved, and where; null = a person has to look at it, or it stands right already
     *
     * @throws MergeRunning|MergeNotDone the profiles were in use; nothing is saved, another run finds the chat again
     */
    public function move(ChatToCheck $seen): ?ChatToCheck
    {
        $profiles = $seen->to === null ? [$seen->from] : [$seen->from, $seen->to];

        return $this->lock->hold($profiles, fn (): ?ChatToCheck => $this->transaction->run(
            $profiles,
            $seen->from,
            fn (): ?ChatToCheck => $this->correct($seen),
            static fn (?ChatToCheck $moved): bool => $moved === null
                || DB::table('conversations')->where('id', $seen->chatId)->value('customer_id') !== $seen->from,
        ));
    }

    /**
     * Once more after the last chat has left the profile: the inbox reads its rows one by one, and one that stays may
     * have been read while a chat that went was still beside it.
     */
    public function refresh(string $customerId): void
    {
        DB::transaction(fn () => $this->announce($customerId));
    }

    /** The inbox rows and the search documents of this profile are made again from this event. */
    private function announce(string $customerId): void
    {
        $this->events->publish('customer.updated', [
            'tenant_id' => $this->context->tenantId(), 'customer_id' => $customerId, 'changed' => ['display_name'],
        ]);
    }

    /**
     * How many of these profiles keep something that staff entered: a person has to say whose it is.
     *
     * @param  list<string>  $profiles
     */
    public function withStaffEntries(array $profiles): int
    {
        return DB::table('customers as p')->whereIn('p.id', $profiles)->whereRaw(<<<'SQL'
            (p.display_name IS NOT NULL OR p.tags <> '{}' OR p.language_source = 'staff' OR p.country_source = 'staff'
             OR EXISTS (SELECT 1 FROM customer_notes n WHERE n.customer_id = p.id)
             OR EXISTS (SELECT 1 FROM customer_field_values v WHERE v.customer_id = p.id)
             OR EXISTS (SELECT 1 FROM customer_identities i WHERE i.customer_id = p.id AND i.source = 'staff'))
            SQL)->count();
    }

    private function correct(ChatToCheck $seen): ?ChatToCheck
    {
        $now = $this->find($seen->chatId)[0] ?? null;
        if ($now === null || $now->forAPerson) {
            return null;
        }
        if ($now->from !== $seen->from || $now->to !== $seen->to) {
            throw new MergeRunning; // other profiles than those that are locked
        }

        $to = $now->to ?? $this->make($now->number);
        DB::table('conversations')->where('id', $now->chatId)->update(['customer_id' => $to]);
        $tickets = DB::table('tickets')->where('conversation_id', $now->chatId)->update(['customer_id' => $to]);

        foreach ([$now->from, $to] as $profile) {
            $this->rollups->recompute($profile);
            $this->announce($profile);
        }
        $this->audit->record('conversation.customer_corrected', 'conversation', $now->chatId, AuditActor::System, [
            'conversation_id' => $now->chatId, 'from_customer_id' => $now->from, 'to_customer_id' => $to, 'moved_tickets' => $tickets,
        ]);

        return new ChatToCheck($now->chatId, $now->number, $now->from, $to, $tickets, false);
    }

    /** A profile without a name: nothing that is saved says this person's name for sure. Their next message brings it. */
    private function make(string $number): string
    {
        $made = $this->identities->resolveInbound('telegram', new InboundSender($number, 'telegram:'.$number, null, selfReported: false));

        return $made->created ? $made->customerId : throw new MergeRunning; // the person wrote at this moment: not locked by us
    }
}
