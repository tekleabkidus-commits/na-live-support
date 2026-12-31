<?php

declare(strict_types=1);

namespace Database\Seeders\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A company with a past, for the reports: every row is written with the time it is said to have happened, so what a
 * report must show can be worked out by hand (Doc 15 FR-03). Used by the fixture tests and the browser seeder.
 *
 * It writes through the platform connection, because no one else may write history (R-19a). All data is synthetic.
 */
final class ReportWorld
{
    /** @var array<string, int> */
    private array $order = [];

    private int $number = 1000;

    public function __construct(public readonly string $tenantId, public readonly string $zone = 'Africa/Addis_Ababa') {}

    /**
     * "HH:MM" on the n-th day after a Monday some weeks ago: always inside the event history, always the same weekday,
     * whenever the test runs.
     */
    public function day(int $n, string $time = '00:00', int $weeksAgo = 6): string
    {
        $monday = (new \DateTimeImmutable('today', new \DateTimeZone($this->zone)))->modify('monday this week')->modify("-{$weeksAgo} weeks");

        return $monday->modify("+{$n} days")->format('Y-m-d').($time === '' ? '' : ' '.$time);
    }

    /** A local time of the company as Postgres reads it. */
    public function at(string $local, int $microseconds = 0): string
    {
        return (new \DateTimeImmutable($local, new \DateTimeZone($this->zone)))->modify('+'.$microseconds.' microseconds')->format('Y-m-d H:i:s.uP');
    }

    /** @param array<string, mixed> $row */
    public function insert(string $table, array $row): string
    {
        $row += ['id' => (string) Str::uuid7(), 'tenant_id' => $this->tenantId];
        foreach ($row as $key => $value) {
            if (is_array($value)) {
                $row[$key] = json_encode($value === [] ? [] : $value, JSON_THROW_ON_ERROR);
            }
        }
        DB::connection('pgsql_platform')->table($table)->insert($row);
        $id = $row['id'];

        return is_string($id) ? $id : '';
    }

    /** @param array<string, mixed> $payload */
    public function event(string $local, string $name, array $payload): string
    {
        // Two events of one second keep the order in which they are written.
        $n = $this->order[$local] = ($this->order[$local] ?? -1) + 1;

        return $this->insert('events', ['name' => $name, 'payload' => ['tenant_id' => $this->tenantId] + $payload, 'occurred_at' => $this->at($local, $n)]);
    }

    /** When a ticket's event of this name happened, to the microsecond. */
    public function when(string $ticketId, string $name): string
    {
        $at = DB::connection('pgsql_platform')->table('events')->where('tenant_id', $this->tenantId)->where('name', $name)->where('payload->ticket_id', $ticketId)->value('occurred_at');

        return is_string($at) ? $at : '';
    }

    /** @return array{0: string, 1: string} department id, queue id */
    public function department(string $name, ?int $capacity = null, bool $rg = false): array
    {
        $department = (string) Str::uuid7();
        $queue = (string) Str::uuid7();
        DB::connection('pgsql_platform')->transaction(function () use ($department, $queue, $name, $capacity, $rg): void {
            $this->insert('departments', ['id' => $department, 'name' => ['en' => $name], 'slug' => Str::slug($name).'-'.Str::lower(Str::random(4)), 'default_queue_id' => $queue]);
            $this->insert('queues', ['id' => $queue, 'department_id' => $department, 'name' => $name, 'capacity_per_agent' => $capacity, 'is_rg' => $rg]);
        });

        return [$department, $queue];
    }

    public function team(string $name): string
    {
        return $this->insert('teams', ['name' => $name]);
    }

    /** From when to when a person was in a team, as the trigger on team_members would have written it. */
    public function membership(string $teamId, string $userId, string $from, ?string $until = null): void
    {
        $this->insert('report_team_memberships', ['team_id' => $teamId, 'user_id' => $userId, 'began_at' => $this->at($from), 'ended_at' => $until === null ? null : $this->at($until)]);
    }

    public function customer(string $label, ?string $language = 'en', string $createdAt = '2026-01-01 08:00', string $source = 'telegram'): string
    {
        $id = $this->insert('customers', ['display_name' => 'Fixture '.$label, 'username' => '@fixture_'.Str::slug($label, '_').'_'.Str::lower(Str::random(4)), 'is_shell' => true, 'created_source' => $source, 'language' => $language, 'created_at' => $this->at($createdAt)]);
        $this->event($createdAt, 'customer.created', ['customer_id' => $id, 'created_source' => $source]);

        return $id;
    }

    public function chat(string $customerId, string $channel = 'telegram', string $endpoint = 'bot-1', ?string $connection = null): string
    {
        return $this->insert('conversations', ['customer_id' => $customerId, 'channel' => $channel, 'channel_ref_id' => $endpoint, 'business_connection_id' => $connection, 'external_chat_id' => 'fixture-'.Str::random(12), 'state' => 'active']);
    }

    /** @param array<string, mixed> $more */
    public function message(string $local, string $chat, string $by, ?string $authorId = null, ?string $state = null, string $kind = 'text', array $more = []): string
    {
        $in = $by === 'customer';
        $id = $this->insert('messages', $more + [
            'conversation_id' => $chat, 'direction' => $in ? 'in' : 'out', 'author_type' => $by, 'author_id' => $authorId, 'kind' => $kind, 'body' => '[FIXTURE] '.$by,
            'media' => in_array($kind, ['photo', 'video', 'voice', 'document'], true) ? [['kind' => $kind]] : [],
            'delivery_state' => $in ? null : ($state ?? 'delivered'), 'created_at' => $this->at($local),
        ]);
        $this->event($local, match (true) {
            $in => 'message.received',
            $state === 'failed_final' => 'message.failed',
            $state === 'queued' => 'message.queued',
            default => 'message.sent',
        }, ['message_id' => $id, 'conversation_id' => $chat]);

        return $id;
    }

    public function nextNumber(): int
    {
        return ++$this->number;
    }

    /** @param array<string, mixed> $row */
    public function ticket(string $local, string $chat, array $row = []): ReportTicket
    {
        return new ReportTicket($this, $chat, $local, $row);
    }

    /**
     * One turn of the assistant, or a classification.
     *
     * @param  array<string, mixed>  $row
     */
    public function decision(string $local, string $chat, string $surface, string $task, ?string $action = null, array $row = []): string
    {
        $id = $this->insert('ai_decisions', $row + ['conversation_id' => $chat, 'surface' => $surface, 'task' => $task, 'provider' => 'fixture', 'model' => 'fixture-model', 'layer_hashes' => '{}', 'action' => $action, 'created_at' => $this->at($local)]);
        $this->event($local, 'ai.decision.logged', ['decision_id' => $id, 'surface' => $surface, 'task' => $task, 'action' => $action, 'error_category' => null]);

        return $id;
    }

    /**
     * One SMS as it ended up. The table writes its times itself (Doc 14, a trigger), which is right for the living system
     * and wrong for an invented past, so the trigger rests for this one row, inside this one transaction.
     *
     * @param  array<string, mixed>  $row
     */
    public function sms(string $local, string $state, array $row): string
    {
        $row += ['id' => (string) Str::uuid7(), 'tenant_id' => $this->tenantId, 'event' => 'ticket_created', 'language' => 'en', 'phone' => '+251900000000', 'lane' => 'sms-transactional', 'state' => $state, 'queued_at' => $this->at($local), 'created_at' => $this->at($local)];
        foreach ($row as $key => $value) {
            $row[$key] = is_array($value) ? json_encode($value, JSON_THROW_ON_ERROR) : $value;
        }
        $owner = DB::connection('pgsql_migrator');
        $owner->transaction(function () use ($owner, $row): void {
            $owner->select("SELECT set_config('app.tenant_id', ?, true)", [$this->tenantId]);
            $owner->statement('ALTER TABLE sms_messages DISABLE TRIGGER sms_messages_states');
            $owner->table('sms_messages')->insert($row);
            $owner->statement('ALTER TABLE sms_messages ENABLE TRIGGER sms_messages_states');
        });
        $this->event($local, 'sms.'.$state, ['sms_message_id' => $row['id'], 'event' => $row['event']]);

        return is_string($row['id']) ? $row['id'] : '';
    }

    /** A rating of a resolution by the AI or a person. */
    public function rating(string $sentAt, string $customerId, ?string $ticketId, ?string $chat, string $by, ?int $score, ?string $answeredAt = null): string
    {
        $survey = $this->insert('surveys', ['ticket_id' => $ticketId, 'customer_id' => $customerId, 'conversation_id' => $chat, 'resolution_event_id' => (string) Str::uuid7(), 'resolver_type' => $by, 'token_hash' => hash('sha256', Str::random(20)), 'channel' => 'telegram', 'sent_at' => $this->at($sentAt), 'expires_at' => $this->at($sentAt.' +7 days'), 'created_at' => $this->at($sentAt)]);
        $this->event($sentAt, 'csat.sent', ['survey_id' => $survey, 'ticket_id' => $ticketId, 'customer_id' => $customerId, 'resolver_type' => $by]);
        if ($score !== null) {
            $this->insert('survey_responses', ['survey_id' => $survey, 'score' => $score, 'responded_at' => $this->at($answeredAt ?? $sentAt), 'created_at' => $this->at($answeredAt ?? $sentAt)]);
            $this->event($answeredAt ?? $sentAt, 'csat.received', ['survey_id' => $survey, 'ticket_id' => $ticketId, 'customer_id' => $customerId, 'score' => $score, 'resolver_type' => $by]);
        }

        return $survey;
    }
}
