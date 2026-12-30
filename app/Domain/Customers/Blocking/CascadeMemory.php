<?php

declare(strict_types=1);

namespace App\Domain\Customers\Blocking;

use Illuminate\Support\Facades\DB;
use Symfony\Component\Uid\UuidV7;

/**
 * Doc 08 FR-18: which conversations a customer's block has blocked, so that the unblock gives back exactly those.
 */
final class CascadeMemory
{
    /**
     * The marker RE-ARMS on a re-block (the step-7 acceptance's owed cycle): a row left stamped by a prior unblock
     * would make this cycle's restore find nothing and leave the conversation blocked forever.
     *
     * @return string the marker's id
     */
    public static function remember(string $tenantId, string $customerId, string $conversationId): string
    {
        /** @var object{id: string} $recorded */
        $recorded = DB::selectOne(
            <<<'SQL'
            INSERT INTO customer_block_cascade_items (id, tenant_id, customer_id, conversation_id)
            VALUES (?, ?, ?, ?)
            ON CONFLICT (tenant_id, customer_id, conversation_id) DO UPDATE SET restored_at = NULL
            RETURNING id
            SQL,
            [(string) new UuidV7, $tenantId, $customerId, $conversationId],
        );

        return $recorded->id;
    }
}
