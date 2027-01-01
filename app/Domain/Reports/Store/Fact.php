<?php

declare(strict_types=1);

namespace App\Domain\Reports\Store;

use App\Domain\Reports\Support\Cast;

/**
 * One counted thing (P15-2): what happened, when, how much, and the dimensions it had AT THAT MOMENT.
 * `$atUs` is the instant in microseconds since 1970, read from the database's own clock (C-11).
 */
final readonly class Fact
{
    /**
     * @param  list<string>  $teamIds
     * @param  list<string>  $tags
     * @param  array<string, string|int|bool|null>  $dims  family dimensions: stage, policy, template, reason …
     */
    public function __construct(
        public string $fact,
        public int $atUs,
        public float $value = 1.0,
        public ?string $departmentId = null,
        public ?string $queueId = null,
        public array $teamIds = [],
        public ?string $agentId = null,
        public ?string $channel = null,
        public ?string $language = null,
        public ?string $priority = null,
        public array $tags = [],
        public bool $rg = false,
        public array $dims = [],
        public ?string $ticketId = null,
        public ?string $conversationId = null,
        public ?string $refType = null,
        public ?string $refId = null,
    ) {}

    /**
     * The fact a stored row stands for, so that its hash can be worked out again from what really stands there.
     *
     * @param  object{fact: string, at_us: int|string, value: string|float|int, department_id: ?string, queue_id: ?string, team_ids: string, agent_id: ?string, channel: ?string, language: ?string, priority: ?string, tags: string, rg: bool, dims: string, ticket_id: ?string, conversation_id: ?string, ref_type: ?string, ref_id: ?string}  $row
     */
    public static function stored(object $row): self
    {
        $dims = [];
        foreach (Cast::map($row->dims) as $name => $value) {
            $dims[$name] = is_float($value) ? (string) $value : (is_scalar($value) ? $value : null);
        }

        return new self($row->fact, (int) $row->at_us, (float) $row->value, $row->department_id, $row->queue_id, Cast::pgArray($row->team_ids), $row->agent_id, $row->channel, $row->language, $row->priority,
            Cast::pgArray($row->tags), $row->rg, $dims, $row->ticket_id, $row->conversation_id, $row->ref_type, $row->ref_id);
    }

    /** @return array<string, mixed> the row as the writer hands it to Postgres */
    public function row(): array
    {
        $teams = $this->teamIds;
        sort($teams);
        $tags = $this->tags;
        sort($tags);
        $dims = array_filter($this->dims, static fn (string|int|bool|null $value): bool => $value !== null && $value !== '');
        ksort($dims);

        $row = [
            'fact' => $this->fact,
            'at_us' => $this->atUs,
            'value' => round($this->value, 6),
            'department_id' => $this->departmentId,
            'queue_id' => $this->queueId,
            'team_ids' => Cast::toPgArray($teams),
            'agent_id' => $this->agentId,
            'channel' => $this->channel,
            'language' => $this->language,
            'priority' => $this->priority,
            'tags' => Cast::toPgArray($tags),
            'rg' => $this->rg,
            'dims' => (object) $dims,
            'ticket_id' => $this->ticketId,
            'conversation_id' => $this->conversationId,
            'ref_type' => $this->refType,
            'ref_id' => $this->refId,
        ];
        $row['row_hash'] = md5(json_encode($row, JSON_THROW_ON_ERROR));

        return $row;
    }
}
