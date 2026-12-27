<?php

declare(strict_types=1);

namespace App\Domain\Customers\Profile;

use Illuminate\Support\Facades\DB;

/**
 * Doc 08 FR-01's name for ONE customer, read from truth: the staff-set name and
 * the channel facts, walked by DisplayName (the one brain). Null means nobody
 * and no channel named them — the renderer then says "Customer #short-id".
 *
 * A name is what someone calls themselves or what staff typed. It is never
 * evidence of who they are (N-06).
 */
final class CustomerNames
{
    public function of(?string $customerId): ?string
    {
        if ($customerId === null) {
            return null;
        }

        /** @var string|null $staffName */
        $staffName = DB::table('customers')->where('id', $customerId)->value('display_name');

        /** @var list<object{value: string|null, metadata: string|null}> $identities */
        $identities = DB::table('customer_identities')->where('customer_id', $customerId)
            ->whereNotNull('type')->orderBy('first_seen_at')->orderBy('id')
            ->get(['value', 'metadata'])->all();

        return DisplayName::derive($staffName, array_map(
            static fn (object $identity): array => DisplayName::factsFromMetadata($identity->metadata, $identity->value),
            $identities,
        ));
    }
}
