<?php

declare(strict_types=1);

use App\Domain\Inbox\ReadModels\SystemViews;
use App\Domain\Inbox\ReadModels\ViewZsets;
use App\Domain\Inbox\Status\AgentStatus;
use App\Domain\Org\Seeding\OrganizationSeeder;
use App\Domain\Org\Structure\QueueWriter;
use App\Domain\Routing\Rescue\HeartbeatRescue;
use App\Domain\Routing\Rescue\OrphanRescue;
use App\Domain\Routing\Rescue\RescueFlags;
use App\Domain\Routing\Rescue\RescueSweep;
use App\Domain\Routing\Rescue\RescueTimers;
use App\Domain\Tickets\Assignment\AssignTicket;
use App\Domain\Tickets\Creation\CreateTicket;
use App\Domain\Tickets\Creation\NewTicket;
use App\Domain\Tickets\Creation\TicketSource;
use App\Jobs\Routing\RescueConsumer;
use App\Support\Events\ConsumerRegistry;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;

/*
|--------------------------------------------------------------------------
| Doc 11 FR-16 a/b/c / EC-06 / AC-06 — Rescue (S11 step 9; P-C1/P-C2/P-C3 landed). The
| AC-06 three fixtures: heartbeat-loss (timer → flag), unreachable (immediate, never
| auto-acted), orphan (auto-move + note). The auto-return leg waits on P-C6 (the
| SystemReturn door) — here the port's ABSENCE is proven loud, not silent.
|--------------------------------------------------------------------------
*/

/** @return array{0: string, 1: string, 2: string, 3: App\Models\User, 4: App\Models\User} [tenantId, paymentsDept, paymentsQueue, admin, agent] */
function rescueScene(): array
{
    $tenantId = createTenant()->identifier();
    app(OrganizationSeeder::class)->seed();
    $payments = (string) DB::table('departments')->where('slug', 'payments')->value('id');
    $queue = (string) DB::table('departments')->where('id', $payments)->value('default_queue_id');
    $admin = ticketActor(['org.queues.manage', 'tickets.view', 'tickets.assign', 'tickets.status.change'], 'Fixture Rescue Admin');
    $agent = ticketActor(['tickets.view', 'tickets.assign_self', 'tickets.status.change'], 'Fixture Rescue Agent');
    app(QueueWriter::class)->addMember($queue, $agent->identifier(), $admin->identifier());

    return [$tenantId, $payments, $queue, $admin, $agent];
}

function rescueTicketHeldBy(string $departmentId, App\Models\User $agent, App\Models\User $assigner): App\Models\Ticket
{
    [, $conversation] = conversationFixture();
    $ticket = app(CreateTicket::class)->create(new NewTicket($conversation, TicketSource::Agent, departmentId: $departmentId));
    app(App\Domain\Tickets\Placement\PlaceInQueue::class)->place($ticket, (string) DB::table('departments')->where('id', $departmentId)->value('default_queue_id'), null, 'fixture', App\Domain\Tickets\Guards\Move::RoutingRun);
    app(AssignTicket::class)->assign($ticket->fresh(), $agent, $assigner);

    return $ticket->fresh();
}

it('FR-16a / AC-06 heartbeat fixture: heartbeat loss with open assigned tickets ARMS the rescue timer (routing.rescue.minutes); a return disarms it; the due visit FLAGS every held ticket (rescue.flagged{heartbeat_lost}, audited system) and the Rescue view shows them in BOTH forms (P-C2)', function () {
    [$tenantId, $payments, , $admin, $agent] = rescueScene();
    $t1 = rescueTicketHeldBy($payments, $agent, $admin);
    $t2 = rescueTicketHeldBy($payments, $agent, $admin);
    $timers = app(RescueTimers::class);
    $rescue = app(HeartbeatRescue::class);

    // The consumer path: a REAL agent.status_changed{heartbeat_lost} (materialized by AgentStatus::current on a dead heartbeat).
    app(AgentStatus::class)->set($agent, 'online');
    Redis::connection('volatile')->del(sprintf('t:%s:agent_heartbeat:%s', $tenantId, $agent->identifier()));
    expect(app(AgentStatus::class)->current($agent->identifier())['reason'])->toBe('heartbeat_lost');
    $eventId = relayOutboxRow('agent.status_changed');
    expect(in_array(RescueConsumer::class, ConsumerRegistry::consumersFor('agent.status_changed'), true))->toBeTrue('the rescue consumer is not registered (ADR 0011)');
    (new RescueConsumer($eventId))->handle($rescue, app(OrphanRescue::class), app(App\Domain\Routing\Reopen\CourtesyHold::class));
    $score = $timers->score($tenantId, HeartbeatRescue::KIND, $agent->identifier());
    expect($score)->not->toBeNull('the heartbeat-rescue timer was not armed')
        ->and($score - $timers->now())->toBeGreaterThan(9 * 60)->toBeLessThanOrEqual(10 * 60);
    // Not due yet: the sweep leaves it; nothing flagged.
    expect(app(RescueFlags::class)->live($t1->identifier()))->toBeNull();

    // They come back → disarmed.
    app(AgentStatus::class)->set($agent, 'online');
    (new RescueConsumer(relayOutboxRow('agent.status_changed')))->handle($rescue, app(OrphanRescue::class), app(App\Domain\Routing\Reopen\CourtesyHold::class));
    expect($timers->score($tenantId, HeartbeatRescue::KIND, $agent->identifier()))->toBeNull('a returning agent did not disarm the timer');

    // Lost again, and the deadline is DUE (the timer re-armed in the past): the visit flags both tickets.
    Redis::connection('volatile')->del(sprintf('t:%s:agent_heartbeat:%s', $tenantId, $agent->identifier()));
    app(AgentStatus::class)->current($agent->identifier());
    $timers->arm($tenantId, HeartbeatRescue::KIND, $agent->identifier(), 1);
    expect($timers->due())->toContain($timers->member($tenantId, HeartbeatRescue::KIND, $agent->identifier()));
    $counts = app(RescueSweep::class)->sweep();
    expect($counts['flagged'] ?? 0)->toBeGreaterThanOrEqual(1);
    foreach ([$t1, $t2] as $t) {
        expect(app(RescueFlags::class)->live($t->identifier()))->not->toBeNull('a held ticket was not flagged');
        expect(DB::table('tickets')->where('id', $t->identifier())->value('assignee_id'))->toBe($agent->identifier(), 'routing.rescue.auto is OFF — the ticket must stay with the agent');
    }
    $event = json_decode((string) DB::table('outbox')->where('name', 'rescue.flagged')->orderByDesc('id')->value('payload'), true);
    expect($event['reason'])->toBe('heartbeat_lost')->and($event['ticket_id'])->toBe($t2->identifier());
    expect(DB::table('audit_log')->where('action_key', 'routing.rescue.flagged')->count())->toBe(2)
        ->and($timers->score($tenantId, HeartbeatRescue::KIND, $agent->identifier()))->toBeNull('the timer outlived its flagging visit');
    // A second visit is idempotent: one live flag per ticket (the partial unique), no second event.
    $events = DB::table('outbox')->where('name', 'rescue.flagged')->count();
    $rescue->visit($agent->identifier());
    expect(DB::table('outbox')->where('name', 'rescue.flagged')->count())->toBe($events)
        ->and(DB::table('rescue_flags')->where('ticket_id', $t1->identifier())->count())->toBe(1);

    // P-C2 BOTH FORMS: the direct query and the projector agree — the flagged tickets are IN Rescue.
    $direct = SystemViews::directQuery('rescue')->pluck('id')->all();
    expect($direct)->toContain($t1->identifier())->and($direct)->toContain($t2->identifier());
    runListProjector(relayOutboxRow('rescue.flagged'));
    expect(app(ViewZsets::class)->allIds('rescue'))->toContain($t2->identifier());
    // Cleared → LEAVES Rescue in both forms (the projector recompute on rescue.auto_returned's shape is the same row read).
    app(RescueFlags::class)->clear($t2->identifier(), autoReturned: true);
    expect(SystemViews::directQuery('rescue')->pluck('id')->all())->not->toContain($t2->identifier());
    app(App\Domain\Inbox\ReadModels\ListProjector::class)->recomputeTicket($t2->identifier());
    expect(app(ViewZsets::class)->allIds('rescue'))->not->toContain($t2->identifier())
        ->and(DB::table('rescue_flags')->where('ticket_id', $t2->identifier())->value('auto_returned'))->toBeTrue();
});

it('FR-16a with routing.rescue.auto ON — THE REAL PATH (9b, P-C6 landed; this case CONVERTED from the loud-absence proof of step 9, deliberately): the due visit flags, then RETURNS through Doc 06\'s unassignBySystem — a `rescue` record first, the system note, rescue.auto_returned + routing.rescue.auto_returned, the flag cleared auto_returned, the ticket LEAVES Rescue in both forms, the unassigned trigger re-routes it, and the agent\'s slot FREES (AssignmentStats)', function () {
    [$tenantId, $payments, $queue, $admin, $agent] = rescueScene();
    $t = rescueTicketHeldBy($payments, $agent, $admin);
    app(App\Support\Settings\SettingsRepository::class)->set('routing.rescue.auto', true, tenantSurface: false);
    app(App\Domain\Routing\Capacity\AssignmentStats::class)->recompute($agent->identifier());
    expect(DB::table('agent_assignment_stats')->where('user_id', $agent->identifier())->value('open_assigned'))->toBe(1, 'precondition: the slot is taken');
    app(AgentStatus::class)->set($agent, 'online');
    Redis::connection('volatile')->del(sprintf('t:%s:agent_heartbeat:%s', $tenantId, $agent->identifier()));
    app(AgentStatus::class)->current($agent->identifier());
    app(RescueTimers::class)->arm($tenantId, HeartbeatRescue::KIND, $agent->identifier(), 1);

    $visit = app(HeartbeatRescue::class)->visit($agent->identifier());
    expect($visit['outcome'])->toBe('returned')->and($visit['flagged'])->toBe(1)->and($visit['returned'])->toBe(1);

    expect(DB::table('tickets')->where('id', $t->identifier())->value('assignee_id'))->toBeNull('the ticket was not returned');
    $flag = DB::table('rescue_flags')->where('ticket_id', $t->identifier())->first();
    expect($flag->cleared_at)->not->toBeNull()->and($flag->auto_returned)->toBeTrue();
    $record = DB::table('routing_decisions')->where('ticket_id', $t->identifier())->where('trigger', 'rescue')->first();
    expect($record)->not->toBeNull('no rescue record explains the return (FR-17)')->and($record->outcome)->toBe('waiting');
    $audit = DB::table('audit_log')->where('action_key', 'ticket.assigned')->where('entity_id', $t->identifier())->orderByDesc('id')->first(['actor_type', 'actor_id', 'payload']);
    $payload = json_decode((string) $audit->payload, true);
    expect($audit->actor_type)->toBe('system')->and($audit->actor_id)->toBeNull()
        ->and($payload['new_assignee_id'])->toBeNull()->and($payload['old_assignee_id'])->toBe($agent->identifier())
        ->and($payload['reason'])->toBe('rescue:heartbeat_lost')->and($payload['routing_decision_id'])->toBe($record->id);
    $event = json_decode((string) DB::table('outbox')->where('name', 'rescue.auto_returned')->orderByDesc('id')->value('payload'), true);
    expect($event['ticket_id'])->toBe($t->identifier())->and($event['previous_assignee_id'])->toBe($agent->identifier())->and($event['queue_id'])->toBe($queue);
    expect(DB::table('audit_log')->where('action_key', 'routing.rescue.auto_returned')->count())->toBe(1);
    $marker = DB::table('messages')->where('conversation_id', $t->conversation_id)->where('kind', 'system')->orderByDesc('id')->value('channel_meta');
    expect(json_decode((string) $marker, true)['system_code'])->toBe('routing_rescue_returned')
        ->and(__('routing.system.routing_rescue_returned', [], 'am'))->not->toBe('routing.system.routing_rescue_returned');
    expect(app(RescueTimers::class)->score($tenantId, HeartbeatRescue::KIND, $agent->identifier()))->toBeNull();

    // Rescue view: LEAVES in both forms (P-C2's clearing condition).
    expect(SystemViews::directQuery('rescue')->pluck('id')->all())->not->toContain($t->identifier());
    runListProjector(relayOutboxRow('rescue.auto_returned'));
    expect(app(ViewZsets::class)->allIds('rescue'))->not->toContain($t->identifier());

    // The unassigned trigger re-routes (Doc 11's own consumer on ticket.assigned{new: null}); nobody online → waiting in its queue.
    $assignedEvent = relayOutboxRow('ticket.assigned');
    expect(in_array(App\Jobs\Routing\TicketUnassignedRouter::class, ConsumerRegistry::consumersFor('ticket.assigned'), true))->toBeTrue();
    (new App\Jobs\Routing\TicketUnassignedRouter($assignedEvent))->handle(app(App\Domain\Routing\Pipeline\RoutingPipeline::class));
    expect(DB::table('routing_decisions')->where('ticket_id', $t->identifier())->where('trigger', 'unassigned')->count())->toBe(1)
        ->and(app(App\Domain\Routing\Waiting\WaitingSets::class)->position($queue, $t->identifier()))->not->toBeNull('the returned ticket is not waiting in its queue');
    // AssignmentStats observes the unassignment: the agent's slot frees.
    (new App\Jobs\Routing\AssignmentStatsConsumer($assignedEvent))->handle(app(App\Domain\Routing\Capacity\AssignmentStats::class), app(App\Domain\Routing\Estimator\Counters::class));
    expect(DB::table('agent_assignment_stats')->where('user_id', $agent->identifier())->value('open_assigned'))->toBe(0, 'the returned agent\'s slot did not free');
});

it('FR-16b / AC-06 unreachable fixture: channel_unreachable populates Rescue IMMEDIATELY through Doc 05/07 (no timer, no flag) and routing NEVER auto-acts on it (Doc 06 BR-07): no flag row, no return, no record', function () {
    [$tenantId, $payments, , $admin, $agent] = rescueScene();
    $t = rescueTicketHeldBy($payments, $agent, $admin);
    DB::table('tickets')->where('id', $t->identifier())->update(['channel_unreachable' => true]);
    expect(SystemViews::directQuery('rescue')->pluck('id')->all())->toContain($t->identifier());
    app(App\Domain\Inbox\ReadModels\ListProjector::class)->recomputeTicket($t->identifier());
    expect(app(ViewZsets::class)->allIds('rescue'))->toContain($t->identifier());

    $decisions = DB::table('routing_decisions')->where('ticket_id', $t->identifier())->count();
    app(RescueSweep::class)->sweep();
    expect(DB::table('rescue_flags')->where('ticket_id', $t->identifier())->count())->toBe(0, 'routing flagged an unreachable ticket — Doc 05 owns that condition')
        ->and(DB::table('tickets')->where('id', $t->identifier())->value('assignee_id'))->toBe($agent->identifier())
        ->and(DB::table('routing_decisions')->where('ticket_id', $t->identifier())->count())->toBe($decisions);
    // The rescue package never names the column at all (static: nothing under Routing/Rescue reads channel_unreachable).
    foreach (glob(app_path('Domain/Routing/Rescue/*.php')) ?: [] as $file) {
        expect(str_contains((string) file_get_contents($file), 'channel_unreachable'))->toBeFalse(basename($file).' touches Doc 05\'s condition');
    }
});

it('FR-16c / EC-06 / AC-06 orphan fixture: org.queue.deleted → every unassigned open ticket of the queue is flagged orphaned, re-routed to the department default (trigger=orphan record, the PlaceInQueue door), the system note written, routing.orphan_moved audited, the flag cleared as auto_returned', function () {
    [$tenantId, $payments, , $admin] = rescueScene();
    $extra = app(QueueWriter::class)->create($payments, 'Payments overflow', $admin->identifier());
    [, $conversation] = conversationFixture();
    $ticket = app(CreateTicket::class)->create(new NewTicket($conversation, TicketSource::Agent, departmentId: $payments));
    app(App\Domain\Tickets\Placement\PlaceInQueue::class)->place($ticket, $extra, null, 'fixture', App\Domain\Tickets\Guards\Move::RoutingRun);
    // "Deleted mid-flight": the queue is tombstoned and its event relayed (the wizard's delete is step 10's; the event contract is the catalog's).
    DB::table('queues')->where('id', $extra)->update(['deleted_at' => DB::raw('clock_timestamp()'), 'is_active' => false]);
    $eventId = inboxSeedEvent('org.queue.deleted', ['tenant_id' => $tenantId, 'queue_id' => $extra]);
    expect(in_array(RescueConsumer::class, ConsumerRegistry::consumersFor('org.queue.deleted'), true))->toBeTrue();
    (new RescueConsumer($eventId))->handle(app(HeartbeatRescue::class), app(OrphanRescue::class), app(App\Domain\Routing\Reopen\CourtesyHold::class));

    $default = (string) DB::table('departments')->where('id', $payments)->value('default_queue_id');
    expect(DB::table('tickets')->where('id', $ticket->identifier())->value('queue_id'))->toBe($default, 'the orphan was not moved to the department default');
    $record = DB::table('routing_decisions')->where('ticket_id', $ticket->identifier())->where('trigger', 'orphan')->first();
    expect($record)->not->toBeNull()->and($record->queue_id)->toBe($default);
    $flag = DB::table('rescue_flags')->where('ticket_id', $ticket->identifier())->first();
    expect($flag->reason)->toBe('orphaned')->and($flag->cleared_at)->not->toBeNull()->and($flag->auto_returned)->toBeTrue();
    $audit = json_decode((string) DB::table('audit_log')->where('action_key', 'routing.orphan_moved')->orderByDesc('id')->value('payload'), true);
    expect($audit['deleted_queue_id'])->toBe($extra)->and($audit['default_queue_id'])->toBe($default);
    $marker = DB::table('messages')->where('conversation_id', $conversation->identifier())->where('kind', 'system')->orderByDesc('id')->value('channel_meta');
    expect(json_decode((string) $marker, true)['system_code'])->toBe('routing_orphan_moved');
    // Idempotent on redelivery: nothing left in the deleted queue → no second move, no second flag.
    (new RescueConsumer($eventId))->handle(app(HeartbeatRescue::class), app(OrphanRescue::class), app(App\Domain\Routing\Reopen\CourtesyHold::class));
    expect(DB::table('rescue_flags')->where('ticket_id', $ticket->identifier())->count())->toBe(1)
        ->and(DB::table('routing_decisions')->where('ticket_id', $ticket->identifier())->where('trigger', 'orphan')->count())->toBe(1);
});

it('P-C1 physics: one LIVE flag per ticket (the second refused by the partial unique), no DELETE for app, flagged_at app-unwritable', function () {
    [$tenantId, $payments, , $admin, $agent] = rescueScene();
    $t = rescueTicketHeldBy($payments, $agent, $admin);
    app(RescueFlags::class)->flag($t->identifier(), 'heartbeat_lost');
    try {
        DB::transaction(static fn () => DB::table('rescue_flags')->insert(['id' => (string) Illuminate\Support\Str::uuid7(), 'tenant_id' => $tenantId, 'ticket_id' => $t->identifier(), 'reason' => 'orphaned']));
        $this->fail('a second LIVE flag was accepted');
    } catch (Illuminate\Database\QueryException $e) {
        expect($e->getMessage())->toContain('rescue_flags_live_unique');
    }
    try {
        DB::transaction(static fn () => DB::statement('DELETE FROM rescue_flags'));
        $this->fail('app deleted from rescue_flags');
    } catch (Illuminate\Database\QueryException $e) {
        expect($e->getMessage())->toContain('permission denied');
    }
    try {
        DB::transaction(static fn () => DB::table('rescue_flags')->where('ticket_id', $t->identifier())->update(['flagged_at' => DB::raw('clock_timestamp()')]));
        $this->fail('app wrote flagged_at');
    } catch (Illuminate\Database\QueryException $e) {
        expect($e->getMessage())->toContain('permission denied');
    }
});

/** A ticket that is flagged because its agent is lost (auto-return off), and shown in the Rescue list. */
function flaggedTicket(): array
{
    [$tenantId, $payments, , $admin, $agent] = rescueScene();
    $ticket = rescueTicketHeldBy($payments, $agent, $admin);
    app(AgentStatus::class)->set($agent, 'away', 'heartbeat_lost');
    expect(app(HeartbeatRescue::class)->visit($agent->identifier()))->toBe(['flagged' => 1, 'returned' => 0, 'outcome' => 'flagged']);
    runListProjector(relayOutboxRow('rescue.flagged'));
    expect(app(ViewZsets::class)->allIds('rescue'))->toContain($ticket->identifier());

    return [$tenantId, $payments, $admin, $agent, $ticket];
}

function expectOutOfRescue(App\Models\Ticket $ticket): void
{
    expect(DB::table('rescue_flags')->where('ticket_id', $ticket->identifier())->get(['cleared_at', 'auto_returned'])->sole())
        ->cleared_at->not->toBeNull('the flag is still live')->auto_returned->toBeFalse()
        ->and(SystemViews::directQuery('rescue')->pluck('id')->all())->not->toContain($ticket->identifier())
        ->and(app(ViewZsets::class)->allIds('rescue'))->not->toContain($ticket->identifier());
}

it('FR-16a with auto-return off: the flag ends when the agent comes back', function (): void {
    [, , , $agent, $ticket] = flaggedTicket();

    app(AgentStatus::class)->set($agent, 'online');
    (new RescueConsumer(relayOutboxRow('agent.status_changed')))->handle(app(HeartbeatRescue::class), app(OrphanRescue::class), app(App\Domain\Routing\Reopen\CourtesyHold::class));

    expectOutOfRescue($ticket);
});

it('FR-16a: an old "online" does not end the flag of an agent who is lost again', function (): void {
    [, , , $agent, $ticket] = flaggedTicket();
    app(AgentStatus::class)->set($agent, 'online');
    $online = relayOutboxRow('agent.status_changed');
    app(AgentStatus::class)->set($agent, 'away', 'heartbeat_lost');

    (new RescueConsumer($online))->handle(app(HeartbeatRescue::class), app(OrphanRescue::class), app(App\Domain\Routing\Reopen\CourtesyHold::class));

    expect(app(RescueFlags::class)->live($ticket->identifier()))->not->toBeNull();
});

it('FR-16a with auto-return off: the flag ends when a supervisor acts', function (string $event, Closure $act): void {
    [, $payments, $admin, , $ticket] = flaggedTicket();

    $act($ticket->fresh(), $admin, $payments);
    runListProjector(relayOutboxRow($event));

    expectOutOfRescue($ticket);
})->with([
    'gives it to a colleague' => ['ticket.assigned', fn ($ticket, $admin, $payments) => app(AssignTicket::class)->assign($ticket, ticketActor(['tickets.view', 'tickets.assign_self', 'tickets.status.change'], 'Fixture Colleague'), $admin)],
    'puts it back in the queue' => ['ticket.assigned', fn ($ticket, $admin, $payments) => app(AssignTicket::class)->unassign($ticket, $admin)],
    'resolves it' => ['ticket.status_changed', fn ($ticket, $admin, $payments) => app(App\Domain\Tickets\Transitions\TicketTransitionService::class)->transition($ticket, App\Domain\Tickets\Transitions\TicketStatus::Resolved, App\Domain\Tickets\Transitions\TransitionContext::staff($admin))],
]);

it('FR-16a with auto-return on: the flag of a ticket that a supervisor moves before the sweep returns it ends too', function (string $event, Closure $act): void {
    [, $payments, , $admin, $agent] = rescueScene();
    app(App\Support\Settings\SettingsRepository::class)->set('routing.rescue.auto', true);
    $ticket = rescueTicketHeldBy($payments, $agent, $admin);
    app(AgentStatus::class)->set($agent, 'away', 'heartbeat_lost');
    $acted = false;
    Event::listen(TransactionCommitted::class, static function () use (&$acted, $act, $ticket, $admin): void {
        if (! $acted && app(RescueFlags::class)->live($ticket->identifier()) !== null) { // the flag is written, the return comes next
            $acted = true;
            $act($ticket->fresh(), $admin);
        }
    });

    expect(app(HeartbeatRescue::class)->visit($agent->identifier()))->toBe(['flagged' => 1, 'returned' => 0, 'outcome' => 'flagged'])
        ->and($acted)->toBeTrue();
    $holder = $ticket->fresh()->assignee_id;
    runListProjector(relayOutboxRow('rescue.flagged'));
    runListProjector(relayOutboxRow($event));

    expectOutOfRescue($ticket);
    expect($ticket->fresh()->assignee_id)->toBe($holder); // and nobody took it away again
})->with([
    'gives it to a colleague' => ['ticket.assigned', fn ($ticket, $admin) => app(AssignTicket::class)->assign($ticket, ticketActor(['tickets.view', 'tickets.assign_self', 'tickets.status.change'], 'Fixture Colleague'), $admin)],
    'puts it back in the queue' => ['ticket.assigned', fn ($ticket, $admin) => app(AssignTicket::class)->unassign($ticket, $admin)],
    'resolves it' => ['ticket.status_changed', fn ($ticket, $admin) => app(App\Domain\Tickets\Transitions\TicketTransitionService::class)->transition($ticket, App\Domain\Tickets\Transitions\TicketStatus::Resolved, App\Domain\Tickets\Transitions\TransitionContext::staff($admin))],
]);

it('FR-16a: what happened before the flag does not end it, however late the event arrives', function (): void {
    [, $payments, , $admin, $agent] = rescueScene();
    $ticket = rescueTicketHeldBy($payments, $agent, $admin);
    $assigned = relayOutboxRow('ticket.assigned');
    app(AgentStatus::class)->set($agent, 'away', 'heartbeat_lost');
    app(HeartbeatRescue::class)->visit($agent->identifier());

    runListProjector($assigned);

    expect(app(RescueFlags::class)->live($ticket->identifier()))->not->toBeNull()
        ->and(app(ViewZsets::class)->allIds('rescue'))->toContain($ticket->identifier());
});

it('FR-16c: the flag of an orphaned ticket that waited ends when somebody takes it, not when it only changes its status', function (): void {
    [, $payments, , $admin, $agent] = rescueScene();
    [, $conversation] = conversationFixture();
    $ticket = app(CreateTicket::class)->create(new NewTicket($conversation, TicketSource::Agent, departmentId: $payments));
    app(RescueFlags::class)->flag($ticket->identifier(), 'orphaned'); // what stays when nothing took it (FS-04)

    app(AssignTicket::class)->assign($ticket->fresh(), $agent, $admin);
    runListProjector(relayOutboxRow('ticket.status_changed')); // new → open
    expect(app(RescueFlags::class)->live($ticket->identifier()))->not->toBeNull();
    runListProjector(relayOutboxRow('ticket.assigned'));

    expectOutOfRescue($ticket);
});

it('FR-16c: an orphaned ticket that goes back to nobody keeps its flag', function (): void {
    [, $payments, , $admin, $agent] = rescueScene();
    $ticket = rescueTicketHeldBy($payments, $agent, $admin);
    app(RescueFlags::class)->flag($ticket->identifier(), 'orphaned');

    app(AssignTicket::class)->unassign($ticket, $admin);
    runListProjector(relayOutboxRow('ticket.assigned'));

    expect(app(RescueFlags::class)->live($ticket->identifier()))->not->toBeNull();
});

/** The agent's heartbeat is gone, and the platform has noticed it. */
function heartbeatLost(string $tenantId, App\Models\User $agent): void
{
    app(AgentStatus::class)->set($agent, 'online');
    Redis::connection('volatile')->del(sprintf('t:%s:agent_heartbeat:%s', $tenantId, $agent->identifier()));
    expect(app(AgentStatus::class)->current($agent->identifier())['reason'])->toBe('heartbeat_lost');
}

it('FR-16a: a ticket given to a second lost agent is asked for again, also when that agent\'s own visit came before the event', function (): void {
    [$tenantId, , $admin, , $ticket] = flaggedTicket();
    $second = ticketActor(['tickets.view', 'tickets.assign_self', 'tickets.status.change'], 'Fixture Second Lost');
    heartbeatLost($tenantId, $second);
    app(AssignTicket::class)->assign($ticket->fresh(), $second, $admin);
    $assigned = relayOutboxRow('ticket.assigned');
    expect(app(HeartbeatRescue::class)->visit($second->identifier())['flagged'])->toBe(0); // the first flag is still there

    runListProjector($assigned);

    expectOutOfRescue($ticket);
    $timers = app(RescueTimers::class);
    expect($timers->score($tenantId, HeartbeatRescue::KIND, $second->identifier()) - $timers->now())->toBeGreaterThan(9 * 60)->toBeLessThanOrEqual(10 * 60)
        ->and(app(HeartbeatRescue::class)->visit($second->identifier())['flagged'])->toBe(1);
});

it('FR-16a: a ticket that comes back to a lost agent because something was undone is asked for again', function (string $event, Closure $do, Closure $undo): void {
    [$tenantId, $payments, , $admin, $agent] = rescueScene();
    $ticket = rescueTicketHeldBy($payments, $agent, $admin);
    $other = rescueTicketHeldBy($payments, $agent, $admin);
    DB::table('tickets')->where('id', $other->identifier())->update(['customer_id' => $ticket->customer_id]); // only one player's tickets merge
    heartbeatLost($tenantId, $agent);
    app(HeartbeatRescue::class)->visit($agent->identifier());
    $actor = ticketActor(['tickets.merge', 'tickets.view', 'tickets.reopen', 'tickets.spam.mark'], 'Fixture Undo Role');
    $do($ticket->fresh(), $other->fresh(), $actor);
    runListProjector(relayOutboxRow('ticket.status_changed'));
    expectOutOfRescue($ticket);

    $undo($ticket->fresh(), $actor);
    runListProjector(relayOutboxRow($event));

    expect($ticket->fresh()->assignee_id)->toBe($agent->identifier())
        ->and(app(RescueTimers::class)->score($tenantId, HeartbeatRescue::KIND, $agent->identifier()))->not->toBeNull()
        ->and(app(HeartbeatRescue::class)->visit($agent->identifier())['flagged'])->toBe(1);
})->with([
    'a merge' => ['ticket.unmerged', fn ($ticket, $other, $actor) => app(App\Domain\Tickets\Merge\MergeTickets::class)->merge([$ticket], $other, $actor), fn ($ticket, $actor) => app(App\Domain\Tickets\Merge\UnmergeTicket::class)->unmerge($ticket, $actor)],
    'a spam mark' => ['ticket.spam_unmarked', fn ($ticket, $other, $actor) => app(App\Domain\Tickets\Spam\SpamTicket::class)->mark($ticket, $actor, 'fixture'), fn ($ticket, $actor) => app(App\Domain\Tickets\Spam\SpamTicket::class)->unmark($ticket, $actor, 'fixture')],
]);

it('FR-16a: a running timer of the agent is not put off by a ticket that comes later', function (): void {
    [$tenantId, $payments, , $admin, $agent] = rescueScene();
    heartbeatLost($tenantId, $agent);
    $soon = app(RescueTimers::class)->now() + 60;
    app(RescueTimers::class)->arm($tenantId, HeartbeatRescue::KIND, $agent->identifier(), $soon);

    rescueTicketHeldBy($payments, $agent, $admin);
    runListProjector(relayOutboxRow('ticket.assigned'));

    expect(app(RescueTimers::class)->score($tenantId, HeartbeatRescue::KIND, $agent->identifier()))->toBe($soon);
});

it('FR-16c: a supervisor\'s transfer ends the flag of an orphaned ticket, the transfer by a rule does not', function (bool $bySupervisor): void {
    [, $payments] = rescueScene();
    [, $conversation] = conversationFixture();
    $ticket = app(CreateTicket::class)->create(new NewTicket($conversation, TicketSource::Agent, departmentId: $payments));
    app(RescueFlags::class)->flag($ticket->identifier(), 'orphaned');
    $elsewhere = (string) DB::table('departments')->where('id', '!=', $payments)->orderBy('id')->value('id');

    $transfer = app(App\Domain\Tickets\Transfer\TransferTicket::class);
    $bySupervisor
        ? $transfer->transfer($ticket->fresh(), $elsewhere, ticketActor(['tickets.view', 'tickets.department.change'], 'Fixture Transfer Role'))
        : $transfer->transferBySystem($ticket->fresh(), $elsewhere, 'fixture-rule');
    runListProjector(relayOutboxRow('ticket.transferred'));

    $bySupervisor ? expectOutOfRescue($ticket) : expect(app(RescueFlags::class)->live($ticket->identifier()))->not->toBeNull();
})->with(['a supervisor' => true, 'a rule' => false]);

it('EC-06: the flag ends when the account of the lost agent is switched off', function (): void {
    [, , , $agent, $ticket] = flaggedTicket();

    app(App\Domain\Tickets\Assignment\AssigneeDeactivated::class)->handBack($agent);
    runListProjector(relayOutboxRow('ticket.assignee_deactivated'));

    expectOutOfRescue($ticket);
});

it('C-09: "the agent is back" repairs the list also when an earlier try ended the flag and then failed', function (): void {
    [, , , $agent, $ticket] = flaggedTicket();
    app(AgentStatus::class)->set($agent, 'online');
    app(RescueFlags::class)->agentIsBack($agent->identifier(), relayOutboxRow('agent.status_changed')); // the first try got this far

    (new RescueConsumer(relayOutboxRow('agent.status_changed')))->handle(app(HeartbeatRescue::class), app(OrphanRescue::class), app(App\Domain\Routing\Reopen\CourtesyHold::class));

    expectOutOfRescue($ticket);
});

it('Doc 07 FR-28 / FR-16a: an agent who is no longer lost keeps the tickets, also as Away or Offline', function (string $how, bool $flagged): void {
    [$tenantId, $payments, , $admin, $agent] = rescueScene();
    app(App\Support\Settings\SettingsRepository::class)->set('routing.rescue.auto', ! $flagged, tenantSurface: false);
    $ticket = rescueTicketHeldBy($payments, $agent, $admin);
    heartbeatLost($tenantId, $agent);
    $consume = fn () => (new RescueConsumer(relayOutboxRow('agent.status_changed')))->handle(app(HeartbeatRescue::class), app(OrphanRescue::class), app(App\Domain\Routing\Reopen\CourtesyHold::class));
    $consume();
    if ($flagged) {
        app(HeartbeatRescue::class)->visit($agent->identifier());
        expect(app(RescueFlags::class)->live($ticket->identifier()))->not->toBeNull();
    }

    match ($how) {
        'logged out' => app(AgentStatus::class)->set($agent, 'offline', 'logout'),
        default => app(AgentStatus::class)->set($agent, 'away', $how),
    };
    // The sweep can be faster than the event.
    expect(app(HeartbeatRescue::class)->visit($agent->identifier()))->toBe(['flagged' => 0, 'returned' => 0, 'outcome' => 'released']);
    app(RescueTimers::class)->arm($tenantId, HeartbeatRescue::KIND, $agent->identifier(), 1);
    $consume();

    expect($ticket->fresh()->assignee_id)->toBe($agent->identifier())
        ->and(app(RescueTimers::class)->score($tenantId, HeartbeatRescue::KIND, $agent->identifier()))->toBeNull();
    match (true) {
        ! $flagged => expect(DB::table('rescue_flags')->count())->toBe(0),
        default => expectOutOfRescue($ticket),
    };
})->with(['manual', 'auto_idle', 'logged out'])->with(['before the flag' => false, 'after the flag' => true]);

it('FR-16a: an old status event does not take the timer off an agent who is lost again', function (string $status): void {
    [$tenantId, $payments, , $admin, $agent] = rescueScene();
    rescueTicketHeldBy($payments, $agent, $admin);
    app(AgentStatus::class)->set($agent, $status);
    $old = relayOutboxRow('agent.status_changed');
    heartbeatLost($tenantId, $agent);
    $soon = app(RescueTimers::class)->now() + 60;
    app(RescueTimers::class)->arm($tenantId, HeartbeatRescue::KIND, $agent->identifier(), $soon);

    (new RescueConsumer($old))->handle(app(HeartbeatRescue::class), app(OrphanRescue::class), app(App\Domain\Routing\Reopen\CourtesyHold::class));

    expect(app(RescueTimers::class)->score($tenantId, HeartbeatRescue::KIND, $agent->identifier()))->toBe($soon);
})->with(['online', 'away']);

it('FR-16a: a ticket that the lost agent gets while the sweep is there is asked for again', function (bool $holdsOne): void {
    [$tenantId, $payments, , $admin, $agent] = rescueScene();
    app(App\Support\Settings\SettingsRepository::class)->set('routing.rescue.auto', true, tenantSurface: false);
    if ($holdsOne) {
        rescueTicketHeldBy($payments, $agent, $admin);
    }
    heartbeatLost($tenantId, $agent);
    $timers = app(RescueTimers::class);
    $timers->arm($tenantId, HeartbeatRescue::KIND, $agent->identifier(), 1);
    $late = null;
    DB::listen(function ($event) use (&$late, $holdsOne, $payments, $agent, $admin): void {
        $moment = $holdsOne ? 'insert into "rescue_flags"' : 'select * from "tickets" where "assignee_id" = ?';
        if ($late === null && str_starts_with($event->sql, $moment)) {
            $late = false; // once
            $late = rescueTicketHeldBy($payments, $agent, $admin);
            runListProjector(relayOutboxRow('ticket.assigned')); // the timer is still there: this one arms nothing
        }
    });

    app(HeartbeatRescue::class)->visit($agent->identifier());

    expect($late)->toBeInstanceOf(App\Models\Ticket::class)
        ->and($late->fresh()->assignee_id)->toBe($agent->identifier())
        ->and($timers->score($tenantId, HeartbeatRescue::KIND, $agent->identifier()))->not->toBeNull();
})->with(['beside another ticket' => true, 'as the first ticket' => false]);

it('FR-16a: a spam mark and its undo that arrive in the wrong order leave the ticket asked for', function (): void {
    [$tenantId, , , $agent, $ticket] = flaggedTicket();
    $actor = ticketActor(['tickets.view', 'tickets.spam.mark'], 'Fixture Spam Role');
    app(App\Domain\Tickets\Spam\SpamTicket::class)->mark($ticket->fresh(), $actor, 'fixture');
    $marked = relayOutboxRow('ticket.status_changed');
    app(App\Domain\Tickets\Spam\SpamTicket::class)->unmark($ticket->fresh(), $actor, 'fixture');

    runListProjector(relayOutboxRow('ticket.spam_unmarked'));
    runListProjector($marked);

    expect($ticket->fresh()->assignee_id)->toBe($agent->identifier())
        ->and(app(RescueFlags::class)->live($ticket->identifier()) ?? app(RescueTimers::class)->score($tenantId, HeartbeatRescue::KIND, $agent->identifier()))->not->toBeNull();
});

/** Handle one agent.status_changed the way the queue does. */
function statusEvent(string $eventId): void
{
    (new RescueConsumer($eventId))->handle(app(HeartbeatRescue::class), app(OrphanRescue::class), app(App\Domain\Routing\Reopen\CourtesyHold::class));
}

it('FR-16a: a supervisor who sets the lost agent to Away while the sweep is there does not stop it', function (): void {
    [$tenantId, $payments, $admin, $agent, $ticket] = flaggedTicket();
    $second = rescueTicketHeldBy($payments, $agent, $admin);
    app(RescueTimers::class)->arm($tenantId, HeartbeatRescue::KIND, $agent->identifier(), 1);
    $forced = false;
    DB::listen(function ($event) use (&$forced, $agent, $admin): void {
        if (! $forced && str_contains($event->sql, 'FOR NO KEY UPDATE')) {
            $forced = true;
            app(AgentStatus::class)->force($admin, $agent->identifier(), 'away');
        }
    });

    app(HeartbeatRescue::class)->visit($agent->identifier());

    expect($forced)->toBeTrue()->and(app(RescueFlags::class)->live($ticket->identifier()))->not->toBeNull()
        ->and(app(RescueFlags::class)->live($second->identifier()))->not->toBeNull(); // the browser is still silent
});

it('FR-16a: an old status event does not end the flag when a supervisor has set the agent to Away since', function (string $old): void {
    [$tenantId, $payments, , $admin, $agent] = rescueScene();
    $ticket = rescueTicketHeldBy($payments, $agent, $admin);
    app(AgentStatus::class)->set($agent, $old);
    $late = relayOutboxRow('agent.status_changed');
    heartbeatLost($tenantId, $agent);
    app(HeartbeatRescue::class)->visit($agent->identifier());
    app(AgentStatus::class)->force($admin, $agent->identifier(), 'away');

    statusEvent($late);

    expect(app(RescueFlags::class)->live($ticket->identifier()))->not->toBeNull();
})->with(['online', 'away']);

it('FR-16a: an agent who is lost again while "is back" is handled has a flag or a timer', function (string $moment): void {
    [$tenantId, , , $agent, $ticket] = flaggedTicket();
    app(AgentStatus::class)->set($agent, 'online');
    $back = relayOutboxRow('agent.status_changed');
    $lost = false;
    DB::listen(function ($event) use (&$lost, $moment, $tenantId, $agent): void {
        if (! $lost && str_contains($event->sql, $moment)) {
            $lost = true;
            heartbeatLost($tenantId, $agent);
            statusEvent(relayOutboxRow('agent.status_changed')); // another worker arms the timer
        }
    });

    statusEvent($back);

    expect($lost)->toBeTrue()
        ->and(app(RescueFlags::class)->live($ticket->identifier()) ?? app(RescueTimers::class)->score($tenantId, HeartbeatRescue::KIND, $agent->identifier()))->not->toBeNull();
})->with(['after the first look' => 'from "agent_statuses"', 'after the flag ended' => 'update "rescue_flags"']);

it('FR-16a: the flag ends for an agent who came back, also when a supervisor sets Away before the event is handled', function (string $chosen): void {
    [, , $admin, $agent, $ticket] = flaggedTicket();
    app(AgentStatus::class)->set($agent, $chosen);
    $back = relayOutboxRow('agent.status_changed');
    app(AgentStatus::class)->force($admin, $agent->identifier(), 'away');
    $forced = relayOutboxRow('agent.status_changed');

    statusEvent($back);
    statusEvent($forced);

    expectOutOfRescue($ticket);
})->with(['online', 'away']);

it('FR-16a: "lost" that is told again does not move the deadline, and arms nothing for an agent who is back', function (): void {
    [$tenantId, $payments, , $admin, $agent] = rescueScene();
    rescueTicketHeldBy($payments, $agent, $admin);
    heartbeatLost($tenantId, $agent);
    $lost = relayOutboxRow('agent.status_changed');
    DB::table('agent_statuses')->where('user_id', $agent->identifier())->update(['since' => DB::raw("clock_timestamp() - interval '9 minutes'")]);
    $timers = app(RescueTimers::class);

    statusEvent($lost);
    expect($timers->score($tenantId, HeartbeatRescue::KIND, $agent->identifier()) - $timers->now())->toBeGreaterThan(30)->toBeLessThanOrEqual(60);

    app(AgentStatus::class)->set($agent, 'online');
    statusEvent(relayOutboxRow('agent.status_changed'));
    statusEvent($lost);
    expect($timers->score($tenantId, HeartbeatRescue::KIND, $agent->identifier()))->toBeNull();
});

it('FR-16a: a ticket that leaves spam by "Open" is asked for again, like one that leaves by "Not spam"', function (Closure $open): void {
    [$tenantId, , , $agent, $ticket] = flaggedTicket();
    $actor = grantAllPermissions(App\Models\User::factory()->create());
    app(App\Domain\Tickets\Spam\SpamTicket::class)->mark($ticket->fresh(), $actor, 'fixture');
    runListProjector(relayOutboxRow('ticket.status_changed'));
    expectOutOfRescue($ticket);

    $open($ticket->fresh(), $actor);
    runListProjector(relayOutboxRow('ticket.status_changed'));

    expect($ticket->fresh()->status()->value)->toBe('open')
        ->and($ticket->fresh()->assignee_id)->toBe($agent->identifier())
        ->and(app(RescueTimers::class)->score($tenantId, HeartbeatRescue::KIND, $agent->identifier()))->not->toBeNull()
        ->and(app(HeartbeatRescue::class)->visit($agent->identifier())['flagged'])->toBe(1);
})->with([
    'the ticket panel' => [fn ($ticket, $actor) => app(App\Domain\Tickets\Transitions\TicketTransitionService::class)->transition($ticket, App\Domain\Tickets\Transitions\TicketStatus::Open, App\Domain\Tickets\Transitions\TransitionContext::staff($actor, 'fixture: not spam'))],
    'the reopen door' => [fn ($ticket, $actor) => app(App\Domain\Tickets\Reopen\ReopenTicket::class)->reopenByStaff($ticket, $actor, 'fixture: not spam')],
]);

it('FR-16a: a flag that the sweep wrote a moment after the sign-in ends too, as the agent is back now', function (): void {
    [$tenantId, $payments, , $admin, $agent] = rescueScene();
    $ticket = rescueTicketHeldBy($payments, $agent, $admin);
    heartbeatLost($tenantId, $agent);
    app(AgentStatus::class)->set($agent, 'online');
    $back = relayOutboxRow('agent.status_changed');
    app(RescueFlags::class)->flag($ticket->identifier(), 'heartbeat_lost');

    statusEvent($back);

    expectOutOfRescue($ticket);
});

/** A lost agent with an open ticket, whom a supervisor sets to Away or Offline before the deadline. @return array{0: string, 1: App\Models\User, 2: App\Models\User, 3: App\Models\Ticket, 4: int} the last one: when the agent was lost */
function forcedWhileLost(string $status, bool $supervisorIsFaster = false): array
{
    [$tenantId, $payments, , $admin, $agent] = rescueScene();
    $ticket = rescueTicketHeldBy($payments, $agent, $admin);
    heartbeatLost($tenantId, $agent);
    $lost = relayOutboxRow('agent.status_changed');
    $since = (int) app(AgentStatus::class)->lostSince($agent->identifier());
    if (! $supervisorIsFaster) {
        statusEvent($lost);
    }
    app(AgentStatus::class)->force($admin, $agent->identifier(), $status);
    $forced = relayOutboxRow('agent.status_changed');
    if ($supervisorIsFaster) {
        statusEvent($lost);
    }
    statusEvent($forced);

    return [$tenantId, $admin, $agent, $ticket, $since];
}

it('FR-16a: a loss goes on counting under a status that a supervisor sets: the silent agent\'s ticket is rescued', function (string $status, bool $auto, bool $supervisorIsFaster): void {
    [$tenantId, , $agent, $ticket, $since] = forcedWhileLost($status, $supervisorIsFaster);
    app(App\Support\Settings\SettingsRepository::class)->set('routing.rescue.auto', $auto, tenantSurface: false);
    expect(app(RescueTimers::class)->score($tenantId, HeartbeatRescue::KIND, $agent->identifier()))->toBeBetween($since + 599, $since + 601);

    expect(app(HeartbeatRescue::class)->visit($agent->identifier()))->toBe(['flagged' => 1, 'returned' => (int) $auto, 'outcome' => $auto ? 'returned' : 'flagged'])
        ->and($ticket->fresh()->assignee_id)->toBe($auto ? null : $agent->identifier())
        ->and(app(RescueFlags::class)->live($ticket->identifier()) !== null)->toBe(! $auto)
        ->and(app(RescueTimers::class)->score($tenantId, HeartbeatRescue::KIND, $agent->identifier()))->toBeNull();
})->with(['away', 'offline'])->with(['auto return off' => false, 'auto return on' => true])->with(['the loss is handled first' => false, 'the supervisor is faster than the event' => true]);

it('FR-16a: under a status that a supervisor set, a browser that is there again keeps the tickets', function (string $status, bool $auto): void {
    [$tenantId, , $agent, $ticket] = forcedWhileLost($status);
    app(App\Support\Settings\SettingsRepository::class)->set('routing.rescue.auto', $auto, tenantSurface: false);
    app(AgentStatus::class)->heartbeat($agent);

    expect(app(HeartbeatRescue::class)->visit($agent->identifier()))->toBe(['flagged' => 0, 'returned' => 0, 'outcome' => 'released'])
        ->and(DB::table('rescue_flags')->count())->toBe(0)
        ->and($ticket->fresh()->assignee_id)->toBe($agent->identifier())
        ->and(app(RescueTimers::class)->score($tenantId, HeartbeatRescue::KIND, $agent->identifier()))->toBeNull();
})->with(['away', 'offline'])->with(['auto return off' => false, 'auto return on' => true]);

it('FR-16a: the browser is asked again while the ticket is held', function (string $moment, int $flags): void {
    [, , $agent, $ticket] = forcedWhileLost('away');
    app(App\Support\Settings\SettingsRepository::class)->set('routing.rescue.auto', true, tenantSurface: false);
    $there = false;
    DB::listen(function ($event) use (&$there, $moment, $agent): void {
        if (! $there && str_contains($event->sql, $moment)) {
            $there = true;
            app(AgentStatus::class)->heartbeat($agent);
        }
    });

    app(HeartbeatRescue::class)->visit($agent->identifier());

    expect($there)->toBeTrue()->and(DB::table('rescue_flags')->count())->toBe($flags)
        ->and($ticket->fresh()->assignee_id)->toBe($agent->identifier());
})->with(['before the flag' => ['FOR NO KEY UPDATE', 0], 'before the return' => ['insert into "rescue_flags"', 1]]);

it('FR-16a: a supervisor\'s status over a browser that went silent, before anybody wrote that down, does not hide the loss', function (string $status, bool $onlineBySupervisor): void {
    [$tenantId, $payments, , $admin, $agent] = rescueScene();
    $ticket = rescueTicketHeldBy($payments, $agent, $admin);
    app(AgentStatus::class)->set($agent, 'online');
    if ($onlineBySupervisor) {
        app(AgentStatus::class)->force($admin, $agent->identifier(), 'online');
    }
    DB::table('outbox')->update(['relayed_at' => DB::raw('now()')]);
    Redis::connection('volatile')->del(sprintf('t:%s:agent_heartbeat:%s', $tenantId, $agent->identifier()));

    app(AgentStatus::class)->force($admin, $agent->identifier(), $status);
    foreach (DB::table('outbox')->where('name', 'agent.status_changed')->whereNull('relayed_at')->orderBy('id')->get() as $row) {
        DB::table('events')->insert(['id' => $row->id, 'tenant_id' => $row->tenant_id, 'name' => $row->name, 'schema_version' => 1, 'payload' => $row->payload]);
        statusEvent($row->id);
    }

    expect(app(RescueTimers::class)->score($tenantId, HeartbeatRescue::KIND, $agent->identifier()))->not->toBeNull()
        ->and(app(HeartbeatRescue::class)->visit($agent->identifier())['outcome'])->toBe('flagged')
        ->and(app(RescueFlags::class)->live($ticket->identifier()))->not->toBeNull();
})->with(['away', 'offline'])->with(['Online by choice' => false, 'Online by a supervisor' => true]);

it('FR-16a: the row alone tells of a loss under a supervisor\'s status, however old it is, until another status ends it', function (string $by): void {
    [$tenantId, $payments, , $admin, $agent] = rescueScene();
    rescueTicketHeldBy($payments, $agent, $admin);
    heartbeatLost($tenantId, $agent);
    $since = (int) app(AgentStatus::class)->lostSince($agent->identifier());
    DB::table('outbox')->update(['relayed_at' => DB::raw('now()')]); // and the event log does not have it: no log tells of it
    app(AgentStatus::class)->force($admin, $agent->identifier(), 'away');

    expect(app(AgentStatus::class)->lostSince($agent->identifier()))->toBe($since)
        ->and(app(RescueTimers::class)->rebuild($tenantId, 10))->toBe(1);

    $by === 'the agent' ? app(AgentStatus::class)->set($agent, 'away') : app(AgentStatus::class)->force($admin, $agent->identifier(), 'online');
    expect(DB::table('agent_statuses')->where('user_id', $agent->identifier())->value('lost_since'))->toBeNull();
})->with(['the agent', 'a supervisor who sets Online']);

it('FR-16a: an agent who goes Online in the very moment when a supervisor sets a status is not written down as lost', function (string $when): void {
    [$tenantId, $payments, , $admin, $agent] = rescueScene();
    rescueTicketHeldBy($payments, $agent, $admin);
    $asked = 0;
    if ($when === 'Online is written, the supervisor comes at once') {
        app(AgentStatus::class)->set($agent, 'away');
        DB::listen(function ($event) use (&$asked, $admin, $agent): void {
            if (str_contains($event->sql, 'insert into "outbox"') && ++$asked === 1) {
                app(AgentStatus::class)->force($admin, $agent->identifier(), 'away');
            }
        });
        app(AgentStatus::class)->set($agent, 'online');
    } else {
        app(AgentStatus::class)->set($agent, 'online');
        Redis::connection('volatile')->del(sprintf('t:%s:agent_heartbeat:%s', $tenantId, $agent->identifier()));
        // The first question reads the row, the second one belongs to the write of the loss.
        DB::connection()->beforeExecuting(function (string $query) use (&$asked, $agent): void {
            if (str_contains($query, 'agent_statuses') && ++$asked === 2) {
                app(AgentStatus::class)->set($agent, 'online');
            }
        });
        app(AgentStatus::class)->force($admin, $agent->identifier(), 'away');
    }

    expect($asked)->toBeGreaterThan(1)
        ->and(app(AgentStatus::class)->lostSince($agent->identifier()))->toBeNull()
        ->and(DB::table('outbox')->where('name', 'agent.status_changed')->where('payload->reason', 'heartbeat_lost')->count())->toBe(0);
})->with(['Online is written, the supervisor comes at once', 'the browser was silent, and Online comes before the loss is written']);

it('FR-16a: a supervisor\'s Away or Offline starts nothing for an agent who was not lost', function (string $status, string $before): void {
    [$tenantId, $payments, , $admin, $agent] = rescueScene();
    rescueTicketHeldBy($payments, $agent, $admin);
    if ($before !== 'present' && $before !== 'Away by choice') {
        heartbeatLost($tenantId, $agent);
        statusEvent(relayOutboxRow('agent.status_changed'));
    }
    $before === 'set Online by a supervisor'
        ? app(AgentStatus::class)->force($admin, $agent->identifier(), 'online')
        : app(AgentStatus::class)->set($agent, $before === 'Away by choice' ? 'away' : 'online');
    statusEvent(relayOutboxRow('agent.status_changed'));
    app(AgentStatus::class)->heartbeat($agent); // the browser is there
    app(AgentStatus::class)->force($admin, $agent->identifier(), $status);
    statusEvent(relayOutboxRow('agent.status_changed'));
    Redis::connection('volatile')->del(sprintf('t:%s:agent_heartbeat:%s', $tenantId, $agent->identifier())); // the browser is closed later
    rescueTicketHeldBy($payments, $agent, $admin);
    runListProjector(relayOutboxRow('ticket.assigned')); // and gets one more ticket

    expect(app(RescueTimers::class)->score($tenantId, HeartbeatRescue::KIND, $agent->identifier()))->toBeNull()
        ->and(app(HeartbeatRescue::class)->visit($agent->identifier())['outcome'])->toBe('released')
        ->and(app(RescueTimers::class)->rebuild($tenantId, 10))->toBe(0);
})->with(['away', 'offline'])->with(['present', 'Away by choice', 'came back', 'set Online by a supervisor']);

it('FR-16a: a supervisor who sets the status in the middle of the look at it does not hide the loss', function (): void {
    [$tenantId, $payments, , $admin, $agent] = rescueScene();
    rescueTicketHeldBy($payments, $agent, $admin);
    heartbeatLost($tenantId, $agent);
    $lost = relayOutboxRow('agent.status_changed');
    $forced = false;
    DB::listen(function ($event) use (&$forced, $agent, $admin): void {
        if (! $forced && str_contains($event->sql, 'from "agent_statuses"')) {
            $forced = true;
            app(AgentStatus::class)->force($admin, $agent->identifier(), 'away');
        }
    });

    statusEvent($lost);
    statusEvent(relayOutboxRow('agent.status_changed'));

    expect($forced)->toBeTrue()
        ->and(app(RescueTimers::class)->score($tenantId, HeartbeatRescue::KIND, $agent->identifier()))->not->toBeNull();
});

it('FR-16a / FS-01: the rebuild of the timers finds a loss under a supervisor\'s status, with its own deadline', function (string $status, bool $relayed): void {
    [$tenantId, $admin, $agent, , $since] = forcedWhileLost($status);
    if ($relayed) {
        DB::table('outbox')->update(['relayed_at' => DB::raw('now()')]);
    }
    app(AgentStatus::class)->force($admin, $agent->identifier(), $status); // twice: the loss is not the last event but one
    app(RescueTimers::class)->disarm($tenantId, HeartbeatRescue::KIND, $agent->identifier());

    expect(app(RescueTimers::class)->rebuild($tenantId, 10))->toBe(1)
        ->and(app(RescueTimers::class)->score($tenantId, HeartbeatRescue::KIND, $agent->identifier()))->toBeBetween($since + 599, $since + 601);
})->with(['away', 'offline'])->with(['the outbox is relayed' => true, 'the outbox is not cleared yet' => false]);

it('FR-16a: a ticket that a lost agent gets is asked for, also under a supervisor\'s status', function (): void {
    [$tenantId, $admin, $agent, $ticket] = forcedWhileLost('away');
    app(HeartbeatRescue::class)->visit($agent->identifier());
    $second = rescueTicketHeldBy((string) $ticket->department_id, $agent, $admin);
    runListProjector(relayOutboxRow('ticket.assigned'));

    expect(app(RescueTimers::class)->score($tenantId, HeartbeatRescue::KIND, $agent->identifier()))->not->toBeNull()
        ->and(app(HeartbeatRescue::class)->visit($agent->identifier())['flagged'])->toBe(1)
        ->and(app(RescueFlags::class)->live($second->identifier()))->not->toBeNull();
});
