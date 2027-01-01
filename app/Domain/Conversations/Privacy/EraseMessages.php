<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Privacy;

use App\Domain\Privacy\Erasure\ErasureScope;
use App\Domain\Privacy\Erasure\TableErasure;
use App\Domain\Privacy\Erasure\TableStep;

/** Messages of both sides, internal notes, earlier versions, drafts, and messages that never got in. */
final class EraseMessages extends TableErasure
{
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
        $chats = array_values(array_unique(array_column($scope->chats(), 'chat')));
        // The customer deleted a message before it got in: the note names the chat.
        $steps[] = new TableStep('chat_addresses', 'early_message_deletions', "x.external_chat_id = ANY({$scope->texts($chats)}) AND x.channel_ref_id <> ALL({$scope->texts($kept)}) AND {$scope->until('x.noted_at')}");
        foreach ($chats as $chat) {
            if (strlen($chat) >= ErasureScope::SHORTEST_ADDRESS) {
                $steps[] = new TableStep('messages', 'message_dead_letters', "x.payload::text ~ {$scope->text(self::word($chat))} AND x.channel_ref_id <> ALL({$scope->texts($kept)})");
                // What arrived while the channel was switched off waits whole. Released after the erasure it would bring the person back.
                $steps[] = new TableStep('messages', 'parked_module_work', "x.reference::text ~ {$scope->text(self::word($chat))} AND coalesce(x.reference->>'bot', '') <> ALL({$scope->texts($kept)}) AND {$scope->until('x.parked_at')}");
                $steps[] = new TableStep('chat_addresses', 'tenant_cold_summaries', "x.last_message_pointer LIKE {$scope->text('%:'.addcslashes($chat, '%_\\').':%')}", 'last_message_pointer = NULL');
            }
        }

        return $steps;
    }

    /**
     * A job that failed for good left its whole message in the queue's own list, which knows no
     * company. It is found by the company and by the chat, the conversation, the ticket or the
     * customer in it.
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
            ...array_filter(array_column($scope->chats(), 'chat'), static fn (string $chat): bool => strlen($chat) >= ErasureScope::SHORTEST_ADDRESS),
            ...$scope->plan['conversations'], ...$this->tickets($scope), ...($scope->full() ? $scope->plan['customers'] : []),
        ];
        if ($words === []) {
            return 'FALSE';
        }
        $kept = [...array_column(array_filter($scope->addresses(), static fn (array $chat): bool => $chat['held']), 'ref'), ...$scope->plan['held']];

        return "payload LIKE {$scope->text('%'.$scope->tenantId.'%')} AND payload ~ {$scope->text(self::word(...$words))}"
            .($kept === [] ? '' : " AND payload !~ {$scope->text(self::word(...$kept))}")." AND {$scope->until('failed_at')}";
    }

    /** @return list<string> */
    private function tickets(ErasureScope $scope): array
    {
        /** @var list<object{id: string}> $rows */
        $rows = $scope->db->select("SELECT t.id FROM tickets t WHERE {$scope->tenant('t')} AND {$scope->tickets('t.id')}");

        return array_column($rows, 'id');
    }

    private static function word(string ...$words): string
    {
        return '(?<![0-9A-Za-z-])('.implode('|', array_map(preg_quote(...), array_unique($words))).')(?![0-9A-Za-z-])';
    }
}
