<?php

declare(strict_types=1);

namespace App\Domain\Reports\Query;

use App\Domain\Reports\Registry\Dimensions;
use App\Domain\Reports\Registry\FactCatalog;
use App\Domain\Reports\Registry\Measure;
use App\Domain\Reports\Registry\Metric;
use App\Domain\Reports\Registry\MetricRegistry;
use App\Domain\Reports\Support\Cast;
use App\Domain\Sms\Support\PhoneMask;
use App\Domain\Tickets\Storage\TicketScope;
use App\Models\User;
use App\Support\Rbac\CapabilityMapProvider;
use App\Support\Tenancy\TenantContext;
use DateTimeInterface;
use Generator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * FR-08 / BR-06: the things a number was counted from. It reads the facts with the SAME conditions as MetricQuery — range,
 * formula, filters, scope — so the list has exactly as many lines as the number says.
 *
 * A rate has two lists, `of` and `per`. A line whose ticket lies outside the viewer's ticket scope stays in the list, or
 * the count would lie, but it says no more than "a ticket in Payments" (SEC-05). Agent names need the right to people's
 * figures; without it the column is absent (SEC-02).
 */
final class DrillDown
{
    public const CAP = 10_000;

    public const PAGE = 50;

    /** The year 2100 in microseconds: a made-up cursor beyond it would overflow the database's clock. */
    private const LAST_US = 4_102_444_800_000_000;

    public function __construct(
        private readonly TenantContext $context,
        private readonly MetricRegistry $registry,
        private readonly MetricQuery $query,
        private readonly FactCatalog $facts,
        private readonly Names $names,
        private readonly TicketScope $tickets,
        private readonly CapabilityMapProvider $maps,
    ) {}

    /**
     * @param  'value'|'of'|'per'  $side
     * @return array{list: string, total: int, capped: bool, cap: int, agents: bool, value_unit: ?string, rows: list<array<string, mixed>>, next: ?string}
     */
    public function page(string $key, string $side, ReportRange $range, ReportFilters $filters, ReportViewer $viewer, User $user, string $language, ?string $cursor = null, int $size = self::PAGE): array
    {
        [$metric, $measure] = $this->pick($key, $side);
        [$plain, $clock] = $filters->withoutClock();
        $this->query->permit($metric, [], $plain, $viewer);
        $list = $this->facts->listOf($measure->fact);
        $base = $this->base($metric, $measure, $range, $plain, $viewer)->append($this->clock($clock, $range));

        $count = (new Sql)->add('SELECT count(*) AS n FROM (SELECT 1 ')->append($base)->add(' LIMIT ?) q', self::CAP + 1);
        /** @var object{n: int|string} $row */
        $row = DB::selectOne($count->text, $count->bindings);
        $total = (int) $row->n;
        [$offset, $after] = $this->cursor($cursor);
        $rows = $offset >= self::CAP ? [] : $this->read($base, $after, min($size, self::CAP - $offset) + 1);
        $more = count($rows) > $size && $offset + $size < self::CAP;
        $rows = array_slice($rows, 0, $size);
        $last = $rows === [] ? null : $rows[count($rows) - 1];

        return [
            'list' => $list,
            'total' => min($total, self::CAP),
            'capped' => $total > self::CAP,
            'cap' => self::CAP,
            'agents' => $viewer->seesPeople,
            'value_unit' => $this->valueUnit($metric, $measure),
            'rows' => $this->dress($rows, $list, $viewer, $user, $language),
            'next' => $more && $last !== null ? base64_encode(json_encode([$offset + $size, $last->us, $last->id], JSON_THROW_ON_ERROR)) : null,
        ];
    }

    /**
     * The whole set, without the cap, for an export (EC-07) — a thousand at a time.
     *
     * @param  'value'|'of'|'per'  $side
     * @return Generator<int, array<string, mixed>>
     */
    public function all(string $key, string $side, ReportRange $range, ReportFilters $filters, ReportViewer $viewer, User $user, string $language): Generator
    {
        [$metric, $measure] = $this->pick($key, $side);
        [$plain, $clock] = $filters->withoutClock();
        $this->query->permit($metric, [], $plain, $viewer);
        $list = $this->facts->listOf($measure->fact);
        $base = $this->base($metric, $measure, $range, $plain, $viewer)->append($this->clock($clock, $range));
        $after = null;
        do {
            $rows = $this->read($base, $after, 1000);
            foreach ($this->dress($rows, $list, $viewer, $user, $language) as $row) {
                yield $row;
            }
            $last = $rows === [] ? null : $rows[count($rows) - 1];
            $after = $last === null ? null : [$last->us, $last->id];
        } while (count($rows) === 1000);
    }

    /** @return array{0: Metric, 1: Measure} */
    private function pick(string $key, string $side): array
    {
        $metric = $this->registry->get($key);
        $rate = ! in_array($metric->kind, ['value', 'per_day', 'pace', 'live', ...Metric::ONE_LIST], true);

        return [$metric, $rate && $side === 'per' && $metric->per !== null ? $metric->per : $metric->of];
    }

    private function base(Metric $metric, Measure $measure, ReportRange $range, ReportFilters $filters, ReportViewer $viewer): Sql
    {
        $running = $measure->op === 'running';
        $sql = (new Sql)->add('FROM report_facts f WHERE f.tenant_id = ? AND f.fact = ? AND f.occurred_at < ?::timestamptz', $this->context->tenantId(), $measure->fact, $range->end->format(DateTimeInterface::ATOM));
        if (! $running) {
            $sql->add(' AND f.occurred_at >= ?::timestamptz', $range->start->format(DateTimeInterface::ATOM));
        }
        foreach ($measure->where as $name => $wanted) {
            $values = array_map(static fn (string|int|bool $value): string => is_bool($value) ? ($value ? 'true' : 'false') : (string) $value, is_array($wanted) ? $wanted : [$wanted]);
            $sql->append(MetricQuery::matches($name, $values, 'f'));
        }
        foreach ($filters->chosen as $name => $values) {
            if ($name === 'currency' && ! in_array($measure->fact, Dimensions::MONEY, true)) {
                continue;
            }
            $sql->append(MetricQuery::matches($name, $values, 'f'));
        }
        $sql->append(MetricQuery::scope($viewer, 'f'));
        if (in_array($metric->kind, Metric::ONE_LIST, true)) {
            $sql->add(' AND f.agent_id IS NOT NULL');   // the work of people: a ticket nobody holds takes no room
        }
        if ($running) {
            // Open at the end of the range: it came in and nothing later of the same thing, under the same conditions, took it out.
            // Whatever has left as often as it came is out first, in one pass: thirteen months of finished work are not asked one by one (NFR-04).
            $end = $range->end->format(DateTimeInterface::ATOM);
            $source = $this->facts->sourceOf($measure->fact);
            $open = Cast::strings(array_column(DB::select('SELECT source_id FROM report_facts WHERE tenant_id = ? AND fact = ? AND occurred_at < ?::timestamptz GROUP BY source_id HAVING sum(value) > 0', [$this->context->tenantId(), $measure->fact, $end]), 'source_id'));
            $sql->add(' AND f.source_type = ? AND f.source_id = ANY(?::text[])', $source, Cast::toPgArray($open))
                ->add(' AND f.value > 0 AND NOT EXISTS (SELECT 1 FROM report_facts g WHERE g.tenant_id = f.tenant_id AND g.source_type = f.source_type AND g.source_id = f.source_id AND g.fact = f.fact AND g.value < 0 AND g.occurred_at >= f.occurred_at AND g.occurred_at < ?::timestamptz
                         AND g.team_ids = f.team_ids AND g.agent_id IS NOT DISTINCT FROM f.agent_id AND g.queue_id IS NOT DISTINCT FROM f.queue_id AND g.department_id IS NOT DISTINCT FROM f.department_id AND g.priority IS NOT DISTINCT FROM f.priority)', $end);
        }

        return $sql;
    }

    /**
     * The cell of a heat map or the point of an hourly line, by the same expressions the heat map is grouped with.
     *
     * @param  array<string, list<string>>  $clock
     */
    private function clock(array $clock, ReportRange $range): Sql
    {
        $sql = new Sql;
        if (isset($clock['weekday'])) {
            $sql->add(' AND extract(isodow from f.bucket AT TIME ZONE ?)::int = ANY(?::int[])', $range->zone->getName(), Cast::toPgArray($clock['weekday']));
        }
        if (isset($clock['hour'])) {
            $sql->add(' AND extract(hour from f.bucket AT TIME ZONE ?)::int = ANY(?::int[])', $range->zone->getName(), Cast::toPgArray($clock['hour']));
        }
        if (isset($clock['moment'])) {
            $sql->add(' AND f.bucket = ANY(?::timestamptz[])', Cast::toPgArray($clock['moment']));
        }

        return $sql;
    }

    /**
     * @param  array{0: int, 1: string}|null  $after
     * @return list<object{id: string, us: int, value: string, ticket_id: ?string, conversation_id: ?string, ref_type: ?string, ref_id: ?string, department_id: ?string, queue_id: ?string, agent_id: ?string, channel: ?string, dims: string}>
     */
    private function read(Sql $base, ?array $after, int $limit): array
    {
        $sql = (new Sql)->add('SELECT f.id, (extract(epoch from f.occurred_at) * 1000000)::bigint AS us, f.value, f.ticket_id, f.conversation_id, f.ref_type, f.ref_id, f.department_id, f.queue_id, f.agent_id, f.channel, f.dims ')->append($base);
        if ($after !== null) {
            $sql->add(" AND (f.occurred_at, f.id) < ('epoch'::timestamptz + ? * interval '1 microsecond', ?::uuid)", $after[0], $after[1]);
        }
        $sql->add(' ORDER BY f.occurred_at DESC, f.id DESC LIMIT ?', $limit);

        /** @var list<object{id: string, us: int, value: string, ticket_id: ?string, conversation_id: ?string, ref_type: ?string, ref_id: ?string, department_id: ?string, queue_id: ?string, agent_id: ?string, channel: ?string, dims: string}> */
        return DB::select($sql->text, $sql->bindings);
    }

    /**
     * @param  list<object{id: string, us: int, value: string, ticket_id: ?string, conversation_id: ?string, ref_type: ?string, ref_id: ?string, department_id: ?string, queue_id: ?string, agent_id: ?string, channel: ?string, dims: string}>  $rows
     * @return list<array<string, mixed>>
     */
    private function dress(array $rows, string $list, ReportViewer $viewer, User $user, string $language): array
    {
        if ($rows === []) {
            return [];
        }
        $ticketIds = array_values(array_unique(array_filter(array_map(static fn (object $row): ?string => $row->ticket_id, $rows))));
        // What the inbox would open for this person, and nothing else: the right to tickets and their ticket scope.
        $may = $this->maps->mapFor($user);
        $opens = $may->allows('tickets.view');
        $visible = array_fill_keys($opens ? $this->tickets->visibleIds($user, $ticketIds) : [], true);
        $tickets = $this->ticketsOf(array_keys($visible));
        $departments = $this->names->of('department', array_map(static fn (object $row): ?string => $row->department_id, $rows), $viewer, $language);
        $queues = $this->names->of('queue', array_map(static fn (object $row): ?string => $row->queue_id, $rows), $viewer, $language);
        $agents = $this->names->of('agent', array_map(static fn (object $row): ?string => $row->agent_id, $rows), $viewer, $language);
        $sms = $list === 'sms' ? $this->smsOf(array_values(array_filter(array_map(static fn (object $row): ?string => $row->ref_id, $rows)))) : [];
        $chatIds = $opens && in_array($list, ['conversation', 'message'], true) ? array_values(array_unique(array_filter(array_map(static fn (object $row): ?string => $row->conversation_id, $rows)))) : [];
        $open = array_fill_keys($this->openChats($user, $chatIds), true);
        // A chat the AI settled alone has no ticket and no page in the inbox; whoever sees every ticket still reads whose it was.
        $chats = $this->chatsOf($may->scopeFor('tickets') === 'All' ? $chatIds : array_keys($open), $open);

        $out = [];
        foreach ($rows as $row) {
            $ticket = $row->ticket_id === null ? null : ($tickets[$row->ticket_id] ?? null);
            $chat = $row->conversation_id === null ? null : ($chats[$row->conversation_id] ?? null);
            $line = [
                'id' => $row->id, 'at_us' => $row->us, 'value' => (float) $row->value,
                'ticket' => $ticket, 'hidden' => $row->ticket_id !== null && $ticket === null,
                'department' => $row->department_id === null ? null : ($departments[$row->department_id]['label'] ?? null),
                'queue' => $row->queue_id === null ? null : ($queues[$row->queue_id]['label'] ?? null),
                'channel' => $row->channel,
                'chat' => $row->ticket_id !== null && $ticket === null ? null : $chat,
                'details' => $this->details(Cast::map($row->dims), $viewer, $language),
            ];
            if ($viewer->seesPeople || $viewer->scope === 'Own') {
                $line['agent'] = $row->agent_id === null ? null : ($agents[$row->agent_id]['label'] ?? null);
            }
            if ($sms !== [] && $row->ref_id !== null) {
                $line['sms'] = $sms[$row->ref_id] ?? null;
            }
            $out[] = $line;
        }

        return $out;
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, array<string, mixed>>
     */
    private function ticketsOf(array $ids): array
    {
        $out = [];
        /** @var object{id: string, number: int|string, subject: ?string, status: string, priority: string, customer: ?string, merged: ?string, conversation_id: string} $row */
        foreach (DB::select('SELECT t.id, t.number, t.subject, t.status, t.priority, t.conversation_id, coalesce(c.display_name, c.username) AS customer, (SELECT m.number::text FROM tickets m WHERE m.id = t.merged_into) AS merged
               FROM tickets t LEFT JOIN customers c ON c.id = t.customer_id WHERE t.id = ANY(?::uuid[])', [Cast::toPgArray($ids)]) as $row) {
            $out[$row->id] = ['id' => $row->id, 'number' => (int) $row->number, 'subject' => $row->subject, 'status' => $row->status, 'priority' => $row->priority, 'customer' => $row->customer, 'merged_into' => $row->merged, 'conversation_id' => $row->conversation_id];
        }

        return $out;
    }

    /**
     * The chats whose page opens for this person: the inbox asks for a ticket of the chat in their scope (Doc 07 BR-03).
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    private function openChats(User $user, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return array_values(array_unique(Cast::strings($this->tickets->query($user)->whereIn('conversation_id', $ids)->pluck('conversation_id')->all())));
    }

    /**
     * @param  list<string>  $ids
     * @param  array<string, true>  $open
     * @return array<string, array{id: string, channel: string, customer: ?string, open: bool}>
     */
    private function chatsOf(array $ids, array $open): array
    {
        $out = [];
        if ($ids === []) {
            return $out;
        }
        /** @var object{id: string, channel: string, customer: ?string} $row */
        foreach (DB::select('SELECT c.id, c.channel, coalesce(u.display_name, u.username) AS customer FROM conversations c LEFT JOIN customers u ON u.id = c.customer_id WHERE c.id = ANY(?::uuid[])', [Cast::toPgArray($ids)]) as $row) {
            $out[$row->id] = ['id' => $row->id, 'channel' => $row->channel, 'customer' => $row->customer, 'open' => isset($open[$row->id])];
        }

        return $out;
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, array{phone: string, state: string, template: ?string, gateway: ?string}>
     */
    private function smsOf(array $ids): array
    {
        $out = [];
        /** @var object{id: string, phone: string, state: string, template: ?string, gateway: ?string} $row */
        foreach (DB::select('SELECT s.id, s.phone, s.state, t.name AS template, g.name AS gateway FROM sms_messages s LEFT JOIN sms_templates t ON t.id = s.template_id LEFT JOIN sms_gateways g ON g.id = s.gateway_id WHERE s.id = ANY(?::uuid[])', [Cast::toPgArray($ids)]) as $row) {
            $out[$row->id] = ['phone' => PhoneMask::display($row->phone), 'state' => $row->state, 'template' => $row->template, 'gateway' => $row->gateway];
        }

        return $out;
    }

    /**
     * What else was true of it, in words: the stage, the reason, the article …
     *
     * @param  array<string, mixed>  $dims
     * @return list<array{dimension: string, label: string, value: string}>
     */
    private function details(array $dims, ReportViewer $viewer, string $language): array
    {
        $out = [];
        foreach ($dims as $dimension => $value) {
            if (! isset(Dimensions::FAMILY[$dimension]) || ! is_scalar($value) || in_array($dimension, ['opened', 'currency'], true)) {
                continue;
            }
            $id = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
            $label = __('reports.dimension.'.$dimension);
            $out[] = ['dimension' => $dimension, 'label' => is_string($label) ? $label : $dimension, 'value' => $this->names->of($dimension, [$id], $viewer, $language)[$id]['label'] ?? $id];
        }

        return $out;
    }

    private function valueUnit(Metric $metric, Measure $measure): ?string
    {
        return match (true) {
            in_array($measure->op, ['count', 'running'], true) => null,
            $metric->unit === 'percent' || $metric->unit === 'ratio' => str_contains($measure->fact, 'cost') ? 'money' : 'seconds',
            default => $metric->unit,
        };
    }

    /** @return array{0: int, 1: array{0: int, 1: string}|null} */
    private function cursor(?string $cursor): array
    {
        $given = $cursor === null ? null : json_decode((string) base64_decode($cursor, true), true);
        if (! is_array($given) || ! is_int($given[0] ?? null) || ! is_int($given[1] ?? null) || ! is_string($given[2] ?? null) || ! Str::isUuid($given[2]) || abs($given[1]) > self::LAST_US) {
            return [0, null];
        }

        return [max(0, $given[0]), [$given[1], $given[2]]];
    }
}
