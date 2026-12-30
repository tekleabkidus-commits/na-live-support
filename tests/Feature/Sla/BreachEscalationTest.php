<?php

declare(strict_types=1);

use App\Domain\Org\Seeding\OrganizationSeeder;
use App\Domain\Sla\Instances\InstanceArmer;
use App\Domain\Sla\Instances\StageLifecycle;
use App\Domain\Sla\Policies\PolicyWriter;
use App\Domain\Sla\Timers\SlaTimers;
use App\Domain\Sla\Timers\SlaTimerSweep;
use App\Domain\Tickets\Guards\Move;
use App\Domain\Tickets\Placement\PlaceInQueue;
use App\Domain\Tickets\Transitions\TicketStatus;
use App\Domain\Tickets\Transitions\TicketTransitionService;
use App\Domain\Tickets\Transitions\TransitionContext;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Tenancy\RlsSession;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/*
| Doc 12 FR-08, "breach escalation hook": on a breach the ticket is escalated by itself, through the one system door
| of Doc 06 FR-23, with the reason written in the policy. Once per breach. Status only: the ticket stays where it sits.
*/

afterEach(function (): void {
    cleanupTenants(BreachScenes::$tenants);
    BreachScenes::$tenants = [];
});

/** The companies that a test has committed. */
final class BreachScenes
{
    /** @var list<string> */
    public static array $tenants = [];
}

/**
 * A ticket whose first-response target was missed ten minutes ago, under a policy with this hook. Committed.
 *
 * @return array{tenant: App\Models\Tenant, ticket: string, stage: string, instance: string}
 */
function breachedTicket(mixed $hook, string $status = 'open', ?callable $place = null): array
{
    [$tenant, , $ticket] = ticketFixture($status);
    if ($place !== null) {
        $place($ticket);
    }
    app(PolicyWriter::class)->create([
        'name' => 'Fixture', 'match_conditions' => [], 'clock_mode' => 'calendar',
        'targets' => ['normal' => ['first_response_s' => 60, 'resolution_s' => 86400]], 'breach_escalation' => $hook,
    ], (string) Str::uuid7());
    app(InstanceArmer::class)->armForTicket($ticket->identifier(), publishTicketCreated($tenant, $ticket));
    $instance = (string) DB::table('sla_instances')->where('ticket_id', $ticket->identifier())->value('id');
    BreachScenes::$tenants[] = $tenant->identifier();
    commitFixtures();
    DB::connection('pgsql_migrator')->statement("SELECT set_config('app.tenant_id', ?, false)", [$tenant->identifier()]);
    DB::connection('pgsql_migrator')->table('sla_instance_stages')->where('instance_id', $instance)->where('stage', 'first_response')
        ->update(['clock_start_at' => DB::raw("clock_timestamp() - interval '10 minutes'")]);
    app(StageLifecycle::class)->recomputeTicket($ticket->identifier());

    return [
        'tenant' => $tenant, 'ticket' => $ticket->identifier(), 'instance' => $instance,
        'stage' => (string) DB::table('sla_instance_stages')->where('instance_id', $instance)->where('stage', 'first_response')->value('id'),
    ];
}

function sweepBreaches(array $scene): void
{
    app(TenantContext::class)->clear();
    app(RlsSession::class)->clear();
    app(SlaTimerSweep::class)->sweep();
    bindTenant($scene['tenant']);
}

/** @return array{status: string, breached: bool, breaches: int, escalations: int, audits: int} */
function breachResult(array $scene): array
{
    return [
        'status' => (string) DB::table('tickets')->where('id', $scene['ticket'])->value('status'),
        'breached' => (bool) DB::table('sla_instance_stages')->where('id', $scene['stage'])->value('breached'),
        'breaches' => DB::table('outbox')->where('name', 'sla.breached')->count(),
        'escalations' => DB::table('outbox')->where('name', 'ticket.escalated')->count(),
        'audits' => DB::table('audit_log')->where('action_key', 'ticket.escalated')->where('entity_id', $scene['ticket'])->count(),
    ];
}

const BREACH_HOOK = ['path' => 'supervisor_review', 'reason' => 'SLA breached — {stage} target missed'];

it('FR-08: a breach escalates an open ticket once, with the reason of the policy, an event and an audit entry', function (string $path): void {
    $scene = breachedTicket(['path' => $path] + BREACH_HOOK);
    sweepBreaches($scene);

    $once = ['status' => 'escalated', 'breached' => true, 'breaches' => 1, 'escalations' => 1, 'audits' => 1];
    expect(breachResult($scene))->toBe($once);
    $escalation = json_decode((string) DB::table('tickets')->where('id', $scene['ticket'])->value('escalation'), true);
    expect($escalation)->toMatchArray(['path' => 'supervisor_review', 'target' => null, 'by' => 'system', 'reason' => 'SLA breached — First response target missed']);

    // The same candidate a second time.
    Redis::connection('durable')->zadd(SlaTimers::ZSET, 1, $scene['stage']);
    sweepBreaches($scene);
    expect(breachResult($scene))->toBe($once);
})->with(['as the page saves it' => ['supervisor_review'], 'as earlier policies carry it' => ['ticket.escalate']]);

it('two sweeps that meet on one breach fire it and escalate once', function (): void {
    $scene = breachedTicket(BREACH_HOOK);
    // The other sweep is first: it takes the breach after this one has read the row and before this one writes it.
    $reads = 0;
    DB::listen(function ($query) use (&$reads, $scene): void {
        if ($query->connectionName === 'pgsql' && str_starts_with($query->sql, 'select * from "sla_instance_stages" where "id"') && ++$reads === 2) {
            DB::connection('pgsql_migrator')->table('sla_instance_stages')->where('id', $scene['stage'])->update(['breached' => true]);
        }
    });
    sweepBreaches($scene);

    expect($reads)->toBeGreaterThanOrEqual(2)
        ->and(breachResult($scene))->toBe(['status' => 'open', 'breached' => true, 'breaches' => 0, 'escalations' => 0, 'audits' => 0]);
});

it('without the hook a breach is a breach and nothing more', function (): void {
    $scene = breachedTicket(null);
    sweepBreaches($scene);
    expect(breachResult($scene))->toBe(['status' => 'open', 'breached' => true, 'breaches' => 1, 'escalations' => 0, 'audits' => 0]);
});

it('Doc 06 FR-04: a status that has no way to "escalated" stays, and the breach still counts', function (string $status): void {
    $scene = breachedTicket(BREACH_HOOK, $status);
    sweepBreaches($scene);
    expect(breachResult($scene))->toBe(['status' => $status, 'breached' => true, 'breaches' => 1, 'escalations' => 0, 'audits' => 0])
        ->and(DB::table('tickets')->where('id', $scene['ticket'])->value('escalation'))->toBeNull();
})->with(['new', 'escalated']);

it('a ticket that was new at the breach is not escalated by the same breach when it is opened later', function (): void {
    $scene = breachedTicket(BREACH_HOOK, 'new');
    sweepBreaches($scene);
    app(TicketTransitionService::class)->transition(Ticket::query()->findOrFail($scene['ticket']), TicketStatus::Open, TransitionContext::system());
    Redis::connection('durable')->zadd(SlaTimers::ZSET, 1, $scene['stage']);
    sweepBreaches($scene);
    expect(breachResult($scene))->toBe(['status' => 'open', 'breached' => true, 'breaches' => 1, 'escalations' => 0, 'audits' => 0]);
});

it('a hook of an earlier policy whose reason is too short changes nothing on the ticket', function (): void {
    $scene = breachedTicket(BREACH_HOOK);
    DB::connection('pgsql_migrator')->update("UPDATE sla_instances SET policy_snapshot = jsonb_set(policy_snapshot::jsonb, '{breach_escalation,reason}', '\"short\"') WHERE id = ?", [$scene['instance']]);
    sweepBreaches($scene);
    expect(breachResult($scene))->toBe(['status' => 'open', 'breached' => true, 'breaches' => 1, 'escalations' => 0, 'audits' => 0])
        ->and(DB::table('tickets')->where('id', $scene['ticket'])->value('escalation'))->toBeNull();
});

it('N-11: a ticket in the responsible-gambling queue is escalated where it sits', function (): void {
    $agent = null;
    $scene = breachedTicket(BREACH_HOOK, 'open', function (Ticket $ticket) use (&$agent): void {
        app(OrganizationSeeder::class)->seed();
        app(PlaceInQueue::class)->place($ticket, (string) DB::table('queues')->where('is_rg', true)->value('id'), null, 'fixture', Move::RoutingRun);
        $agent = User::factory()->create();
        DB::table('tickets')->where('id', $ticket->identifier())->update(['assignee_id' => $agent->identifier()]);
        DB::table('customers')->where('id', $ticket->customer_id)->update(['rg_flag' => true]);
    });
    $where = fn (): array => (array) DB::table('tickets')->join('queues', 'queues.id', '=', 'tickets.queue_id')->where('tickets.id', $scene['ticket'])
        ->first(['tickets.queue_id', 'tickets.department_id', 'tickets.assignee_id', 'queues.is_rg']);
    $before = $where();
    expect($before)->toMatchArray(['is_rg' => true, 'assignee_id' => $agent->identifier()]);

    sweepBreaches($scene);

    expect(breachResult($scene)['status'])->toBe('escalated')->and($where())->toBe($before);
});

it('a policy saves one of the two paths and a reason of ten characters, and nothing else', function (): void {
    [$tenant] = ticketFixture();
    activateTenant($tenant);
    $actor = grantAllPermissions(ticketActor([]));
    $save = function (string $address, mixed $hook) use ($tenant, $actor) {
        $answer = $this->actingAs($actor, 'staff')->postJson('https://localhost/admin/workflow/sla/policies'.$address, ['name' => 'Fixture', 'clock_mode' => 'calendar', 'targets' => ['urgent' => ['first_response_s' => 600]], 'breach_escalation' => $hook]);
        bindTenant($tenant);

        return $answer;
    };
    $save('', BREACH_HOOK)->assertOk();
    $own = '/'.DB::table('sla_policies')->value('id');

    foreach (['', $own] as $address) {
        foreach ([BREACH_HOOK + ['target_id' => (string) Str::uuid7()], ['path' => 'department:'.Str::uuid7()] + BREACH_HOOK, ['path' => 'supervisor_review'], 'supervisor_review'] as $bad) {
            $save($address, $bad)->assertStatus(422)->assertJsonPath('detail', 'a breach escalation is a path and a reason (FR-08)');
        }
        $save($address, ['reason' => '  short  '] + BREACH_HOOK)->assertStatus(422)->assertJsonPath('detail', 'the escalation reason needs at least 10 characters (Doc 06 FR-23)');
        $save($address, null)->assertOk();
        $save($address, ['path' => 'ticket.escalate'] + BREACH_HOOK)->assertOk();
    }
});

it('FR-10: one timer that cannot be handled does not stop the others, stays due, and the run says so', function (): void {
    $broken = breachedTicket(BREACH_HOOK);
    $good = breachedTicket(BREACH_HOOK);
    // Its clock has a time zone that does not exist. It is due first.
    DB::connection('pgsql_migrator')->statement("SELECT set_config('app.tenant_id', ?, false)", [$broken['tenant']->identifier()]);
    $changed = DB::connection('pgsql_migrator')->table('sla_instances')->where('id', $broken['instance'])->update([
        'calendar_snapshot' => json_encode(['timezone' => 'Fixture/Nowhere', 'weekdays' => (object) [], 'holidays' => []]),
    ]);
    expect($changed)->toBe(1);
    $lane = Redis::connection('durable');
    $lane->zadd(SlaTimers::ZSET, 1, $broken['stage']);
    $lane->zadd(SlaTimers::ZSET, 2, $good['stage']);
    app(TenantContext::class)->clear();
    app(RlsSession::class)->clear();
    Log::spy();

    $this->artisan('sla:timers-sweep')->expectsOutputToContain('1 timers failed')->assertExitCode(1);

    bindTenant($good['tenant']);
    expect(breachResult($good))->toBe(['status' => 'escalated', 'breached' => true, 'breaches' => 1, 'escalations' => 1, 'audits' => 1]);
    bindTenant($broken['tenant']);
    expect(breachResult($broken))->toBe(['status' => 'open', 'breached' => false, 'breaches' => 0, 'escalations' => 0, 'audits' => 0])
        ->and($lane->zscore(SlaTimers::ZSET, $broken['stage']))->not->toBeFalse();
    Log::shouldHaveReceived('error')->withArgs(static fn (string $text, array $with): bool => $with['metric'] === 'sla.timer_failed' && $with['stage_id'] === $broken['stage'])->once();
});

it('FR-10: two runs at the same time, each a process of its own: the warning and the breach are told once', function (): void {
    $scene = breachedTicket(BREACH_HOOK);
    // Both have read the row as "not warned" and wait for it.
    $gate = DB::connection('pgsql_platform');
    $gate->beginTransaction();
    $gate->table('sla_instance_stages')->where('id', $scene['stage'])->lockForUpdate()->first();
    $runs = [];
    try {
        for ($i = 0; $i < 2; $i++) {
            $runs[] = $run = new Process([PHP_BINARY, 'tests/Support/sla-sweep-now.php'], base_path(), timeout: 60);
            $run->start();
        }
        $waiting = 0;
        for ($i = 0; $i < 200 && $waiting < 2; $i++) {
            usleep(100_000);
            $waiting = (int) DB::connection('pgsql_migrator')->scalar('SELECT count(DISTINCT pid) FROM pg_locks WHERE NOT granted AND pid IN (SELECT pid FROM pg_stat_activity WHERE datname = current_database())');
        }
        expect($waiting)->toBe(2, 'the two runs did not meet: '.implode('', array_map(static fn (Process $run): string => $run->getOutput().$run->getErrorOutput(), $runs)));
    } finally {
        $gate->rollBack();
        foreach ($runs as $run) {
            $run->wait();
        }
    }

    $did = array_map(static fn (Process $run): array => json_decode($run->getOutput(), true, 8, JSON_THROW_ON_ERROR), $runs);
    bindTenant($scene['tenant']);
    expect(array_sum(array_column($did, 'warned')))->toBe(1)
        ->and(array_sum(array_column($did, 'breached')))->toBe(1)
        ->and(DB::table('outbox')->where('name', 'sla.warned')->count())->toBe(1)
        ->and(breachResult($scene))->toBe(['status' => 'escalated', 'breached' => true, 'breaches' => 1, 'escalations' => 1, 'audits' => 1]);
});
