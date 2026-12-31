<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Privacy;

use App\Domain\Privacy\Erasure\ErasureScope;
use App\Domain\Privacy\Erasure\TableErasure;
use App\Domain\Privacy\Erasure\TableStep;

/** Messages of both sides, internal notes, earlier versions, drafts, and messages that never got in. */
final class EraseMessages extends TableErasure
{
    /** A shorter address could stand in somebody else's text. */
    private const SHORTEST = 5;

    public function stage(): string
    {
        return 'messages';
    }

    protected function steps(ErasureScope $scope): array
    {
        $here = $scope->conversations('x.conversation_id');
        $steps = [
            new TableStep('message_versions', 'message_revisions', "{$here} AND {$scope->until('x.message_created_at')}"),
            // Copies made for a hold that is over. Conversations that are still held are not in this scope.
            new TableStep('messages', 'legal_hold_messages', "{$here} AND {$scope->until('x.message_created_at')}"),
            new TableStep('drafts', 'message_drafts', "{$here} AND {$scope->until('x.updated_at')}"),
            new TableStep('form_answers', 'form_flow_checkpoints', "{$here} AND {$scope->until('x.created_at')}"),
            new TableStep('messages', 'messages', "{$here} AND {$scope->until('x.created_at')}"),
        ];
        // A message that could not be read stands in its raw form; it is found by the chat's address.
        // One bot's copy can be evidence while another bot's is not: the address may be the same.
        $kept = array_column(array_filter($scope->addresses(), static fn (array $chat): bool => $chat['held']), 'ref');
        foreach (array_unique(array_column($scope->chats(), 'chat')) as $chat) {
            if (strlen($chat) >= self::SHORTEST) {
                $steps[] = new TableStep('messages', 'message_dead_letters', "x.payload::text ~ {$scope->text(self::word($chat))} AND x.channel_ref_id <> ALL({$scope->texts($kept)})");
                // A chat's address in the bus: "this chat blocked the bot", "asked for a person".
                foreach (['events', 'outbox'] as $table) {
                    $steps[] = new TableStep('chat_addresses', $table, "x.name IN ('telegram.handoff_requested', 'telegram.bot_blocked', 'telegram.bot_unblocked') AND x.payload->>'external_chat_id' = {$scope->text($chat)}", "payload = payload - 'external_chat_id'");
                }
                $steps[] = new TableStep('chat_addresses', 'tenant_cold_summaries', "x.last_message_pointer LIKE {$scope->text('%:'.addcslashes($chat, '%_\\').':%')}", 'last_message_pointer = NULL');
            }
        }

        return $steps;
    }

    /**
     * A job that failed for good left its whole message in the queue's own list, which knows no
     * company. It is found by the company and by the chat, the conversation or the customer in it.
     */
    public function count(ErasureScope $scope): array
    {
        $counts = parent::count($scope);
        $jobs = $scope->db->scalar("SELECT count(*) FROM failed_jobs WHERE {$this->jobs($scope)}");

        return ['failed_jobs' => is_numeric($jobs) ? (int) $jobs : 0] + $counts;
    }

    public function erase(ErasureScope $scope, int $limit): int
    {
        $done = parent::erase($scope, $limit);

        return $done > 0 ? $done : $scope->db->affectingStatement("DELETE FROM failed_jobs WHERE id IN (SELECT id FROM failed_jobs WHERE {$this->jobs($scope)} LIMIT {$limit})");
    }

    private function jobs(ErasureScope $scope): string
    {
        $words = [
            ...array_filter(array_column($scope->chats(), 'chat'), static fn (string $chat): bool => strlen($chat) >= self::SHORTEST),
            ...$scope->plan['conversations'], ...($scope->full() ? $scope->plan['customers'] : []),
        ];
        if ($words === []) {
            return 'FALSE';
        }
        $kept = [...array_column(array_filter($scope->addresses(), static fn (array $chat): bool => $chat['held']), 'ref'), ...$scope->plan['held']];

        return "payload LIKE {$scope->text('%'.$scope->tenantId.'%')} AND payload ~ {$scope->text(self::word(...$words))}"
            .($kept === [] ? '' : " AND payload !~ {$scope->text(self::word(...$kept))}")." AND {$scope->until('failed_at')}";
    }

    private static function word(string ...$words): string
    {
        return '(?<![0-9A-Za-z-])('.implode('|', array_map(preg_quote(...), array_unique($words))).')(?![0-9A-Za-z-])';
    }
}
