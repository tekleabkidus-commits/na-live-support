<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Reports\Query\ReportRange;
use App\Domain\Reports\Registry\FactCatalog;
use App\Domain\Reports\Store\Aggregator;
use App\Domain\Reports\Store\ReportClock;
use App\Domain\Reports\Store\ReportState;
use App\Models\Tenant;
use App\Models\User;
use Closure;
use Database\Seeders\Support\ReportWorld;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/**
 * Doc 15 NFR-01, NFR-04: a company with thirteen months behind it. The facts are written in one go (deriving them one by one
 * is measured elsewhere), and the hours, days and closed months over them are the rows production builds.
 */
final class ReportVolume
{
    public const PEOPLE = 40;

    /** @param list<string> $agents */
    private function __construct(public readonly Tenant $tenant, public readonly User $boss, public readonly ReportWorld $world, public readonly array $agents, public readonly string $busiest) {}

    /** @param Closure(self): void $test */
    public static function run(int $ticketsPerDay, Closure $test): void
    {
        $tenant = createTenant(['created_at' => now()->subDays(420)]);
        activateTenant($tenant);
        bindTenant($tenant);
        Queue::fake();
        $boss = grantAllPermissions(User::factory()->create(['name' => 'Volume Boss']));
        $agents = array_map(static fn (User $user): string => $user->identifier(), User::factory()->count(self::PEOPLE)->create()->all());
        commitFixtures();
        try {
            $world = new ReportWorld($tenant->identifier());
            $desks = array_map(static fn (string $name): array => $world->department($name), ['Payments', 'Bonuses', 'Accounts', 'Games', 'Service']);
            $teams = array_map($world->team(...), ['North', 'South', 'East', 'West', 'Night', 'Weekend']);
            bindTenant($tenant);
            $volume = new self($tenant, $boss, $world, $agents, $desks[0][1]);
            $volume->write($ticketsPerDay, $desks, $teams);
            $volume->count();
            $test($volume);
        } finally {
            cleanupTenants([$tenant->identifier()]);
        }
    }

    public function range(string $preset): ReportRange
    {
        $clock = app(ReportClock::class);

        return ReportRange::preset($preset, $clock->timezone(), new DateTimeImmutable('@'.intdiv($clock->nowUs(), 1_000_000)));
    }

    /**
     * @param  list<array{0: string, 1: string}>  $desks  department and queue
     * @param  list<string>  $teams
     */
    private function write(int $perDay, array $desks, array $teams): void
    {
        $days = 395;
        $from = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify("-{$days} days")->format('Y-m-d H:i:sP');
        $step = 86_400 / $perDay;
        $list = static fn (array $ids): string => '{'.implode(',', $ids).'}';
        // One row per thing that is counted: fact | when, seconds after the opening | value | whose | words of the family | which tickets
        $facts = <<<'SQL'
            ('ticket.created',   0,             1,            false, jsonb_build_object('source', (ARRAY['customer','ai_handoff','agent'])[1 + n % 3]), true),
            ('ticket.open',      0,             1,            false, jsonb_build_object('opened', born), true),
            ('ticket.open',      waited,       -1,            false, jsonb_build_object('opened', born), true),
            ('ticket.open',      waited,        1,            true,  jsonb_build_object('opened', born), true),
            ('ticket.open',      solved,       -1,            true,  jsonb_build_object('opened', born), n % 300 <> 0),
            ('queue.in',         0,             1,            false, '{}', true),
            ('queue.out',        waited,        1,            true,  '{"reason": "assigned"}', true),
            ('queue.wait',       waited,        waited,       true,  '{}', true),
            ('ticket.handled',   replied,       1,            true,  '{}', true),
            ('ticket.first_reply',    replied,  replied,      true,  '{}', true),
            ('ticket.first_reply_bh', replied,  replied / 2,  true,  '{}', true),
            ('ticket.resolved',  solved,        1,            true,  '{"by": "human"}', n % 300 <> 0),
            ('ticket.reopened',  solved + 7200, 1,            true,  '{"by": "human"}', n % 17 = 0),
            ('ticket.resolution',     solved,   solved,       true,  '{"by": "human"}', n % 300 <> 0),
            ('ticket.resolution_bh',  solved,   solved / 2,   true,  '{"by": "human"}', n % 300 <> 0),
            ('ticket.closed',    solved + 9000, 1,            true,  '{}', n % 300 <> 0),
            ('message.in',       0,             1,            false, jsonb_build_object('by', 'customer', 'endpoint', md5('e' || n % 3)::uuid, 'connection', 'k' || n % 4), true),
            ('message.out',      replied,       1,            true,  jsonb_build_object('by', 'agent', 'endpoint', md5('e' || n % 3)::uuid, 'connection', 'k' || n % 4), true),
            ('message.delivered', replied,      1,            true,  jsonb_build_object('by', 'agent', 'endpoint', md5('e' || n % 3)::uuid, 'connection', 'k' || n % 4), n % 31 <> 0),
            ('message.response', replied,       replied,      true,  '{}', true),
            ('agent.active',     replied,       900,          true,  '{}', true),
            ('sla.met',          replied,       1,            true,  jsonb_build_object('stage', 'first_response', 'policy', md5('p' || n % 3)::uuid), n % 9 <> 0),
            ('sla.breached',     replied,       1,            true,  jsonb_build_object('stage', 'first_response', 'policy', md5('p' || n % 3)::uuid), n % 9 = 0),
            ('sla.time_to_breach', replied,     replied,      true,  jsonb_build_object('stage', 'first_response', 'policy', md5('p' || n % 3)::uuid), n % 9 = 0),
            ('sla.elapsed',      replied,       replied,      true,  jsonb_build_object('stage', 'first_response', 'policy', md5('p' || n % 3)::uuid), true),
            ('sla.held',         replied,       replied / 9,  true,  jsonb_build_object('stage', 'first_response', 'policy', md5('p' || n % 3)::uuid), true),
            ('csat.sent',        solved + 60,   1,            true,  '{"by": "human"}', true),
            ('csat.score',       solved + 900,  1 + n % 5,    true,  jsonb_build_object('by', 'human', 'score', 1 + n % 5), n % 2 = 0),
            ('customer.intent',  0,             1,            false, jsonb_build_object('intent', 'topic-' || n % 12), true),
            ('ai.contact',       0,             1,            false, jsonb_build_object('ended', (ARRAY['resolved','handoff','silent'])[1 + n % 3], 'intent', 'topic-' || n % 12, 'endpoint', md5('e' || n % 3)::uuid), true),
            ('ai.resolved',      0,             1,            false, jsonb_build_object('intent', 'topic-' || n % 12, 'endpoint', md5('e' || n % 3)::uuid), n % 3 = 0),
            ('ai.cost',          0,             0.07,         false, jsonb_build_object('task', 't' || n % 4, 'surface', 'chatbot', 'currency', 'ETB', 'provider', 'addis'), true),
            ('sms.sent',         solved,        1,            false, jsonb_build_object('event', 'ticket_resolved', 'state', CASE WHEN n % 12 = 0 THEN 'undelivered' ELSE 'delivered' END, 'country', 'ET', 'gateway', md5('g' || n % 3)::uuid, 'template', md5('x' || n % 8)::uuid), true),
            ('sms.cost',         solved,        0.35,         false, jsonb_build_object('event', 'ticket_resolved', 'country', 'ET', 'gateway', md5('g' || n % 3)::uuid, 'template', md5('x' || n % 8)::uuid, 'currency', 'ETB'), true)
            SQL;
        DB::connection('pgsql_platform')->insert(<<<SQL
            INSERT INTO report_facts (id, tenant_id, fact, source_type, source_id, occurred_at, bucket, value, department_id, queue_id, team_ids, agent_id, channel, language, priority, tags, dims, ticket_id, row_hash)
            SELECT gen_random_uuid(), ?, f.fact, 'ticket', 'volume-' || n, at.t, date_trunc('hour', at.t, ?), f.value, (?::uuid[])[desk], (?::uuid[])[desk],
                   CASE WHEN f.person THEN ARRAY[(?::uuid[])[1 + agent % 6]] ELSE '{}' END, CASE WHEN f.person THEN (?::uuid[])[1 + agent] END,
                   (ARRAY['telegram','telegram','webchat'])[1 + n % 3], (ARRAY['am','en'])[1 + n % 2], (ARRAY['normal','normal','high','urgent','low'])[1 + n % 5],
                   CASE WHEN n % 5 = 0 THEN ARRAY['tag-' || n % 12] ELSE '{}' END, f.dims, gen_random_uuid(), 'volume'
              FROM (SELECT n, 1 + (abs(hashint4(n)) % 9) % 5 AS desk, abs(hashint4(n + 7)) % ? AS agent, ?::timestamptz + n * ? * interval '1 second' AS opened,
                           (?::timestamptz + n * ? * interval '1 second')::date::text AS born, 20 + abs(hashint4(n + 1)) % 900 AS waited, 930 + abs(hashint4(n + 2)) % 2400 AS replied, 3400 + abs(hashint4(n + 3)) % 60000 AS solved
                      FROM generate_series(1, ?) n) ticket
             CROSS JOIN LATERAL (VALUES {$facts}) AS f(fact, after, value, person, dims, holds)
             CROSS JOIN LATERAL (SELECT opened + f.after * interval '1 second' AS t) at
             WHERE f.holds AND at.t < clock_timestamp()
            SQL, [$this->tenant->identifier(), $this->world->zone, $list(array_column($desks, 0)), $list(array_column($desks, 1)), $list($teams), $list($this->agents), self::PEOPLE, $from, $step, $from, $step, $days * $perDay]);
        // The event history those tickets left: the projection of a new event has to find its way through it.
        DB::connection('pgsql_platform')->insert(<<<'SQL'
            INSERT INTO events (id, tenant_id, name, payload, occurred_at)
            SELECT gen_random_uuid(), ?, e.name, jsonb_build_object('tenant_id', ?::text, 'ticket_id', ticket.id, 'actor_type', 'system', 'note', repeat('x', 120)), at.t
              FROM (SELECT gen_random_uuid()::text AS id, ?::timestamptz + n * ? * interval '1 second' AS opened FROM generate_series(1, ?) n) ticket
             CROSS JOIN LATERAL (VALUES ('ticket.created', 0), ('ticket.waiting', 1), ('ticket.assigned', 400), ('ticket.status_changed', 401), ('message.sent', 900), ('ticket.status_changed', 9000), ('ticket.resolved', 9000), ('ticket.closed', 90000)) AS e(name, after)
             CROSS JOIN LATERAL (SELECT opened + e.after * interval '1 second' AS t) at
             WHERE at.t < clock_timestamp()
            SQL, [$this->tenant->identifier(), $this->tenant->identifier(), $from, $step, $days * $perDay]);
        // A database in use knows its tables; these were filled a moment ago.
        DB::connection('pgsql_migrator')->statement('ANALYZE report_facts, events');
    }

    /**
     * Hours, days and closed months in three strokes: the Aggregator builds the same rows a thousand hours at a time, which
     * would be minutes here. sameAsProduction() holds the two against each other.
     */
    private function count(): void
    {
        $zone = $this->world->zone;
        $dims = 'department_id, queue_id, team_ids, agent_id, channel, language, priority, tags, rg, dims';
        /** @var object{at: string} $open */
        $open = DB::selectOne("SELECT date_trunc('month', clock_timestamp(), ?)::text AS at", [$zone]);
        foreach (['hour', 'day', 'month'] as $grain) {
            DB::connection('pgsql_platform')->insert("INSERT INTO reports_aggregates (id, tenant_id, metric, grain, bucket, {$dims}, dims_hash, n, total, lowest, highest, dist)
                SELECT gen_random_uuid(), ?, v.fact, '{$grain}', v.at, {$dims}, md5(row({$dims})::text), sum(v.c), sum(v.c * v.value), min(v.value), max(v.value), CASE WHEN v.fact = ANY(?::text[]) THEN jsonb_object_agg(trim_scale(v.value)::text, v.c) END
                  FROM (SELECT fact, date_trunc('{$grain}', occurred_at, ?) AS at, {$dims}, value, count(*) AS c FROM report_facts WHERE tenant_id = ?".($grain === 'month' ? ' AND occurred_at < ?::timestamptz' : '')." GROUP BY 1, 2, {$dims}, value) v
                 GROUP BY v.fact, v.at, {$dims}", [$this->tenant->identifier(), '{'.implode(',', app(FactCatalog::class)->distributed()).'}', $zone, $this->tenant->identifier(), ...($grain === 'month' ? [$open->at] : [])]);
        }
        app(ReportState::class)->put('months', ['closed_until' => $open->at]);
        app(ReportState::class)->put('filled', ['at_us' => app(ReportClock::class)->nowUs(), 'objects' => 0]);
        commitFixtures();
        bindTenant($this->tenant);
        DB::connection('pgsql_migrator')->statement('ANALYZE reports_aggregates');
    }

    /** Builds a stretch of one fact again with the Aggregator. True when not one stored row is different afterwards. */
    public function sameAsProduction(string $fact, string $from, string $until): bool
    {
        $stored = static fn (): string => (string) DB::scalar("SELECT md5(string_agg(concat_ws('|', grain, bucket, dims_hash, n, trim_scale(total), trim_scale(lowest), trim_scale(highest), dist), ',' ORDER BY grain, bucket, dims_hash)) FROM reports_aggregates WHERE metric = ?", [$fact]);
        $before = $stored();
        DB::transaction(static fn () => app(Aggregator::class)->anew($fact, $from, $until));

        return $before !== '' && $stored() === $before;
    }
}
