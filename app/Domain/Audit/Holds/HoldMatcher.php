<?php

declare(strict_types=1);

namespace App\Domain\Audit\Holds;

/**
 * Which rows an active legal hold covers, as SQL (Doc 17 FR-10, FR-16).
 *
 * The rule is asked at the moment of deleting, inside that transaction, and never copied onto the
 * rows: a hold that was made a second ago counts, and a released one stops counting (EC-03).
 */
final class HoldMatcher
{
    /** Is this audit entry held? */
    public static function entry(string $a): string
    {
        return "EXISTS (SELECT 1 FROM audit_holds h WHERE h.tenant_id = {$a}.tenant_id AND h.released_at IS NULL AND ".self::covers($a).')';
    }

    /** The condition of one hold `h` on an entry. A period narrows every kind of hold. */
    public static function covers(string $a): string
    {
        return "(h.starts_on IS NULL OR {$a}.occurred_at >= h.starts_on::timestamp AT TIME ZONE 'UTC')
            AND (h.ends_on IS NULL OR {$a}.occurred_at < (h.ends_on + 1)::timestamp AT TIME ZONE 'UTC')
            AND (h.scope IN ('tenant', 'range')
                OR (h.scope = 'actor' AND h.actor_id IN ({$a}.actor_id, {$a}.on_behalf_of_id))
                OR (h.scope = 'object' AND (({$a}.entity = h.object_type AND {$a}.entity_id = h.object_id)
                    OR {$a}.secondary_objects @> jsonb_build_array(jsonb_build_object('type', h.object_type, 'id', h.object_id::text)))))";
    }

    /** Is this conversation, with its messages and files, held? (Doc 04 T-08, EC-09.) */
    public static function conversation(string $c): string
    {
        return "({$c}.legal_hold OR EXISTS (SELECT 1 FROM audit_holds h WHERE h.tenant_id = {$c}.tenant_id AND h.released_at IS NULL AND ".self::conversationCovered($c).'))';
    }

    /** The condition of one hold `h` on a conversation. Holds on a person or a period are about the log only. */
    public static function conversationCovered(string $c): string
    {
        return "(h.scope = 'tenant' OR (h.scope = 'object' AND (
                (h.object_type = 'conversation' AND h.object_id = {$c}.id)
                OR (h.object_type = 'customer' AND (h.object_id = {$c}.customer_id OR EXISTS (SELECT 1 FROM customers mc WHERE mc.id = h.object_id AND mc.merged_into_id = {$c}.customer_id)))
                OR (h.object_type = 'ticket' AND EXISTS (SELECT 1 FROM tickets ht WHERE ht.id = h.object_id AND ht.conversation_id = {$c}.id)))))";
    }
}
