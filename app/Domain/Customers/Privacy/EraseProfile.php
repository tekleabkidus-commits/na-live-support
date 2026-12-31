<?php

declare(strict_types=1);

namespace App\Domain\Customers\Privacy;

use App\Domain\Privacy\Erasure\ErasureScope;
use App\Domain\Privacy\Erasure\TableErasure;
use App\Domain\Privacy\Erasure\TableStep;

/**
 * The profile and everything that hangs on it. The row itself becomes "Erased customer": tickets
 * and merged profiles still point at it (Doc 08 BR-05), and nothing in it says who it was.
 *
 * The history of the responsible-gaming flag goes with the profile and is counted with it. A line
 * of its own would tell a reviewer without that permission that there was one (Doc 08 BR-03).
 */
final class EraseProfile extends TableErasure
{
    public function stage(): string
    {
        return 'profile';
    }

    protected function steps(ErasureScope $scope): array
    {
        if (! $scope->full()) {
            return [];
        }
        $of = $scope->customers('x.customer_id');
        $visitors = array_map(static fn (array $chat): string => 'w:'.$chat['chat'], array_values(array_filter($scope->chats(), static fn (array $chat): bool => $chat['channel'] === 'webchat')));

        return [
            new TableStep('notes', 'customer_notes', $of),
            new TableStep('profile', 'customer_field_values', $of),
            new TableStep('profile', 'customer_marketing_suppressions', $of),
            new TableStep('profile', 'customer_block_cascade_items', $of),
            new TableStep('profile', 'rg_flag_history', $of),
            new TableStep('merge_records', 'customer_identity_conflicts', $scope->customers('x.keeper_customer_id').' OR '.$scope->customers('x.loser_customer_id')),
            new TableStep('merge_records', 'customer_merge_snapshots', $scope->customers('x.survivor_id').' OR '.$scope->customers('x.merged_id')),
            new TableStep('article_comments', 'kb_feedback', 'x.comment IS NOT NULL AND x.visitor_hash = ANY('.$scope->texts($visitors).')', 'comment = NULL'),
            new TableStep('profile', 'customers', $scope->customers('x.id').' AND x.erased_at IS NULL', "display_name = {$scope->text($scope->plan['label'])}, username = NULL, phone = NULL, language = NULL, language_source = NULL,
                country = NULL, country_source = NULL, tags = '{}', rg_flag = false, rg_flag_set_by = NULL, rg_flag_set_at = NULL, rg_flag_reason = NULL,
                blocked = false, blocked_reason = NULL, blocked_by = NULL, blocked_at = NULL, erased_at = now(), updated_at = now()"),
        ];
    }
}
