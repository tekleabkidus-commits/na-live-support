<?php

declare(strict_types=1);

namespace App\Domain\Privacy\Erasure;

use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Whose data goes, and which of it (Doc 17 FR-15, FR-16).
 *
 * Every condition it gives begins with the company: erasing runs on the connection that sees all
 * companies, because the application's own role may not delete.
 *
 * @phpstan-type Plan array{customers: list<string>, conversations: list<string>, held: list<string>, full: bool, before: string|null, label: string, phones?: list<string>, chats?: list<array{channel: string, ref: string, chat: string}>}
 */
final readonly class ErasureScope
{
    /** @param Plan $plan */
    public function __construct(public string $tenantId, public array $plan, public Connection $db)
    {
        foreach ([$tenantId, ...$plan['customers'], ...$plan['conversations'], ...$plan['held']] as $id) {
            if (! Str::isUuid($id)) {
                throw new InvalidArgumentException('an erasure works on ids only.');
            }
        }
    }

    /** The whole customer, not only some conversations. */
    public function full(): bool
    {
        return $this->plan['full'];
    }

    public function tenant(string $alias): string
    {
        return "{$alias}.tenant_id = '{$this->tenantId}'";
    }

    public function customers(string $column): string
    {
        return $column.' = ANY('.self::uuids($this->plan['customers']).')';
    }

    /** The conversations that go. Those under a legal hold are not among them. */
    public function conversations(string $column): string
    {
        return $column.' = ANY('.self::uuids($this->plan['conversations']).')';
    }

    public function heldConversations(string $column): string
    {
        return $column.' = ANY('.self::uuids($this->plan['held']).')';
    }

    /** The tickets of those conversations, and of the customer when all of them go. */
    public function tickets(string $column): string
    {
        $of = $this->conversations('st.conversation_id');
        if ($this->full()) {
            $of .= " OR ({$this->customers('st.customer_id')} AND NOT {$this->heldConversations('st.conversation_id')})";
        }

        return "{$column} IN (SELECT st.id FROM tickets st WHERE {$this->tenant('st')} AND ({$of}))";
    }

    /** With some conversations of a customer who goes on writing, only what was there when it was approved. */
    public function until(string $column): string
    {
        return $this->plan['before'] === null ? 'TRUE' : $column.' <= '.$this->text($this->plan['before']).'::timestamptz';
    }

    /** @return list<string> */
    public function phones(): array
    {
        return $this->plan['phones'] ?? [];
    }

    /** @return list<array{channel: string, ref: string, chat: string}> */
    public function chats(): array
    {
        return $this->plan['chats'] ?? [];
    }

    /**
     * The chats on one family of channels ('telegram' also gives its variants).
     *
     * @return list<array{channel: string, ref: string, chat: string}>
     */
    public function chatsOf(string $channel): array
    {
        return array_values(array_filter($this->chats(), static fn (array $chat): bool => str_starts_with($chat['channel'], $channel)));
    }

    public function text(string $value): string
    {
        return (string) $this->db->getPdo()->quote($value);
    }

    /** @param list<string> $values */
    public function texts(array $values): string
    {
        return $values === [] ? 'ARRAY[]::text[]' : 'ARRAY['.implode(',', array_map($this->text(...), $values)).']::text[]';
    }

    /** @param list<string> $ids checked in the constructor */
    private static function uuids(array $ids): string
    {
        return "'{".implode(',', $ids)."}'::uuid[]";
    }
}
