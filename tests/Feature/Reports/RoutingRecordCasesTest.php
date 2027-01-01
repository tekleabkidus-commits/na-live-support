<?php

declare(strict_types=1);

use App\Domain\Inbox\Status\AgentStatus;
use App\Domain\Org\Seeding\OrganizationSeeder;
use App\Domain\Org\Structure\QueueWriter;
use App\Domain\Routing\Pipeline\RoutingPipeline;
use App\Domain\Routing\Record\RecordReader;
use App\Domain\Routing\Reopen\CourtesyHold;
use App\Domain\Tickets\Assignment\AssignTicket;
use App\Domain\Tickets\Creation\CreateTicket;
use App\Domain\Tickets\Creation\NewTicket;
use App\Domain\Tickets\Creation\TicketSource;
use App\Domain\Tickets\Reopen\ReopenTicket;
use App\Domain\Tickets\Transitions\TicketStatus;
use App\Domain\Tickets\Transitions\TicketTransitionService;
use App\Domain\Tickets\Transitions\TransitionContext;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| B5-C10, B5-C11 (Doc 11 FR-12, FR-17, EC-04, EC-08, SEC-02) — "Why is this ticket here?" in the three hard cases
|--------------------------------------------------------------------------
|
| The live floor opens the record of Doc 11. The cases in which the order of a queue looks wrong from outside are the ones
| the record exists for, so what it says there is read here as a supervisor reads it, and as somebody without the right to
| people's figures does.
|
*/

/** @return array{0: Tenant, 1: string, 2: string, 3: User} the company, payments, its queue, somebody who may set up queues */
function recordCompany(): array
{
    $tenant = createTenant();
    app(OrganizationSeeder::class)->seed();
    $payments = (string) DB::table('departments')->where('slug', 'payments')->value('id');

    return [$tenant, $payments, (string) DB::table('departments')->where('id', $payments)->value('default_queue_id'), ticketActor(['org.queues.manage'], 'Fixture Record Keeper')];
}

/** @return list<string> the sentences of a record as this reader gets them */
function sentencesFor(User $reader, string $ticketId, string $recordId): array
{
    app()->setLocale('en');
    $record = app(RecordReader::class)->forViewer($reader, $ticketId, $recordId);
    expect($record)->not->toBeNull();

    return array_values(array_filter(array_column($record['steps'], 'sentence'), is_string(...)));
}

it('says that it holds for a language nobody online speaks, and then that thirty minutes outranked it (B5-C10, EC-04, FR-12)', function (): void {
    [$tenant, $payments, $queue, $admin] = recordCompany();
    $writer = app(QueueWriter::class);
    $writer->update($queue, ['assignment_strategy' => 'skill_based', 'skill_matchers' => [['attribute' => 'language', 'requirement' => 'match']], 'skill_fallback' => 'wait'], $admin->identifier());
    $agent = ticketActor(['tickets.view'], 'Fixture English Only');
    $writer->addMember($queue, $agent->identifier(), $admin->identifier());
    DB::table('user_skills')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $agent->getAttribute('tenant_id'), 'user_id' => $agent->identifier(), 'languages' => '{en}', 'department_ids' => '{}']);
    app(AgentStatus::class)->set($agent, 'online');
    [, $conversation] = conversationFixture();
    DB::table('messages')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $tenant->identifier(), 'conversation_id' => $conversation->identifier(), 'direction' => 'in', 'author_type' => 'customer', 'kind' => 'text', 'body' => '[FIXTURE] ሰላም', 'language' => 'am']);
    $ticket = app(CreateTicket::class)->create(new NewTicket($conversation, TicketSource::Agent, departmentId: $payments));

    $held = app(RoutingPipeline::class)->route($ticket, 'created', ['explicit_department_id' => $payments]);
    expect($held['outcome'])->toBe('waiting');
    $supervisor = ticketActor(['tickets.view', 'reports.agents.individual'], 'Fixture Record Reader');
    $said = implode("\n", sentencesFor($supervisor, $ticket->identifier(), $held['record_id']));
    expect($said)->toContain('1 online, 0 with the skill → holding for a matching agent');

    // Half an hour later: the cap is above every other rule, the language included.
    commitFixtures(); // the waiting time is the database's own stamp; only the platform may set it back
    try {
        bindTenant($tenant);
        DB::connection('pgsql_platform')->table('tickets')->where('id', $ticket->identifier())->update(['queued_at' => DB::raw("clock_timestamp() - interval '31 minutes'")]);
        $late = app(RoutingPipeline::class)->route($ticket->fresh(), 'availability', ['explicit_department_id' => $payments]);
        $said = implode("\n", sentencesFor($supervisor, $ticket->identifier(), $late['record_id']));
        expect($late['outcome'])->toBe('assigned')->and($late['assigned_to'])->toBe($agent->identifier())
            ->and($said)->toContain('Waited past the 30-minute cap — promoted to the head of the queue, every boost outranked.');
    } finally {
        cleanupTenants([$tenant->identifier()]);
    }
});

it('says for whom a reopened ticket is kept and how long, and never the name to somebody without that right (B5-C10, B5-C11, EC-08, SEC-02)', function (): void {
    [, $payments] = recordCompany();
    $agent = ticketActor(['tickets.view', 'tickets.assign', 'tickets.assign_self', 'tickets.status.change', 'tickets.reopen'], 'Fixture Courtesy');
    [, $conversation] = conversationFixture();
    $ticket = app(CreateTicket::class)->create(new NewTicket($conversation, TicketSource::Agent, departmentId: $payments));
    app(AssignTicket::class)->claim($ticket, $agent);
    app(TicketTransitionService::class)->transition($ticket->fresh(), TicketStatus::Resolved, TransitionContext::staff($agent));
    app(AgentStatus::class)->set($agent, 'away');
    app(ReopenTicket::class)->reopenByStaff($ticket->fresh(), $agent, 'the customer wrote back — fixture');
    $hold = (string) app(CourtesyHold::class)->onReopened($ticket->fresh());

    $supervisor = ticketActor(['tickets.view', 'reports.agents.individual'], 'Fixture Record Reader');
    $plain = ticketActor(['tickets.view'], 'Fixture Plain Reader');
    foreach ([$supervisor, $plain] as $reader) {
        expect(implode("\n", sentencesFor($reader, $ticket->identifier(), $hold)))->toContain('The previous assignee is away — holding 15 minutes for them before re-routing.');
    }
    $seen = static fn (User $reader): string => (string) json_encode(app(RecordReader::class)->forViewer($reader, $ticket->identifier(), $hold));
    expect($seen($supervisor))->toContain($agent->identifier())
        ->and($seen($plain))->not->toContain($agent->identifier());
});
