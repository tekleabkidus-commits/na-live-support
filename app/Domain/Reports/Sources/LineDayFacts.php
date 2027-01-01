<?php

declare(strict_types=1);

namespace App\Domain\Reports\Sources;

use App\Domain\Reports\Store\Fact;
use App\Domain\Reports\Store\ReportClock;
use App\Domain\Reports\Support\Cast;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * The health history of one line — a connected account or a bot — on one UTC day (Doc 05 FR-29, SS-01): for each hour,
 * how many seconds its state was known and how many of them it did not work. Read from the state events; the running
 * day is derived again every hour. The source is "{account|bot}:{id}@{day}".
 */
final class LineDayFacts implements FactSource
{
    public const TYPE = 'line_day';

    private const WORKS = ['active', 'healthy'];

    public function __construct(private readonly TenantContext $context, private readonly ReportClock $clock) {}

    public function type(): string
    {
        return self::TYPE;
    }

    public function allIdsSql(): string
    {
        return "SELECT l.ref || '@' || d::date::text FROM (
                    SELECT tenant_id, 'account:' || connection_id AS ref, created_at FROM telegram_business_connections
                    UNION ALL SELECT tenant_id, 'bot:' || id::text, created_at FROM telegram_bots) l,
                    generate_series(date_trunc('day', greatest(l.created_at, clock_timestamp() - interval '13 months'), 'UTC'), clock_timestamp(), interval '1 day') d WHERE l.tenant_id = ?";
    }

    public function within(): string
    {
        return " AND d < ?::timestamptz AND d >= ?::timestamptz - interval '1 day'";
    }

    public function facts(string $sourceId): array
    {
        if (preg_match('/^(account|bot):(.+)@(\d{4}-\d{2}-\d{2})$/', $sourceId, $m) !== 1) {
            return [];
        }
        [, $kind, $ref, $day] = $m;
        $start = (int) strtotime($day.' 00:00:00 UTC') * 1_000_000;
        $end = min($start + 86_400_000_000, intdiv($this->clock->nowUs(), 3_600_000_000) * 3_600_000_000); // whole hours only: the running one is counted when it is over
        [$names, $key] = $kind === 'account'
            ? ["('telegram.connection.active', 'telegram.connection.paused', 'telegram.connection.revoked')", 'connection_id']
            : ["('channel.health.changed')", 'channel_ref_id'];
        /** @var list<object{us: int|string, name: string, payload: string}> $changes */
        $changes = DB::select('SELECT name, payload, '.EventTime::us('occurred_at')." AS us FROM events WHERE tenant_id = ? AND name IN {$names} AND payload->>'{$key}' = ? ORDER BY occurred_at, id", [$this->context->tenantId(), $ref]);
        $works = static function (object $change) use ($kind): bool {
            /** @var object{name: string, payload: string} $change */
            return in_array($kind === 'account' ? substr($change->name, strlen('telegram.connection.')) : (string) Cast::str(Cast::map($change->payload)['status'] ?? null), self::WORKS, true);
        };
        $spans = [];
        $state = $this->before($kind, $ref, $changes === [] ? null : $works($changes[0]));
        foreach ($changes as $change) {
            if ((int) $change->us >= $end) {
                break;
            }
            if ($state !== null) {
                $spans[] = [$state['from'], (int) $change->us, $state['works']];
            }
            $state = ['from' => (int) $change->us, 'works' => $works($change)];
        }
        if ($state !== null) {
            $spans[] = [$state['from'], $end, $state['works']];
        }

        $dims = $kind === 'account' ? ['connection' => $ref] : ['endpoint' => $ref];
        $facts = [];
        for ($hour = $start; $hour < $end; $hour += 3_600_000_000) {
            $known = $down = 0;
            foreach ($spans as [$from, $until, $works]) {
                $seconds = max(0, min($until, $hour + 3_600_000_000, $end) - max($from, $hour)) / 1_000_000;
                $known += $seconds;
                $down += $works ? 0 : $seconds;
            }
            if ($known > 0) {
                $facts[] = new Fact('line.known', $hour, round($known), dims: $dims + ['line' => $kind], refType: $kind, refId: $ref);
            }
            if ($down > 0) {
                $facts[] = new Fact('line.down', $hour, round($down), dims: $dims + ['line' => $kind], refType: $kind, refId: $ref);
            }
        }

        return $facts;
    }

    /**
     * How the line stood before the first change that is still known. Events are kept for thirteen months, and the line that
     * never fails is the one without any.
     *
     * @param  bool|null  $first  how it stood after that first change; null when there is none
     * @return array{from: int, works: bool}|null null when nothing is known
     */
    private function before(string $kind, string $ref, ?bool $first): ?array
    {
        /** @var object{us: int|string, state: string}|null $line */
        $line = $kind === 'account'
            ? DB::selectOne('SELECT '.EventTime::us('created_at').' AS us, state FROM telegram_business_connections WHERE tenant_id = ? AND connection_id = ?', [$this->context->tenantId(), $ref])
            : DB::selectOne('SELECT '.EventTime::us('created_at').' AS us, health_status AS state FROM telegram_bots WHERE tenant_id = ? AND id::text = ?', [$this->context->tenantId(), $ref]);
        if ($line === null || $line->state === 'pending') {
            return null;
        }
        $from = (int) $line->us;
        if ($first === null) {
            return ['from' => $from, 'works' => in_array($line->state, self::WORKS, true)]; // nothing has changed for as long as we know
        }
        if ($from < $this->clock->historyBeginsUs()) {
            return ['from' => $from, 'works' => ! $first]; // older changes are gone; a change is only told when there is one
        }

        return $kind === 'bot' ? ['from' => $from, 'works' => true] : null; // a bot begins well; an account begins with its first event
    }
}
