<?php

declare(strict_types=1);

namespace App\Domain\Privacy\Erasure;

use App\Support\Events\EventCatalog;

/**
 * The copies on the event bus. An event repeats what was written for whoever listens, and its row
 * waits in `outbox` and then stands in `events` for months after the original is gone.
 *
 * `event_words` in registries/personal-data.php says which field of which event can hold words or
 * an address. Whose event it is says the event itself, by the ids in it. The field stays with no
 * value, because an event that is read again must have the shape that its catalog entry promises.
 */
final class EraseEventWords extends TableErasure
{
    private const TABLES = ['outbox', 'events'];

    /** @var array<string, string> event => the field with the words */
    private array $words;

    public function __construct()
    {
        /** @var array{event_words: array<string, string>} $map */
        $map = require base_path('registries/personal-data.php');
        $this->words = $map['event_words'];
    }

    public function stage(): string
    {
        return 'events';
    }

    protected function steps(ErasureScope $scope): array
    {
        $steps = [];
        foreach ($this->words as $event => $field) {
            $whose = $field === 'external_chat_id' ? $this->ofChat($scope) : $this->ofPerson($scope, $event);
            foreach ($whose === null ? [] : self::TABLES as $table) {
                $steps[] = new TableStep('event_copies', $table, "x.name = {$scope->text($event)} AND x.payload->>{$scope->text($field)} IS NOT NULL AND {$whose}",
                    "payload = y.payload || jsonb_build_object({$scope->text($field)}, NULL)");
            }
        }

        return $steps;
    }

    /** "This chat blocked the bot" names no customer, only the address. */
    private function ofChat(ErasureScope $scope): ?string
    {
        $chats = array_values(array_unique(array_filter(array_column($scope->chats(), 'chat'), static fn (string $chat): bool => strlen($chat) >= ErasureScope::SHORTEST_ADDRESS)));

        return $chats === [] ? null : "x.payload->>'external_chat_id' = ANY({$scope->texts($chats)})";
    }

    private function ofPerson(ErasureScope $scope, string $event): string
    {
        $has = array_flip(EventCatalog::definition($event)['payload']);
        // Read as an id only in a row of this event: other events may hold something else there.
        $id = static fn (string $key): string => isset($has[$key]) ? "(CASE WHEN x.name = {$scope->text($event)} THEN x.payload->>'{$key}' END)::uuid" : 'NULL::uuid';
        $survey = static fn (string $condition): string => "{$id('survey_id')} IN (SELECT s.id FROM surveys s WHERE {$scope->tenant('s')} AND ({$condition}))";

        $of = [$scope->conversations($id('conversation_id')), $scope->tickets($id('ticket_id'))];
        if (isset($has['survey_id'])) {
            $of[] = $survey($scope->conversations('s.conversation_id').' OR '.$scope->tickets('s.ticket_id').($scope->full() ? ' OR '.$scope->customers('s.customer_id') : ''));
        }
        if ($scope->full()) {
            $of[] = $scope->customers($id('customer_id'));
        }
        $held = isset($has['survey_id']) && $scope->plan['held'] !== [] ? ' AND ('.$survey($scope->heldConversations('s.conversation_id')).') IS NOT TRUE' : '';

        return '('.implode(' OR ', $of).") AND {$scope->notHeld($id('conversation_id'), $id('ticket_id'))}{$held} AND {$scope->until('x.occurred_at')}";
    }
}
