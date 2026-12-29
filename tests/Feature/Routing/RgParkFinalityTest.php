<?php

declare(strict_types=1);

use App\Domain\Inbox\Status\AgentStatus;
use App\Domain\Org\Seeding\OrganizationSeeder;
use App\Domain\Org\Structure\QueueWriter;
use App\Domain\Routing\Dispatch\QueueDispatcher;
use App\Domain\Routing\Pipeline\RoutingPipeline;
use App\Domain\Routing\Strategies\AssignmentStrategy;
use App\Domain\Tickets\Creation\CreateTicket;
use App\Domain\Tickets\Creation\NewTicket;
use App\Domain\Tickets\Creation\TicketSource;
use App\Models\Ticket;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/*
|--------------------------------------------------------------------------
| CLAUDE.md N-11 / Doc 11 BR-02 / FS-04 — PARKING NEVER DIVERTS AN RG TICKET (ADR 0036)
|--------------------------------------------------------------------------
| FS-04 parks a ticket whose routing run threw. Before this repair park() always moved the
| ticket to the tenant default queue — out of the is_rg queue too. These tests break the
| engine at the POSITION step (the database read of the queue's priority rules fails) and
| at the ASSIGNMENT step (the strategy throws), for a ticket ALREADY in the RG queue
| (re-routed by the dispatcher) and for a NEW RG ticket, and prove a normal ticket still
| parks in the default exactly as before. "Is this the RG queue" is queues.is_rg only.
*/

/** @return array{admin: App\Models\User, rg: string, rgDepartment: string, general: string, payments: string, paymentsQueue: string} */
function rgParkScene(): array
{
    createTenant();
    app(OrganizationSeeder::class)->seed();   // the FR-01 set: General + the one is_rg queue
    /** @var object{id: string, department_id: string} $rg */
    $rg = DB::table('queues')->where('is_rg', true)->first(['id', 'department_id']);
    $payments = (string) DB::table('departments')->where('slug', 'payments')->value('id');

    return [
        'admin' => ticketActor(['org.queues.manage'], 'Fixture RG Park Admin'),
        'rg' => (string) $rg->id,
        'rgDepartment' => (string) $rg->department_id,
        'general' => (string) DB::table('departments')->where('slug', 'general')->value('default_queue_id'),
        'payments' => $payments,
        'paymentsQueue' => (string) DB::table('departments')->where('id', $payments)->value('default_queue_id'),
    ];
}

function rgParkTicket(bool $rgFlag): Ticket
{
    [, $conversation] = conversationFixture();
    $ticket = app(CreateTicket::class)->create(new NewTicket($conversation, TicketSource::Agent));
    if ($rgFlag) {
        DB::table('customers')->where('id', $ticket->customer_id)->update(['rg_flag' => true]);
    }

    return $ticket;
}

/** An online member of the queue, so the dispatcher has somebody and the run reaches every step. */
function rgParkAgentOnline(array $scene, string $queueId): void
{
    $agent = ticketActor(['tickets.view'], 'Fixture RG Park Agent');
    app(QueueWriter::class)->addMember($queueId, $agent->identifier(), $scene['admin']->identifier());
    app(AgentStatus::class)->set($agent, 'online');
}

/**
 * Break one engine step for the rest of the test.
 *   position   — the read of queues.priority_rules (PositionInQueue's first statement) fails
 *   assignment — the strategy throws while ordering candidates (step 4)
 */
function rgParkBreak(string $step): void
{
    if ($step === 'position') {
        DB::listen(static function (QueryExecuted $query): void {
            if (str_contains($query->sql, '"priority_rules"') && str_starts_with(ltrim($query->sql), 'select')) {
                throw new RuntimeException('position step broken (fixture)');
            }
        });

        return;
    }
    app()->instance(AssignmentStrategy::class, new class implements AssignmentStrategy
    {
        public function name(): string
        {
            return 'broken';
        }

        public function order(string $queueId, array $routable, array $ticket): array
        {
            throw new LogicException('assignment step broken (fixture)');
        }
    });
    app()->forgetInstance(RoutingPipeline::class);
    app()->forgetInstance(QueueDispatcher::class);
}

/** Break the RG check itself: every read of customers.rg_flag fails ($times = how many reads fail). */
function rgParkBreakRgCheck(int $times = PHP_INT_MAX): void
{
    $left = $times;
    DB::listen(static function (QueryExecuted $query) use (&$left): void {
        if ($left > 0 && str_contains($query->sql, '"rg_flag"') && str_starts_with(ltrim($query->sql), 'select')) {
            $left--;
            throw new RuntimeException('RG check broken (fixture)');
        }
    });
}

function rgParkQueueOf(Ticket $ticket): ?string
{
    $queueId = DB::table('tickets')->where('id', $ticket->identifier())->value('queue_id');

    return is_string($queueId) ? $queueId : null;
}

/** @return array<string, mixed> */
function rgParkAudit(Ticket $ticket): array
{
    $rows = DB::table('audit_log')->where('action_key', 'routing.engine_error_parked')->where('entity_id', $ticket->identifier())->pluck('payload');
    expect($rows)->toHaveCount(1, 'the engine-error audit row must be written exactly once');

    return (array) json_decode((string) $rows[0], true);
}

it('N-11: a ticket ALREADY in the RG queue, re-routed by the dispatcher, STAYS there when a later step throws — error record and audit row still written', function (string $step) {
    $s = rgParkScene();
    $ticket = rgParkTicket(rgFlag: true);
    $first = app(RoutingPipeline::class)->route($ticket, 'created');   // nobody online → waiting in the RG queue
    expect($first['outcome'])->toBe('waiting')->and(rgParkQueueOf($ticket))->toBe($s['rg']);

    rgParkAgentOnline($s, $s['rg']);   // somebody comes online
    rgParkBreak($step);
    app(QueueDispatcher::class)->run($s['rg']);

    expect(rgParkQueueOf($ticket))->toBe($s['rg'], 'the engine error moved an RG ticket OUT of the RG queue (N-11)');
    $row = DB::table('routing_decisions')->where('ticket_id', $ticket->identifier())->where('outcome', 'parked_error')->first(['queue_id', 'department_id']);
    expect($row)->not->toBeNull('the error record must still be written (FS-04)')
        ->and($row->queue_id)->toBe($s['rg'])
        ->and($row->department_id)->toBe($s['rgDepartment']);
    $audit = rgParkAudit($ticket);
    expect($audit['parked_queue_id'])->toBe($s['rg'])
        ->and($audit['rg_held'])->toBeTrue()
        ->and($audit['rg_check_failed'])->toBeFalse()
        ->and($audit['default_queue_id'])->toBe($s['general']);
})->with(['position step' => 'position', 'assignment step' => 'assignment']);

it('N-11: a NEW RG ticket placed in the RG queue by the same run STAYS there when a later step throws', function (string $step) {
    $s = rgParkScene();
    $ticket = rgParkTicket(rgFlag: true);
    rgParkAgentOnline($s, $s['rg']);
    rgParkBreak($step);

    $result = app(RoutingPipeline::class)->route($ticket, 'created');

    expect($result['outcome'])->toBe('parked_error')
        ->and($result['queue_id'])->toBe($s['rg'])
        ->and($result['department_id'])->toBe($s['rgDepartment'])
        ->and(rgParkQueueOf($ticket))->toBe($s['rg'], 'the engine error moved a new RG ticket OUT of the RG queue (N-11)');
    expect(rgParkAudit($ticket)['rg_held'])->toBeTrue();
})->with(['position step' => 'position', 'assignment step' => 'assignment']);

it('N-11: parking never moves a ticket out of the is_rg queue even when the RG check would now say "not RG" (the flag was cleared) — the queue row decides, never a name', function () {
    $s = rgParkScene();
    $ticket = rgParkTicket(rgFlag: true);
    app(RoutingPipeline::class)->route($ticket, 'created');
    expect(rgParkQueueOf($ticket))->toBe($s['rg']);
    DB::table('customers')->where('id', $ticket->customer_id)->update(['rg_flag' => false]);

    // The run dies BEFORE its own placement step (its RG read fails once), so park() alone decides.
    // The parking check would answer "not RG" (the flag is gone) — only queues.is_rg keeps the ticket.
    rgParkBreakRgCheck(times: 1);
    $result = app(RoutingPipeline::class)->route($ticket->fresh() ?? $ticket, 'availability');

    expect($result['outcome'])->toBe('parked_error')
        ->and($result['queue_id'])->toBe($s['rg'])
        ->and(rgParkQueueOf($ticket))->toBe($s['rg'], 'parking moved a ticket out of the is_rg queue (N-11)');
    $audit = rgParkAudit($ticket);
    expect($audit['rg_held'])->toBeTrue()->and($audit['rg_check_failed'])->toBeFalse();
});

it('N-11: an RG ticket whose run threw BEFORE placement is parked in the RG queue, not the default', function () {
    $s = rgParkScene();
    $ticket = rgParkTicket(rgFlag: true);
    rgParkBreakRgCheck(times: 1);   // the run's own RG read fails once; the parking check then succeeds

    $result = app(RoutingPipeline::class)->route($ticket, 'created');

    expect($result['outcome'])->toBe('parked_error')
        ->and($result['queue_id'])->toBe($s['rg'])
        ->and(rgParkQueueOf($ticket))->toBe($s['rg'], 'an RG ticket was parked in the default queue (N-11)');
    $audit = rgParkAudit($ticket);
    expect($audit['rg_held'])->toBeTrue()->and($audit['rg_check_failed'])->toBeFalse()->and($audit['parked_queue_id'])->toBe($s['rg']);
});

it('the RG check itself fails: a ticket that already HAS a queue is not moved, and the audit row and the error log say the check failed', function () {
    $s = rgParkScene();
    $ticket = rgParkTicket(rgFlag: false);
    $first = app(RoutingPipeline::class)->route($ticket, 'created', ['explicit_department_id' => $s['payments']]);
    expect($first['outcome'])->toBe('waiting')->and(rgParkQueueOf($ticket))->toBe($s['paymentsQueue']);

    Log::spy();
    rgParkBreakRgCheck();
    $result = app(RoutingPipeline::class)->route($ticket->fresh() ?? $ticket, 'availability', ['explicit_department_id' => $s['payments']]);

    expect($result['outcome'])->toBe('parked_error')
        ->and($result['queue_id'])->toBe($s['paymentsQueue'])
        ->and(rgParkQueueOf($ticket))->toBe($s['paymentsQueue'], 'the ticket was moved although nobody could tell whether it is an RG case');
    $audit = rgParkAudit($ticket);
    expect($audit['rg_check_failed'])->toBeTrue()->and($audit['rg_held'])->toBeFalse()->and($audit['parked_queue_id'])->toBe($s['paymentsQueue']);
    Log::shouldHaveReceived('error')->withArgs(static fn (string $message): bool => str_contains($message, 'RG check FAILED'))->once();
});

it('the RG check itself fails and the ticket has NO queue yet: it parks in the default (never lost) and is findable — rg_check_failed in the audit row and the error log', function () {
    $s = rgParkScene();
    $ticket = rgParkTicket(rgFlag: true);
    expect(rgParkQueueOf($ticket))->toBeNull();

    Log::spy();
    rgParkBreakRgCheck();
    $result = app(RoutingPipeline::class)->route($ticket, 'created');

    expect($result['outcome'])->toBe('parked_error')
        ->and($result['queue_id'])->toBe($s['general'])
        ->and(rgParkQueueOf($ticket))->toBe($s['general']);
    $audit = rgParkAudit($ticket);
    expect($audit['rg_check_failed'])->toBeTrue()->and($audit['rg_held'])->toBeFalse()->and($audit['parked_queue_id'])->toBe($s['general']);
    Log::shouldHaveReceived('error')->withArgs(static fn (string $message): bool => str_contains($message, 'RG check FAILED'))->once();
});

it('FS-04 unchanged for a NORMAL ticket: an engine error still parks it in the default queue, with the record, the audit row and the error log', function (string $step) {
    $s = rgParkScene();
    $ticket = rgParkTicket(rgFlag: false);
    rgParkAgentOnline($s, $s['paymentsQueue']);
    Log::spy();
    rgParkBreak($step);

    $result = app(RoutingPipeline::class)->route($ticket, 'created', ['explicit_department_id' => $s['payments']]);

    expect($result['outcome'])->toBe('parked_error')
        ->and($result['queue_id'])->toBe($s['general'])
        ->and(rgParkQueueOf($ticket))->toBe($s['general']);
    expect(DB::table('routing_decisions')->where('ticket_id', $ticket->identifier())->where('outcome', 'parked_error')->count())->toBe(1);
    $audit = rgParkAudit($ticket);
    expect($audit['default_queue_id'])->toBe($s['general'])
        ->and($audit['parked_queue_id'])->toBe($s['general'])
        ->and($audit['rg_held'])->toBeFalse()
        ->and($audit['rg_check_failed'])->toBeFalse();
    Log::shouldHaveReceived('error')->withArgs(static fn (string $message): bool => str_contains($message, 'engine error parked a ticket'))->once();
})->with(['position step' => 'position', 'assignment step' => 'assignment']);

it('Doc 08 BR-03: the record text of a held ticket is NEUTRAL — it never says the ticket is a responsible-gaming case, in English or Amharic', function () {
    $s = rgParkScene();
    $ticket = rgParkTicket(rgFlag: true);
    rgParkAgentOnline($s, $s['rg']);
    rgParkBreak('assignment');
    $result = app(RoutingPipeline::class)->route($ticket, 'created');

    $record = (array) json_decode((string) DB::table('routing_decisions')->where('id', $result['record_id'])->value('record'), true);
    $step = collect($record['steps'])->firstWhere('step', 'engine_error');
    expect($step['code'] ?? null)->toBe('engine_error_held');
    expect(json_encode($step))->not->toMatch('/\brg\b|responsible|gambl|gaming/i');
    foreach (['en', 'am'] as $locale) {
        $held = (string) trans('routing.record.engine_error_held', [], $locale);
        expect($held)->not->toBe('routing.record.engine_error_held')
            ->and($held)->not->toBe((string) trans('routing.record.engine_error', [], $locale))
            ->and($held)->not->toMatch('/\bRG\b|responsible|gambl|gaming|ኃላፊነት/iu');
    }
});
