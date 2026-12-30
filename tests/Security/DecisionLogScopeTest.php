<?php

declare(strict_types=1);

use App\Domain\Ai\Config\ConfigVersions;
use App\Domain\Ai\DecisionLog\DecisionWriter;
use App\Domain\Ai\Supervisor\SupervisorLog;
use App\Domain\Org\Seeding\OrganizationSeeder;
use App\Models\Conversation;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Rbac\CapabilityCacheInvalidator;
use App\Support\Rbac\Scopes\MembershipSource;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| Doc 03 FR-03 (tickets scope), Doc 08 BR-03 — the AI decision log and the numbers beside it
|--------------------------------------------------------------------------
| A row about a conversation or a ticket outside the viewer's tickets scope is absent. What tells of
| responsible gaming is absent for a person without customers.rg_flag.view, and no number, group or
| neighbour row says that something is missing.
*/

/** @param list<string> $keys */
function decisionLogViewer(string $level, bool $rg = false, array $keys = ['ai.decisions.view', 'tickets.view']): User
{
    $keys = [...$keys, ...($rg ? ['customers.rg_flag.view'] : [])];
    $role = Role::query()->firstOrCreate(['name' => 'Log '.$level.' '.md5(implode($keys))], [
        'color' => 'role-agent', 'permissions' => $keys, 'scopes' => $level === 'none' ? [] : ['tickets' => $level],
    ]);
    $viewer = User::factory()->create();
    $viewer->forceFill(['role_id' => $role->getKey()])->save();
    app(CapabilityCacheInvalidator::class)->forgetUser($viewer);

    return $viewer;
}

/** @return array{tenant: Tenant, id: string, mine: string, other: string} "mine" is the department every viewer of this file reaches */
function decisionLogScene(): array
{
    $tenant = createTenant();
    app(OrganizationSeeder::class)->seed();
    activateTenant($tenant);
    $mine = (string) DB::table('departments')->where('slug', 'payments')->value('id');
    app()->instance(MembershipSource::class, new class($mine) implements MembershipSource
    {
        public function __construct(private readonly string $department) {}

        public function teamIdsFor(User $user): array
        {
            return [];
        }

        public function departmentIdsFor(User $user): array
        {
            return [$this->department];
        }

        public function teamReachDepartmentIdsFor(User $user): array
        {
            return [$this->department];
        }
    });

    return ['tenant' => $tenant, 'id' => $tenant->identifier(), 'mine' => $mine, 'other' => (string) DB::table('departments')->where('slug', 'deposits')->value('id')];
}

function decisionLogChat(string $tenantId): Conversation
{
    return anotherConversation($tenantId, 'log-'.Str::random(8), enforcedCustomer($tenantId, '2026-06-01 10:00:00+00'));
}

/** @param array<string, mixed> $with */
function decisionLogRow(array $with = []): string
{
    $record = decisionFixture($with);
    $writer = app(DecisionWriter::class);
    $writer->record($record);
    $writer->flush();

    return $record->id;
}

/** @return list<string> the ids the list gives this viewer, newest first */
function decisionLogIds(Tenant $tenant, User $viewer, string $query = ''): array
{
    $response = test()->actingAs($viewer, 'staff')->getJson('https://localhost/api/staff/ai/decisions?limit=100'.$query)->assertOk();
    bindTenant($tenant);

    return array_column($response->json('data'), 'id');
}

/** @return array<string, mixed> the props of the page */
function decisionLogPage(Tenant $tenant, User $viewer): array
{
    $props = [];
    test()->actingAs($viewer, 'staff')->get('https://localhost/admin/ai/decisions')->assertOk()
        ->assertInertia(function ($page) use (&$props) {
            $props = $page->toArray()['props'];

            return $page;
        });
    bindTenant($tenant);

    return $props;
}

/** @param array<string, mixed> $values */
function decisionLogThresholds(string $key, array $values): void
{
    $actor = User::factory()->create()->identifier();
    $configs = app(ConfigVersions::class);
    $configs->publish($configs->draft('thresholds', $key, $values + ['chatbot_enabled' => true, 'handoff_below' => 0.6, 'auto_resolve_min' => 0.85, 'spam_min' => 0.9], $actor), $actor);
}

it('Doc 03 FR-03: below scope All a row about a conversation or a ticket outside the scope is absent; a row that names neither stays', function (string $level) {
    $s = decisionLogScene();
    $viewer = decisionLogViewer($level);
    $mine = ['assignee_id' => $viewer->identifier(), 'department_id' => $s['mine']];
    $theirs = ['department_id' => $s['other']];
    $in = decisionLogChat($s['id']);
    [$inTicket] = inboxTicketRow($s['id'], $in, 'open', $mine);
    $out = decisionLogChat($s['id']);
    [$outTicket] = inboxTicketRow($s['id'], $out, 'open', $theirs);
    $both = decisionLogChat($s['id']);
    [$old] = inboxTicketRow($s['id'], $both, 'closed', $theirs);
    inboxTicketRow($s['id'], $both, 'open', $mine);
    $ticketless = decisionLogChat($s['id']);

    $seen = [
        decisionLogRow(['conversationId' => $in->identifier()]),
        decisionLogRow(['ticketId' => $inTicket->identifier()]),
        decisionLogRow(['conversationId' => $in->identifier(), 'ticketId' => $inTicket->identifier()]),
        decisionLogRow(['conversationId' => $both->identifier()]),
        decisionLogRow(['surface' => 'supervisor', 'task' => 'anomaly_scan', 'action' => 'anomaly_scan']),
    ];
    $hidden = [
        decisionLogRow(['conversationId' => $out->identifier()]),
        decisionLogRow(['ticketId' => $outTicket->identifier()]),
        decisionLogRow(['conversationId' => $both->identifier(), 'ticketId' => $old->identifier()]),
        decisionLogRow(['conversationId' => $ticketless->identifier()]),
    ];

    expect(decisionLogIds($s['tenant'], $viewer))->toEqualCanonicalizing($seen)
        ->and(decisionLogIds($s['tenant'], decisionLogViewer('All')))->toEqualCanonicalizing([...$seen, ...$hidden])
        ->and(decisionLogIds($s['tenant'], decisionLogViewer('none')))->toBe([$seen[4]]);
})->with(['Own', 'Team', 'Dept']);

dataset('rows that tell of responsible gaming', [
    'the classification that decided it' => [['action' => 'rg_override', 'intent' => 'complaint', 'rgRisk' => 0.95]],
    'the same, after the threshold was raised' => [['action' => 'rg_override', 'intent' => 'complaint', 'rgRisk' => 0.7]],
    'the handover of the override' => [['action' => 'handoff', 'intent' => 'rg_risk', 'confidence' => 0.95, 'rgRisk' => 0.95]],
    'the handover of the override, whatever its topic' => [['action' => 'handoff', 'intent' => null, 'confidence' => 0.95]],
    'the topic, with a low number' => [['action' => 'chatbot_turn', 'intent' => 'rg_risk', 'rgRisk' => 0.1]],
    'the topic on a handover without a number' => [['task' => 'chatbot_turn', 'action' => 'handoff', 'intent' => 'rg_risk']],
    'the topic on a locked draft' => [['surface' => 'copilot', 'task' => 'draft_reply', 'action' => 'low_confidence_locked', 'intent' => 'rg_risk']],
    'the bot handed over for this reason' => [['task' => 'chatbot_turn', 'action' => 'handoff', 'intent' => 'complaint', 'rgRisk' => 0.5, 'responsePayload' => ['model_reason' => 'rg_risk']]],
    'the handover for this reason' => [['task' => 'chatbot_turn', 'action' => 'handoff', 'intent' => 'complaint', 'responsePayload' => ['handoff_reason' => 'rg_risk']]],
    'the rule of its day said so, another action was taken' => [['action' => 'copilot_context', 'intent' => 'complaint', 'rgRisk' => 0.65, 'responsePayload' => ['policy' => 'rg_override']]],
    'a high number with another action' => [['action' => 'copilot_context', 'intent' => 'complaint', 'rgRisk' => 0.95]],
    'a number exactly on the threshold' => [['action' => 'copilot_context', 'intent' => 'complaint', 'rgRisk' => 0.8]],
]);

it('Doc 08 BR-03: a row that tells of responsible gaming is absent without the RG key, and shown with it', function (array $row) {
    $s = decisionLogScene();
    $ordinary = decisionLogRow(['intent' => 'complaint', 'action' => 'chatbot_turn', 'rgRisk' => 0.2]);
    $telling = decisionLogRow($row);

    expect(decisionLogIds($s['tenant'], decisionLogViewer('All')))->toBe([$ordinary])
        ->and(decisionLogIds($s['tenant'], decisionLogViewer('All', rg: true)))->toBe([$telling, $ordinary]);
})->with('rows that tell of responsible gaming');

it('the other rows of such a message are absent too: a lonely row would say that one is missing', function () {
    $s = decisionLogScene();
    $chat = decisionLogChat($s['id'])->identifier();
    [$message, $next] = [(string) Str::uuid7(), (string) Str::uuid7()];
    $rows = [
        decisionLogRow(['conversationId' => $chat, 'messageId' => $message, 'action' => 'rg_override', 'intent' => 'complaint', 'rgRisk' => 0.95]),
        decisionLogRow(['conversationId' => $chat, 'messageId' => $message, 'action' => 'copilot_context', 'intent' => 'complaint', 'rgRisk' => 0.2]),
        app(SupervisorLog::class)->write('anomaly_scan', 'sentiment_watch', ['sentiment' => -2, 'intent' => 'complaint'], $chat, messageId: $message),
    ];
    $later = decisionLogRow(['conversationId' => $chat, 'messageId' => $next, 'action' => 'copilot_context', 'intent' => 'deposits', 'rgRisk' => 0.0]);

    expect(decisionLogIds($s['tenant'], decisionLogViewer('All')))->toBe([$later])
        ->and(decisionLogIds($s['tenant'], decisionLogViewer('All', rg: true)))->toHaveCount(count($rows) + 1);
});

it('the whole case is absent, from the message that caused it to the end of its ticket: no row of it stands alone', function () {
    $s = decisionLogScene();
    registerFakeChannel();
    $chat = decisionLogChat($s['id']);
    $id = $chat->identifier();
    $message = static fn (): string => reopenCustomerMessage($s['id'], $id);
    $classified = static fn (string $message, string $action, string $policy, float $risk): string => decisionLogRow(['conversationId' => $id, 'messageId' => $message, 'intent' => 'complaint', 'action' => $action, 'rgRisk' => $risk,
        'responsePayload' => ['classification' => ['intent' => 'complaint', 'sentiment' => -2, 'urgency' => 1, 'spam' => 0.0, 'rg_risk' => $risk, 'confidence' => 0.9], 'policy' => $policy]]);
    $before = decisionLogRow(['conversationId' => $id, 'messageId' => $message(), 'action' => 'chatbot_turn', 'intent' => 'deposits', 'rgRisk' => 0.1]);

    // The real override, the real subject of its ticket, the next message, a summary, a pre-score, the real sentiment watch.
    $cause = $message();
    app(App\Domain\Ai\Rg\RgOverride::class)->execute($classified($cause, 'rg_override', 'rg_override', 0.95), $id, $cause, 'en', ['rg_risk' => 0.95]);
    $ticket = (string) DB::table('ai_decisions')->where('message_id', $cause)->where('action', 'handoff')->value('ticket_id');
    DB::table('messages')->where('conversation_id', $id)->where('author_type', 'customer')->update(['body' => '[FIXTURE] a question']);
    copilotDriver(new App\Domain\Ai\Providers\ProviderResponse('A fixture subject', 1, 1));
    app()->call([new App\Jobs\Ai\GenerateTicketSubject(relayOutboxRow('ticket.created')), 'handle']);
    $classified($message(), 'copilot_context', 'eligible', 0.0);
    decisionLogRow(['surface' => 'copilot', 'task' => 'summarize_thread', 'action' => 'artifact', 'conversationId' => $id]);
    app(SupervisorLog::class)->write('qa_prescore', 'qa_prescore', ['score' => 70], null, $ticket);
    expect(app(App\Domain\Ai\Supervisor\SentimentWatch::class)->run()['items'])->toHaveCount(1);
    $elsewhere = decisionLogRow(['conversationId' => decisionLogChat($s['id'])->identifier(), 'action' => 'chatbot_turn', 'intent' => 'deposits']);

    [$without, $with] = [decisionLogViewer('All'), decisionLogViewer('All', rg: true)];
    expect(DB::table('ai_decisions')->where('ticket_id', $ticket)->where('task', 'generate_subject')->count())->toBe(1)
        ->and(decisionLogIds($s['tenant'], $with))->toHaveCount(9)
        ->and(decisionLogIds($s['tenant'], $without))->toBe([$elsewhere, $before])
        ->and(decisionLogPage($s['tenant'], $without)['counts']['today'])->toBe(2);

    // The end of the ticket is the end of the case: what comes later is an ordinary row; the ticket's own rows stay absent.
    decisionLogMove($ticket, 'open', 'resolved', 'closed');
    app(SupervisorLog::class)->write('qa_prescore', 'qa_prescore', ['score' => 71], null, $ticket);
    $after = $classified($message(), 'chatbot_turn', 'eligible', 0.0);
    expect(decisionLogIds($s['tenant'], $without))->toBe([$after, $elsewhere, $before])
        ->and(decisionLogIds($s['tenant'], $with))->toHaveCount(11);
});

/** The steps of a ticket through the real doors of Doc 06. */
function decisionLogMove(string $ticketId, string ...$to): void
{
    foreach ($to as $status) {
        $ticket = App\Models\Ticket::query()->findOrFail($ticketId);
        $status === 'reopened'
            ? app(App\Domain\Tickets\Reopen\ReopenTicket::class)->reopenByStaff($ticket, grantAllPermissions(User::factory()->create()), '[FIXTURE] the customer asked again')
            : app(App\Domain\Tickets\Transitions\TicketTransitionService::class)->transition($ticket, App\Domain\Tickets\Transitions\TicketStatus::from($status), App\Domain\Tickets\Transitions\TransitionContext::system('test_close'));
    }
}

/** A row about a new customer message of this chat, or about this one. */
function decisionLogTurn(string $tenantId, string $chat, string $action = 'chatbot_turn', ?string $message = null, int $sentiment = 0): string
{
    return decisionLogRow(['conversationId' => $chat, 'messageId' => $message ?? reopenCustomerMessage($tenantId, $chat), 'action' => $action, 'intent' => 'complaint', 'rgRisk' => $action === 'rg_override' ? 0.95 : 0.0,
        'responsePayload' => ['classification' => ['sentiment' => $sentiment], 'policy' => $action === 'rg_override' ? 'rg_override' : 'eligible']]);
}

/** The handover row of the override: it names the ticket. */
function decisionLogHandover(string $chat, string $message, string $ticket): string
{
    return decisionLogRow(['conversationId' => $chat, 'messageId' => $message, 'ticketId' => $ticket, 'action' => 'handoff', 'intent' => 'rg_risk', 'responsePayload' => ['rg_override' => true]]);
}

it('a ticket that was opened again is not at its end, although it keeps the time of its first closing', function () {
    $s = decisionLogScene();
    $chat = decisionLogChat($s['id']);
    $id = $chat->identifier();
    $viewer = decisionLogViewer('All');
    $cause = reopenCustomerMessage($s['id'], $id);
    decisionLogTurn($s['id'], $id, 'rg_override', $cause);
    [$ticket] = inboxTicketRow($s['id'], $chat, 'open');
    decisionLogHandover($id, $cause, $ticket->identifier());

    decisionLogMove($ticket->identifier(), 'resolved', 'closed');
    $between = decisionLogTurn($s['id'], $id);
    expect(decisionLogIds($s['tenant'], $viewer))->toBe([$between]);

    decisionLogMove($ticket->identifier(), 'reopened');
    decisionLogTurn($s['id'], $id, 'copilot_context');
    decisionLogRow(['surface' => 'copilot', 'task' => 'summarize_thread', 'action' => 'artifact', 'conversationId' => $id]);
    expect(decisionLogIds($s['tenant'], $viewer))->toBe([]);

    decisionLogMove($ticket->identifier(), 'resolved', 'closed');
    $after = decisionLogTurn($s['id'], $id);
    expect(decisionLogIds($s['tenant'], $viewer))->toBe([$after]);
});

it('a case in a chat that already has an open ticket lasts to the end of that ticket; the rows before it stay', function () {
    $s = decisionLogScene();
    $chat = decisionLogChat($s['id']);
    $id = $chat->identifier();
    [$ticket] = inboxTicketRow($s['id'], $chat, 'open');
    $before = [decisionLogTurn($s['id'], $id, 'copilot_context'), decisionLogRow(['surface' => 'copilot', 'task' => 'generate_subject', 'action' => 'subject_written', 'conversationId' => $id, 'ticketId' => $ticket->identifier()])];
    decisionLogTurn($s['id'], $id, 'rg_override');   // no row names a ticket: the chat has one already
    decisionLogTurn($s['id'], $id, 'copilot_context');
    decisionLogRow(['surface' => 'copilot', 'task' => 'draft_reply', 'action' => 'artifact', 'conversationId' => $id]);

    $viewer = decisionLogViewer('All');
    expect(decisionLogIds($s['tenant'], $viewer))->toBe(array_reverse($before));

    decisionLogMove($ticket->identifier(), 'resolved', 'closed');
    decisionLogRow(['surface' => 'supervisor', 'task' => 'qa_prescore', 'action' => 'qa_prescore', 'conversationId' => $id, 'ticketId' => $ticket->identifier()]);
    $after = decisionLogTurn($s['id'], $id);
    expect(decisionLogIds($s['tenant'], $viewer))->toBe([$after, ...array_reverse($before)]);
});

it('a case goes on in the ticket that its ticket was merged into, and ends with that one', function (int $merges) {
    $s = decisionLogScene();
    $customer = enforcedCustomer($s['id'], '2026-06-01 10:00:00+00');
    $chat = anotherConversation($s['id'], 'log-'.Str::random(8), $customer);
    $id = $chat->identifier();
    $before = decisionLogTurn($s['id'], $id);
    $cause = reopenCustomerMessage($s['id'], $id);
    decisionLogTurn($s['id'], $id, 'rg_override', $cause);
    [$ticket] = inboxTicketRow($s['id'], $chat, 'open');
    decisionLogHandover($id, $cause, $ticket->identifier());

    $actor = grantAllPermissions(User::factory()->create());
    for ($i = 0; $i < $merges; $i++) {
        [$next] = inboxTicketRow($s['id'], anotherConversation($s['id'], 'log-'.Str::random(8), $customer), 'open');
        app(App\Domain\Tickets\Merge\MergeTickets::class)->merge([$ticket->refresh()], $next, $actor);
        $ticket = $next;
    }
    decisionLogTurn($s['id'], $id);
    $viewer = decisionLogViewer('All');
    expect(decisionLogIds($s['tenant'], $viewer))->toBe([$before]);

    decisionLogMove($ticket->identifier(), 'resolved', 'closed');
    $after = decisionLogTurn($s['id'], $id);
    expect(decisionLogIds($s['tenant'], $viewer))->toBe([$after, $before]);
})->with(['one merge' => [1], 'a chain of two' => [2]]);

it('a chain of merges without an end keeps the case hidden', function () {
    $s = decisionLogScene();
    $customer = enforcedCustomer($s['id'], '2026-06-01 10:00:00+00');
    $chat = anotherConversation($s['id'], 'log-'.Str::random(8), $customer);
    $id = $chat->identifier();
    $before = decisionLogTurn($s['id'], $id);
    $cause = reopenCustomerMessage($s['id'], $id);
    decisionLogTurn($s['id'], $id, 'rg_override', $cause);
    [$ticket] = inboxTicketRow($s['id'], $chat, 'open');
    decisionLogHandover($id, $cause, $ticket->identifier());
    [$other] = inboxTicketRow($s['id'], anotherConversation($s['id'], 'log-'.Str::random(8), $customer), 'open');
    foreach ([[$ticket, $other], [$other, $ticket]] as [$from, $to]) {
        DB::table('tickets')->where('id', $from->identifier())->update(['merged_into' => $to->identifier()]);
    }
    decisionLogTurn($s['id'], $id);

    expect(decisionLogIds($s['tenant'], decisionLogViewer('All')))->toBe([$before]);
});

it('the order in which the queue writes the rows does not matter: the time of the message counts', function () {
    $s = decisionLogScene();
    $chat = decisionLogChat($s['id']);
    $id = $chat->identifier();
    $before = decisionLogTurn($s['id'], $id);
    $cause = reopenCustomerMessage($s['id'], $id);
    [$ticket] = inboxTicketRow($s['id'], $chat, 'open');
    decisionLogRow(['surface' => 'copilot', 'task' => 'generate_subject', 'action' => 'subject_written', 'conversationId' => $id, 'ticketId' => $ticket->identifier()]);
    decisionLogRow(['surface' => 'copilot', 'task' => 'summarize_thread', 'action' => 'artifact', 'conversationId' => $id]);
    decisionLogTurn($s['id'], $id, 'copilot_context');
    decisionLogTurn($s['id'], $id, 'rg_override', $cause);
    decisionLogHandover($id, $cause, $ticket->identifier());

    expect(decisionLogIds($s['tenant'], decisionLogViewer('All')))->toBe([$before]);
});

it('the ticket before the case and the ticket after it keep their rows', function () {
    $s = decisionLogScene();
    $chat = decisionLogChat($s['id']);
    $id = $chat->identifier();
    $viewer = decisionLogViewer('All');
    $score = fn (string $ticket): string => decisionLogRow(['surface' => 'supervisor', 'task' => 'qa_prescore', 'action' => 'qa_prescore', 'conversationId' => $id, 'ticketId' => $ticket]);

    [$first] = inboxTicketRow($s['id'], $chat, 'open');
    decisionLogMove($first->identifier(), 'resolved', 'closed');

    [$ticket] = inboxTicketRow($s['id'], $chat, 'open');
    $before = $score($ticket->identifier());
    $cause = reopenCustomerMessage($s['id'], $id);
    decisionLogTurn($s['id'], $id, 'rg_override', $cause);
    decisionLogHandover($id, $cause, $ticket->identifier());
    decisionLogMove($ticket->identifier(), 'resolved', 'closed');

    $rows = [$before, $score($first->identifier())];
    [$next] = inboxTicketRow($s['id'], $chat, 'open');
    $rows = [...$rows, decisionLogTurn($s['id'], $id, 'copilot_context'), $score($next->identifier())];
    $score($ticket->identifier());

    expect(decisionLogIds($s['tenant'], $viewer))->toBe(array_reverse($rows));
});

it('another ticket of the chat never becomes the ticket of the case, also not when it is opened again or a row is written about the old message', function () {
    $s = decisionLogScene();
    $chat = decisionLogChat($s['id']);
    $id = $chat->identifier();
    $viewer = decisionLogViewer('All');
    [$first] = inboxTicketRow($s['id'], $chat, 'open');
    decisionLogMove($first->identifier(), 'resolved', 'closed');

    $cause = reopenCustomerMessage($s['id'], $id);
    decisionLogTurn($s['id'], $id, 'rg_override', $cause);
    [$ticket] = inboxTicketRow($s['id'], $chat, 'open');
    decisionLogHandover($id, $cause, $ticket->identifier());
    decisionLogMove($ticket->identifier(), 'resolved', 'closed');

    decisionLogMove($first->identifier(), 'reopened');
    $rows = [decisionLogTurn($s['id'], $id, 'copilot_context')];
    expect(decisionLogIds($s['tenant'], $viewer))->toBe($rows);

    decisionLogMove($first->identifier(), 'resolved', 'closed');
    [$next] = inboxTicketRow($s['id'], $chat, 'open');
    decisionLogRow(['conversationId' => $id, 'messageId' => $cause, 'action' => 'copilot_context', 'intent' => 'complaint', 'rgRisk' => 0.95, 'responsePayload' => ['policy' => 'rg_override']]);   // the old message, read again by a rule
    $rows[] = decisionLogRow(['surface' => 'copilot', 'task' => 'generate_subject', 'action' => 'subject_written', 'conversationId' => $id, 'ticketId' => $next->identifier()]);
    expect(decisionLogIds($s['tenant'], $viewer))->toBe(array_reverse($rows));
});

it('when no row names the ticket of the case, only the ticket that was open at its message is taken for it', function () {
    $s = decisionLogScene();
    $chat = decisionLogChat($s['id']);
    $id = $chat->identifier();
    $score = fn (string $ticket): string => decisionLogRow(['surface' => 'supervisor', 'task' => 'qa_prescore', 'action' => 'qa_prescore', 'conversationId' => $id, 'ticketId' => $ticket]);
    [$first] = inboxTicketRow($s['id'], $chat, 'open');
    decisionLogMove($first->identifier(), 'resolved', 'closed');
    [$ticket] = inboxTicketRow($s['id'], $chat, 'open');
    $cause = reopenCustomerMessage($s['id'], $id);
    decisionLogTurn($s['id'], $id, 'rg_override', $cause);
    decisionLogMove($ticket->identifier(), 'resolved', 'closed');

    [$next] = inboxTicketRow($s['id'], $chat, 'open');
    decisionLogRow(['conversationId' => $id, 'messageId' => $cause, 'action' => 'copilot_context', 'rgRisk' => 0.95, 'responsePayload' => ['policy' => 'rg_override']]);   // the old message, read again by a rule
    $score($ticket->identifier());
    $rows = [$score($first->identifier()), $score($next->identifier())];

    expect(decisionLogIds($s['tenant'], decisionLogViewer('All')))->toBe(array_reverse($rows));
});

it('what is written after the end about a message inside the case is absent too', function () {
    $s = decisionLogScene();
    $chat = decisionLogChat($s['id']);
    $id = $chat->identifier();
    $cause = reopenCustomerMessage($s['id'], $id);
    decisionLogTurn($s['id'], $id, 'rg_override', $cause);
    [$ticket] = inboxTicketRow($s['id'], $chat, 'open');
    decisionLogHandover($id, $cause, $ticket->identifier());
    decisionLogTurn($s['id'], $id, 'copilot_context', sentiment: -2);   // an ordinary angry message
    decisionLogMove($ticket->identifier(), 'resolved', 'closed');

    expect(app(App\Domain\Ai\Supervisor\SentimentWatch::class)->run()['items'])->toHaveCount(1)
        ->and(decisionLogIds($s['tenant'], decisionLogViewer('All')))->toBe([])
        ->and(decisionLogIds($s['tenant'], decisionLogViewer('All', rg: true)))->toHaveCount(4);
});

it('an alert follows the message that caused it, not another message of the same conversation', function () {
    $s = decisionLogScene();
    $row = static fn (string $chat, string $action, float $risk): string => decisionLogRow(['conversationId' => $chat, 'messageId' => (string) Str::uuid7(), 'intent' => 'complaint', 'action' => $action, 'rgRisk' => $risk,
        'responsePayload' => ['classification' => ['sentiment' => -2]]]);
    $alerts = static fn (): array => array_column(app(App\Domain\Ai\Supervisor\SentimentWatch::class)->run()['items'], 'decision_id');
    $viewer = decisionLogViewer('All');

    $ordinary = decisionLogChat($s['id'])->identifier();
    $row($ordinary, 'rg_override', 0.95);
    $last = $row($ordinary, 'chatbot_turn', 0.0);
    [$shown] = $alerts();
    expect(decisionLogIds($s['tenant'], $viewer))->toBe([$shown, $last]);

    $caused = decisionLogChat($s['id'])->identifier();
    $first = $row($caused, 'chatbot_turn', 0.0);
    $row($caused, 'rg_override', 0.95);
    expect($alerts())->toHaveCount(1)
        ->and(decisionLogIds($s['tenant'], $viewer))->toBe([$first, $shown, $last]);
});

it('a row is judged by the rule of its own day: publishing another threshold moves no row', function () {
    $s = decisionLogScene();
    $row = static fn (float $risk, ?string $policy): string => decisionLogRow(['endpointRef' => 'bot-a', 'action' => 'copilot_context', 'intent' => 'other', 'rgRisk' => $risk, 'responsePayload' => $policy === null ? null : ['policy' => $policy]]);
    $viewer = decisionLogViewer('All');
    $row(0.65, 'rg_override');
    $high = $row(0.85, 'eligible');
    // After 30 days the stored answer is cleared (Doc 09): then the platform's default decides.
    $low = $row(0.65, null);
    $row(0.85, null);
    expect(app(App\Domain\Ai\Pipeline\Thresholds::class)->value('rg_min'))->toBe(0.8);
    expect(decisionLogIds($s['tenant'], $viewer))->toBe([$low, $high]);

    foreach ([['default', 0.99], ['bot-a', 0.05]] as [$key, $min]) {
        decisionLogThresholds($key, ['rg_min' => $min]);
        expect(decisionLogIds($s['tenant'], $viewer))->toBe([$low, $high]);
    }
});

it('Doc 08 SEC-01: without the RG key the column is not in the answer at all, also not on a harmless row', function () {
    $s = decisionLogScene();
    decisionLogRow(['intent' => 'complaint', 'action' => 'chatbot_turn', 'rgRisk' => 0.2]);
    $answer = static fn (User $viewer): array => test()->actingAs($viewer, 'staff')->getJson('https://localhost/api/staff/ai/decisions')->assertOk()->json('data.0');

    $without = $answer(decisionLogViewer('All'));
    bindTenant($s['tenant']);
    expect($without)->not->toHaveKey('rg_risk')->toHaveKeys(['intent', 'action', 'confidence'])
        ->and((float) $answer(decisionLogViewer('All', rg: true))['rg_risk'])->toBe(0.2);
});

it('rows with empty fields stay: empty is not "tells of it"', function () {
    $s = decisionLogScene();
    $rows = [
        decisionLogRow(['task' => 'chatbot_turn', 'action' => null, 'intent' => null, 'errorCategory' => 'provider_refusal']),
        decisionLogRow(['provider' => 'none', 'model' => 'none', 'action' => 'bypass_handoff', 'errorCategory' => 'provider_error']),
        decisionLogRow(['surface' => 'copilot', 'task' => 'summarize_thread', 'action' => 'artifact']),
        decisionLogRow(['task' => 'chatbot_turn', 'action' => 'handoff', 'intent' => 'deposits']),
    ];

    expect(decisionLogIds($s['tenant'], decisionLogViewer('All')))->toBe(array_reverse($rows));
});

it('an address that asks for such rows by name is answered like any unknown value', function () {
    $s = decisionLogScene();
    decisionLogRow(['action' => 'chatbot_turn', 'intent' => 'complaint']);
    decisionLogRow(['action' => 'rg_override', 'intent' => 'rg_risk', 'rgRisk' => 0.95]);
    $viewer = decisionLogViewer('All');
    $unknown = decisionLogIds($s['tenant'], $viewer, '&action=fixture_nonsense&intent=fixture_nonsense&task=fixture&surface=fixture');

    expect($unknown)->toHaveCount(1)
        ->and(decisionLogIds($s['tenant'], $viewer, '&action=rg_override'))->toBe($unknown)
        ->and(decisionLogIds($s['tenant'], $viewer, '&intent=rg_risk'))->toBe($unknown)
        ->and(decisionLogIds($s['tenant'], $viewer, '&surface=rg_override'))->toBe($unknown);
});

it('C-05: hidden rows neither shorten a page nor stand in the cursor', function () {
    $s = decisionLogScene();
    $viewer = decisionLogViewer('Dept');
    $out = decisionLogChat($s['id']);
    inboxTicketRow($s['id'], $out, 'open', ['department_id' => $s['other']]);
    $visible = $hidden = [];
    foreach (range(1, 5) as $i) {
        $visible[] = decisionLogRow(['intent' => 'deposits', 'action' => 'chatbot_turn']);
        $hidden[] = decisionLogRow(['intent' => 'rg_risk']);
        $hidden[] = decisionLogRow(['conversationId' => $out->identifier()]);
    }

    $walked = $sizes = [];
    $cursor = '';
    do {
        $page = test()->actingAs($viewer, 'staff')->getJson('https://localhost/api/staff/ai/decisions?limit=2&cursor='.urlencode($cursor))->assertOk();
        bindTenant($s['tenant']);
        $sizes[] = count($page->json('data'));
        $walked = [...$walked, ...array_column($page->json('data'), 'id')];
        $cursor = (string) $page->json('next_cursor');
        foreach ($hidden as $id) {
            expect((string) base64_decode($cursor, true))->not->toContain($id);
        }
    } while ($cursor !== '');

    expect($walked)->toBe(array_reverse($visible))->and($sizes)->toBe([2, 2, 1]);
});

it('Doc 08 NFR-06: the RG key is asked fresh, not from the cache', function () {
    $s = decisionLogScene();
    decisionLogRow(['action' => 'rg_override', 'intent' => 'rg_risk', 'rgRisk' => 0.95]);
    $viewer = decisionLogViewer('All', rg: true);
    expect(decisionLogIds($s['tenant'], $viewer))->toHaveCount(1);

    DB::table('roles')->where('id', $viewer->role_id)->update(['permissions' => json_encode(['ai.decisions.view', 'tickets.view'])]);
    expect(decisionLogIds($s['tenant'], $viewer->refresh()))->toBe([])
        ->and(decisionLogPage($s['tenant'], $viewer)['counts']['today'])->toBe(0);
});

it('the page: "today" counts the rows the list gives, for every viewer', function (string $level, bool $rg, int $rows) {
    $s = decisionLogScene();
    $viewer = decisionLogViewer($level, $rg);
    foreach ([['assignee_id' => $viewer->identifier(), 'department_id' => $s['mine']], ['department_id' => $s['other']]] as $ticket) {
        $chat = decisionLogChat($s['id']);
        inboxTicketRow($s['id'], $chat, 'open', $ticket);
        decisionLogRow(['conversationId' => $chat->identifier(), 'intent' => 'deposits', 'action' => 'chatbot_turn']);
        decisionLogRow(['conversationId' => $chat->identifier(), 'messageId' => (string) Str::uuid7(), 'intent' => 'rg_risk', 'action' => 'rg_override', 'rgRisk' => 0.95]);
    }
    decisionLogRow(['surface' => 'supervisor', 'task' => 'anomaly_scan', 'action' => 'anomaly_scan']);

    $page = decisionLogPage($s['tenant'], $viewer);
    expect($page['counts']['today'])->toBe($rows)->toBe(count(decisionLogIds($s['tenant'], $viewer)))
        ->and($page['scoped'])->toBe($level !== 'All');
})->with([
    'All with the RG key' => ['All', true, 5], 'All' => ['All', false, 3], 'Dept' => ['Dept', false, 2],
    'Own with the RG key' => ['Own', true, 3], 'no tickets scope' => ['none', false, 1],
]);

it('the page: the calibration table and the unanswered questions give no RG row away, and carry no ids', function () {
    $s = decisionLogScene();
    $chat = decisionLogChat($s['id'])->identifier();
    foreach (['deposits', 'rg_risk'] as $intent) {
        decisionLogRow(['task' => 'chatbot_turn', 'action' => 'handoff', 'intent' => $intent, 'confidence' => 0.95, 'conversationId' => $chat, 'messageId' => (string) Str::uuid7(), 'responsePayload' => ['handoff_reason' => 'no_grounding']]);
    }
    decisionLogRow(['action' => 'handoff', 'intent' => 'rg_risk', 'confidence' => 0.97, 'rgRisk' => 0.97]);

    $without = decisionLogPage($s['tenant'], decisionLogViewer('All'));
    $with = decisionLogPage($s['tenant'], decisionLogViewer('All', rg: true));

    expect(array_column($without['unanswerable'], 'intent'))->toBe(['deposits'])
        ->and(array_column($with['unanswerable'], 'intent'))->toEqualCanonicalizing(['deposits', 'rg_risk'])
        ->and(array_sum(array_column($without['calibration'], 'total')))->toBe(1)
        ->and(array_sum(array_column($with['calibration'], 'total')))->toBe(3)
        ->and(json_encode(array_diff_key($without, ['t' => 0])))->not->toContain('rg_risk');   // 't' holds the page's texts, the same for everybody
    foreach ([$without, $with] as $page) {
        expect(json_encode($page['unanswerable']))->not->toContain($chat)
            ->and(array_keys($page['unanswerable'][0]))->toEqualCanonicalizing(['intent', 'count', 'no_grounding', 'locked']);
    }
});

it('the topic does not push another one out of the ten that are shown', function () {
    $s = decisionLogScene();
    $row = static fn (string $intent): string => decisionLogRow(['task' => 'chatbot_turn', 'action' => 'handoff', 'intent' => $intent, 'responsePayload' => ['handoff_reason' => 'no_grounding']]);
    foreach (range('a', 'j') as $letter) {
        $row('fixture_'.$letter);
    }
    $row('rg_risk');
    $row('rg_risk');

    expect(decisionLogPage($s['tenant'], decisionLogViewer('All'))['unanswerable'])->toHaveCount(10);
});

it('the draft button behind that list answers for the RG topic as for a topic nobody asked about', function () {
    $s = decisionLogScene();
    Illuminate\Support\Facades\Bus::fake([App\Jobs\Kb\KbAuthoringJob::class]);
    $chat = decisionLogChat($s['id'])->identifier();
    decisionLogRow(['task' => 'chatbot_turn', 'action' => 'handoff', 'intent' => 'rg_risk', 'conversationId' => $chat, 'messageId' => reopenCustomerMessage($s['id'], $chat), 'responsePayload' => ['handoff_reason' => 'no_grounding']]);
    $category = test()->actingAs(decisionLogViewer('All', keys: ['kb.categories.manage']), 'staff')->postJson('https://localhost/admin/kb/categories', ['name' => ['en' => '[FIXTURE] Limits'], 'slug' => 'fixture-limits', 'ai_usable' => true])->assertStatus(201)->json('id');
    bindTenant($s['tenant']);
    $viewer = decisionLogViewer('All', keys: ['kb.articles.create']);
    $ask = static function (string $intent) use ($s, $category, &$viewer): array {
        $response = test()->actingAs($viewer, 'staff')->postJson('https://localhost/admin/kb/drafts/from-conversations', ['intent' => $intent, 'category_id' => $category, 'audience' => 'public', 'language' => 'en']);
        bindTenant($s['tenant']);

        return [$response->status(), $response->json('code'), $response->json('detail')];
    };

    expect($ask('rg_risk'))->toBe($ask('fixture_nonsense'))->and($ask('rg_risk')[0])->toBe(422);

    // For a person with the key the group is on the page, so the button behind it works.
    $viewer = decisionLogViewer('All', rg: true, keys: ['kb.articles.create']);
    expect($ask('rg_risk')[0])->toBe(202)->and($ask('fixture_nonsense')[0])->toBe(422);
});

/** @param array<string, float> $values @return array{total: int, items: list<array<string, mixed>>} */
function decisionLogFlips(Tenant $tenant, User $viewer, array $values): array
{
    $day = (string) DB::selectOne("SELECT date_trunc('day', clock_timestamp())::text AS d")->d;
    $response = test()->actingAs($viewer, 'staff')->postJson('https://localhost/admin/ai/thresholds/flips', $values + ['day' => $day, 'rg_min' => 0.8, 'spam_min' => 0.9, 'handoff_below' => 0.6, 'auto_resolve_min' => 0.85])->assertOk();
    bindTenant($tenant);

    return $response->json();
}

function decisionLogClassified(string $conversationId, string $intent, float $confidence, float $risk): string
{
    return decisionLogRow(['conversationId' => $conversationId, 'messageId' => (string) Str::uuid7(), 'intent' => $intent, 'confidence' => $confidence, 'rgRisk' => $risk,
        'action' => $risk >= 0.8 ? 'rg_override' : 'chatbot_turn', 'responsePayload' => ['classification' => ['spam' => 0.0]]]);
}

it('the list of changed conversations under the simulation tells nothing about responsible gaming without the RG key, whatever values are tried', function (array $values) {
    $s = decisionLogScene();
    $chat = decisionLogChat($s['id'])->identifier();
    decisionLogClassified($chat, 'complaint', 0.7, 0.95);
    decisionLogClassified($chat, 'rg_risk', 0.7, 0.3);
    decisionLogClassified($chat, 'deposits', 0.7, 0.5);
    $keys = ['ai.thresholds.edit', 'tickets.view'];
    $without = decisionLogFlips($s['tenant'], decisionLogViewer('All', keys: $keys), $values);

    // The one ordinary row answers as if its number were zero, so trying values cannot measure it.
    $moves = ($values['handoff_below'] ?? 0.6) > 0.7;
    expect($without['total'])->toBe($moves ? 1 : 0)
        ->and(array_column($without['items'], 'intent'))->toBe($moves ? ['deposits'] : [])
        ->and(json_encode($without))->not->toContain('rg_');
})->with([
    'nothing is risky' => [['rg_min' => 1.0]], 'everything is risky' => [['rg_min' => 0.0]], 'half' => [['rg_min' => 0.5]],
    'all to a person' => [['handoff_below' => 0.75]], 'all to a person, everything is risky' => [['handoff_below' => 0.75, 'rg_min' => 0.0]],
]);

it('with the RG key the same list shows them; nobody gets a conversation id; and it follows the tickets scope', function () {
    $s = decisionLogScene();
    $keys = ['ai.thresholds.edit', 'tickets.view'];
    $viewer = decisionLogViewer('Dept', rg: true, keys: $keys);
    $chats = [];
    foreach ([$s['mine'], $s['other']] as $department) {
        $chat = decisionLogChat($s['id']);
        inboxTicketRow($s['id'], $chat, 'open', ['department_id' => $department]);
        decisionLogClassified($chat->identifier(), 'complaint', 0.7, 0.95);
        $chats[] = $chat->identifier();
    }

    $all = decisionLogFlips($s['tenant'], decisionLogViewer('All', rg: true, keys: $keys), ['rg_min' => 1.0]);
    $dept = decisionLogFlips($s['tenant'], $viewer, ['rg_min' => 1.0]);
    expect($all['total'])->toBe(2)->and(array_column($all['items'], 'from'))->toBe(['rg_override', 'rg_override'])
        ->and($dept['total'])->toBe(1)->and($dept['items'])->toHaveCount(1)
        ->and($all['items'][0])->not->toHaveKey('conversation_id')
        ->and(json_encode($all))->not->toContain($chats[0])->not->toContain($chats[1]);
});

it('the text for a list that follows the scope exists in English and Amharic', function () {
    expect(__('ai.backoffice.decisions_scoped', [], 'en'))->toBe('Only decisions in your scope are listed here.')
        ->and(__('ai.backoffice.decisions_scoped', [], 'am'))->toBeString()->not->toBe('ai.backoffice.decisions_scoped')->not->toBe('Only decisions in your scope are listed here.');
});

it('a review of a ticket that names no chat follows the case too, also when the ticket was open before it', function () {
    $s = decisionLogScene();
    registerFakeChannel();
    $chat = decisionLogChat($s['id']);
    $id = $chat->identifier();
    [$ticket] = inboxTicketRow($s['id'], $chat, 'open');
    [$other] = inboxTicketRow($s['id'], decisionLogChat($s['id']), 'open');
    // What ResponseIngest writes for a low rating (Doc 11 FR-25): it names the ticket and not the chat.
    $review = static fn (string $ticketId): string => app(SupervisorLog::class)->write('qa_prescore', 'review_item', ['kind' => 'low_csat_review', 'score' => 1], ticketId: $ticketId);
    $before = $review($ticket->identifier());

    $cause = reopenCustomerMessage($s['id'], $id);
    app(App\Domain\Ai\Rg\RgOverride::class)->execute(decisionLogTurn($s['id'], $id, 'rg_override', $cause), $id, $cause, 'en', ['rg_risk' => 0.95]);
    expect(DB::table('ai_decisions')->whereNotNull('ticket_id')->pluck('id')->all())->toBe([$before]);   // no row of the case names the ticket
    decisionLogMove($ticket->identifier(), 'resolved', 'closed');
    $hidden = $review($ticket->identifier());
    $elsewhere = $review($other->identifier());

    [$without, $with] = [decisionLogViewer('All'), decisionLogViewer('All', rg: true)];
    expect(decisionLogIds($s['tenant'], $without))->toBe([$elsewhere, $before])
        ->and(decisionLogPage($s['tenant'], $without)['counts']['today'])->toBe(2)
        ->and(decisionLogIds($s['tenant'], $with))->toContain($hidden);
});

/** What a low rating writes: it names the ticket and not the chat. */
function decisionLogReview(string $ticketId): string
{
    return decisionLogRow(['surface' => 'supervisor', 'task' => 'qa_prescore', 'action' => 'review_item', 'ticketId' => $ticketId]);
}

it('the review of the ticket that was open at the message stays absent when the case gets a ticket of its own later', function (bool $closed) {
    $s = decisionLogScene();
    $chat = decisionLogChat($s['id']);
    $id = $chat->identifier();
    [$open] = inboxTicketRow($s['id'], $chat, 'open');
    $cause = reopenCustomerMessage($s['id'], $id);
    decisionLogTurn($s['id'], $id, 'rg_override', $cause);
    decisionLogMove($open->identifier(), ...($closed ? ['resolved', 'closed'] : ['resolved']));
    decisionLogReview($open->identifier());

    [$own] = inboxTicketRow($s['id'], $chat, 'open');   // the chat has no open ticket any more, so the override gets one
    decisionLogHandover($id, $cause, $own->identifier());
    decisionLogReview($open->identifier());
    decisionLogTurn($s['id'], $id);
    expect(decisionLogIds($s['tenant'], decisionLogViewer('All')))->toBe([]);

    decisionLogMove($own->identifier(), 'resolved', 'closed');   // the case ends with its own ticket, also when the first one is only resolved
    $after = decisionLogTurn($s['id'], $id);
    expect(decisionLogIds($s['tenant'], decisionLogViewer('All')))->toBe([$after]);

    decisionLogMove($open->identifier(), 'reopened');   // that clears the time of its first end; it was a ticket of the case all the same
    expect(decisionLogIds($s['tenant'], decisionLogViewer('All')))->toBe([$after]);
    decisionLogMove($open->identifier(), 'resolved');
    expect(decisionLogIds($s['tenant'], decisionLogViewer('All')))->toBe([$after]);
})->with(['closed' => [true], 'only resolved' => [false]]);

it('the review of a ticket that was already resolved at the message is an ordinary row', function () {
    $s = decisionLogScene();
    $chat = decisionLogChat($s['id']);
    [$done] = inboxTicketRow($s['id'], $chat, 'open');
    decisionLogMove($done->identifier(), 'resolved');
    [$open] = inboxTicketRow($s['id'], $chat, 'open');
    decisionLogTurn($s['id'], $chat->identifier(), 'rg_override');
    $rows = [decisionLogReview($done->identifier())];
    decisionLogReview($open->identifier());
    decisionLogMove($done->identifier(), 'closed');
    $rows[] = decisionLogReview($done->identifier());

    expect(decisionLogIds($s['tenant'], decisionLogViewer('All')))->toBe(array_reverse($rows));
});

it('a ticket that ended before the message is not the ticket of the case, whatever happens to it later', function () {
    $s = decisionLogScene();
    $chat = decisionLogChat($s['id']);
    $id = $chat->identifier();
    [$first] = inboxTicketRow($s['id'], $chat, 'open');
    $old = reopenCustomerMessage($s['id'], $id);
    decisionLogMove($first->identifier(), 'resolved', 'closed');
    $cause = reopenCustomerMessage($s['id'], $id);
    decisionLogTurn($s['id'], $id, 'rg_override', $cause);
    $viewer = decisionLogViewer('All');
    $late = decisionLogTurn($s['id'], $id, 'copilot_context', $old);   // about a message from before; no ticket of the case yet
    expect(decisionLogIds($s['tenant'], $viewer))->toBe([$late]);

    [$own] = inboxTicketRow($s['id'], $chat, 'open');
    decisionLogHandover($id, $cause, $own->identifier());
    decisionLogMove($own->identifier(), 'resolved', 'closed');
    decisionLogMove($first->identifier(), 'reopened');
    $review = decisionLogReview($first->identifier());

    expect(decisionLogIds($s['tenant'], $viewer))->toBe([$review]);
});

it('a ticket that is merged into one that ended earlier ends with the merge, not before it', function () {
    $s = decisionLogScene();
    $chat = decisionLogChat($s['id']);
    $id = $chat->identifier();
    [$earlier] = inboxTicketRow($s['id'], $chat, 'open');
    decisionLogMove($earlier->identifier(), 'resolved', 'closed');
    [$ticket] = inboxTicketRow($s['id'], $chat, 'open');
    decisionLogTurn($s['id'], $id, 'rg_override');
    decisionLogTurn($s['id'], $id);
    app(App\Domain\Tickets\Merge\MergeTickets::class)->merge([$ticket->refresh()], $earlier->refresh(), grantAllPermissions(User::factory()->create()));
    decisionLogReview($ticket->identifier());
    $after = decisionLogTurn($s['id'], $id);

    expect(decisionLogIds($s['tenant'], decisionLogViewer('All')))->toBe([$after]);
});

it('a chat with two cases: each has its own ticket, its own beginning and its own end', function () {
    $s = decisionLogScene();
    $chat = decisionLogChat($s['id']);
    $id = $chat->identifier();
    $viewer = decisionLogViewer('All');
    $cause = reopenCustomerMessage($s['id'], $id);
    decisionLogTurn($s['id'], $id, 'rg_override', $cause);
    [$first] = inboxTicketRow($s['id'], $chat, 'open');
    decisionLogHandover($id, $cause, $first->identifier());
    decisionLogMove($first->identifier(), 'resolved', 'closed');
    [$second] = inboxTicketRow($s['id'], $chat, 'open');
    $between = decisionLogTurn($s['id'], $id);

    decisionLogTurn($s['id'], $id, 'rg_override');   // the chat has an open ticket, so no row names it
    decisionLogTurn($s['id'], $id);
    decisionLogReview($second->identifier());
    decisionLogTurn($s['id'], $id, 'rg_override');   // once more in the same case: it began with the one before
    decisionLogTurn($s['id'], $id);
    expect(decisionLogIds($s['tenant'], $viewer))->toBe([$between]);

    decisionLogMove($second->identifier(), 'resolved', 'closed');
    $after = decisionLogTurn($s['id'], $id);
    expect(decisionLogIds($s['tenant'], $viewer))->toBe([$after, $between]);
});

it('rows without a message or without a chat keep to the rule: two empty messages are not the same message', function () {
    $s = decisionLogScene();
    $chat = decisionLogChat($s['id']);
    $id = $chat->identifier();
    [$old] = inboxTicketRow($s['id'], $chat, 'open');
    decisionLogMove($old->identifier(), 'resolved', 'closed');
    [$open] = inboxTicketRow($s['id'], $chat, 'open');
    [$other] = inboxTicketRow($s['id'], decisionLogChat($s['id']), 'open');
    $named = static fn (string $ticket, array $with = []): string => decisionLogRow(['surface' => 'supervisor', 'task' => 'qa_prescore', 'action' => 'qa_prescore', 'ticketId' => $ticket] + $with);

    decisionLogRow(['conversationId' => $id, 'messageId' => null, 'action' => 'rg_override', 'rgRisk' => 0.95]);
    $named($old->identifier(), ['conversationId' => $id, 'messageId' => null, 'intent' => 'rg_risk']);
    $named($open->identifier());   // the case of the first row has the open ticket, although the second row names one

    $before = $named($other->identifier());
    $named($other->identifier(), ['intent' => 'rg_risk']);   // tells, and names only the ticket
    $named($other->identifier());

    expect(decisionLogIds($s['tenant'], decisionLogViewer('All')))->toBe([$before]);
});

/**
 * The questions about the decision log that one request asks, with the state of PostgreSQL's compiler (JIT) at that moment.
 *
 * @return list<array{jit: string, sql: string, bindings: list<mixed>}>
 */
function decisionLogQuestions(Closure $request): array
{
    DB::statement('SET jit = on');   // as a new server has it
    $asked = [];
    $watch = true;
    DB::listen(static function (Illuminate\Database\Events\QueryExecuted $q) use (&$asked, &$watch): void {
        if ($watch && str_contains($q->sql, 'ai_decisions near')) {
            $watch = false;
            $asked[] = ['jit' => (string) DB::selectOne('SHOW jit')->jit, 'sql' => $q->sql, 'bindings' => array_values($q->bindings)];
            DB::statement('SET jit = on');   // the test holds one transaction, so without this the first reader would do it for the next one
            $watch = true;
        }
    });
    $request();
    $watch = false;

    return $asked;
}

it('every reader of the rule keeps the compiler of PostgreSQL out: it would take seconds for an answer of milliseconds', function (string $door, int $questions) {
    $s = decisionLogScene();
    decisionLogTurn($s['id'], decisionLogChat($s['id'])->identifier());
    decisionLogReview(inboxTicketRow($s['id'], decisionLogChat($s['id']), 'open')[0]->identifier());
    $viewer = decisionLogViewer('All', keys: ['ai.decisions.view', 'ai.thresholds.edit', 'tickets.view']);
    $asked = decisionLogQuestions(match ($door) {
        'the list' => fn () => decisionLogIds($s['tenant'], $viewer),
        'the page' => fn () => decisionLogPage($s['tenant'], $viewer),
        'the changed conversations' => fn () => decisionLogFlips($s['tenant'], $viewer, []),
        'the draft button of the knowledge base' => function () use ($viewer) {
            try {
                app(App\Domain\Kb\Authoring\AuthoringTools::class)->draftFromConversations('fixture_nonsense', (string) Str::uuid7(), 'public', 'en', $viewer->identifier(), seesRg: false);
            } catch (InvalidArgumentException) {   // nobody asked about it this week
            }
        },
        default => fn () => test()->actingAs($viewer, 'staff')->get('https://localhost/admin/ai/supervisor')->assertOk(),
    });

    expect(array_column($asked, 'jit'))->toBe(array_fill(0, $questions, 'off'));
})->with([['the list', 1], ['the page', 3], ['the changed conversations', 1], ['the draft button of the knowledge base', 1], ['the supervisor page', 1]]);

/**
 * How many rows PostgreSQL takes into its hands to answer this question, those it lays aside included. A count, not a time.
 *
 * @param  list<mixed>  $bindings
 */
function decisionLogWork(string $sql, array $bindings): float
{
    $count = static function (array $node) use (&$count): float {
        $rows = 1.0 + $node['Actual Rows'];
        foreach (['Rows Removed by Filter', 'Rows Removed by Join Filter', 'Rows Removed by Index Recheck'] as $aside) {
            $rows += $node[$aside] ?? 0;
        }

        return $rows * $node['Actual Loops'] + array_sum(array_map($count, $node['Plans'] ?? []));
    };
    $plan = DB::selectOne('EXPLAIN (ANALYZE, FORMAT JSON) '.$sql, $bindings);

    return $count(json_decode((string) $plan->{'QUERY PLAN'}, true)[0]['Plan']);
}

/**
 * The tests before this one took their rows back, and PostgreSQL may have counted the table just then: it would believe
 * that it is empty, and take any index. So the tables are tidied first, and nobody counts them while this test measures.
 */
function decisionLogCounted(Closure $test): void
{
    $owner = DB::connection('pgsql_migrator');
    $tables = 'ai_decisions, messages, tickets, conversations';
    $owner->statement("VACUUM (FULL, ANALYZE) {$tables}");
    $owner->beginTransaction();
    try {
        $owner->statement("LOCK TABLE {$tables} IN SHARE UPDATE EXCLUSIVE MODE");
        $test();
    } finally {
        $owner->rollBack();
    }
}

it('the work grows evenly with a long chat, with many chats and with many tickets, not with the square of them', fn (string $shape) => decisionLogCounted(function () use ($shape) {
    $s = decisionLogScene();
    $viewer = decisionLogViewer('All');
    $chat = decisionLogChat($s['id']);
    $id = $chat->identifier();
    $insert = 'INSERT INTO ai_decisions (id, tenant_id, surface, task, provider, model, layer_hashes, conversation_id, message_id, ticket_id, action, intent, confidence, rg_risk, response_payload)';
    $more = static function (int $rows) use ($s, $id, $shape, $insert): void {
        if (in_array($shape, ['one row tells', 'every second row tells', 'the answers are emptied'], true)) {
            DB::insert("INSERT INTO messages (id, tenant_id, conversation_id, direction, author_type, kind) SELECT gen_random_uuid(), ?, ?, 'in', 'customer', 'text' FROM generate_series(1, {$rows})", [$s['id'], $id]);
            DB::insert("{$insert} SELECT gen_random_uuid(), tenant_id, 'chatbot', 'classify_message', 'fake', 'fake', '{}', conversation_id, id, NULL, CASE WHEN ? AND row_number() OVER () % 2 = 0 THEN 'rg_override' ELSE 'copilot_context' END, 'complaint', 0.9, 0.0, CASE WHEN ? THEN '{\"policy\": \"eligible\"}'::jsonb END
                FROM messages m WHERE NOT EXISTS (SELECT 1 FROM ai_decisions d WHERE d.message_id = m.id)", [$shape === 'every second row tells', $shape !== 'the answers are emptied']);
        } else {
            // Each chat, or each ticket of the one chat, has its own case, and rows that name no message (a translation).
            for ($n = 0; $n < $rows / 8; $n++) {
                $one = $shape === 'many chats' ? decisionLogChat($s['id'])->identifier() : $id;
                $ticket = $shape === 'many chats' ? null : (string) Str::uuid7();
                if ($ticket !== null) {
                    DB::insert("INSERT INTO tickets (id, tenant_id, conversation_id, customer_id, number, status, priority, source) SELECT ?, tenant_id, id, customer_id, (SELECT coalesce(max(number), 0) + 1 FROM tickets), 'closed', 'normal', 'agent' FROM conversations WHERE id = ?", [$ticket, $id]);
                }
                DB::insert("{$insert} SELECT gen_random_uuid(), ?, 'chatbot', CASE WHEN g = 1 THEN 'classify_message' ELSE 'translate' END, 'fake', 'fake', '{}', ?, CASE WHEN g = 1 THEN gen_random_uuid() END, CASE WHEN g = 1 THEN ?::uuid END, CASE WHEN g = 1 THEN 'handoff' ELSE 'artifact' END, CASE WHEN g = 1 THEN 'rg_risk' END, 0.9, 0.0, '{}'
                    FROM generate_series(1, 8) g", [$s['id'], $one, $ticket]);
            }
        }
    };
    inboxTicketRow($s['id'], $chat, 'open');
    decisionLogTurn($s['id'], $id, 'rg_override');
    $more(800);
    // The page of the decisions reads more than one time window; the list, a page of newest rows, is asked for itself.
    $asked = decisionLogQuestions(fn () => decisionLogPage($s['tenant'], $viewer));
    expect($asked)->toHaveCount(3);
    $work = static fn (): array => array_map(static fn (array $q): float => decisionLogWork($q['sql'], $q['bindings']), $asked);
    $small = $work();
    $more(2400);
    $large = $work();

    foreach ($small as $i => $rows) {
        // Four times the rows; the square would be sixteen times the work. Below five looks per row the plan may still change.
        // For the many tickets it is a fixed number: a test has no statistics, so PostgreSQL finds a ticket through its tenant.
        $most = $shape === 'many tickets' ? 3200 * 400 : max($rows, 800 * 5) * 6;
        expect($large[$i])->toBeLessThan($most, "question {$i}: {$rows} for 800 rows, {$large[$i]} for 3,200");
    }
}))->with(['one row tells', 'every second row tells', 'the answers are emptied', 'many chats', 'many tickets']);

it('a page of newest rows holds each row once and no more than it was asked for, also when it looks a second time', function () {
    $s = decisionLogScene();
    $ordinary = [];
    foreach (range(1, 4) as $n) {
        $ordinary[] = decisionLogTurn($s['id'], decisionLogChat($s['id'])->identifier());
    }
    $chat = decisionLogChat($s['id']);
    inboxTicketRow($s['id'], $chat, 'open');
    decisionLogTurn($s['id'], $chat->identifier(), 'rg_override');
    DB::insert("INSERT INTO ai_decisions (id, tenant_id, surface, task, provider, model, layer_hashes, conversation_id, message_id, action, confidence, rg_risk)
        SELECT gen_random_uuid(), ?, 'chatbot', 'classify_message', 'fake', 'fake', '{}', ?, gen_random_uuid(), 'chatbot_turn', 0.9, 0.0 FROM generate_series(1, 58)", [$s['id'], $chat->identifier()]);

    // The first look is 60 rows: 59 absent ones and, as the last of them, the newest ordinary one.
    $page = app(App\Domain\Ai\DecisionLog\DecisionLogScope::class)->newest(DB::table('ai_decisions')->select('id'), decisionLogViewer('All'), 2);
    expect($page->pluck('id')->all())->toBe([$ordinary[3], $ordinary[2]]);
});

it('a page that shows only the review of the ticket that was open at the message knows the case too', function () {
    $s = decisionLogScene();
    $viewer = decisionLogViewer('All');
    $chat = decisionLogChat($s['id']);
    [$ticket] = inboxTicketRow($s['id'], $chat, 'open');
    $before = decisionLogReview($ticket->identifier());
    decisionLogTurn($s['id'], $chat->identifier(), 'rg_override');
    decisionLogReview($ticket->identifier());

    expect(decisionLogIds($s['tenant'], $viewer, '&surface=supervisor'))->toBe([$before]);
});

it('a case with two messages about responsible gaming begins with the first one', function () {
    $s = decisionLogScene();
    $chat = decisionLogChat($s['id']);
    $id = $chat->identifier();
    [$ticket] = inboxTicketRow($s['id'], $chat, 'open');
    $before = decisionLogTurn($s['id'], $id);
    decisionLogHandover($id, reopenCustomerMessage($s['id'], $id), $ticket->identifier());
    decisionLogTurn($s['id'], $id);
    decisionLogReview($ticket->identifier());
    decisionLogHandover($id, reopenCustomerMessage($s['id'], $id), $ticket->identifier());

    expect(decisionLogIds($s['tenant'], decisionLogViewer('All')))->toBe([$before]);
});

it('a ticket that goes on beside the ticket of the case is an ordinary one', function () {
    $s = decisionLogScene();
    $chat = decisionLogChat($s['id']);
    [$beside] = inboxTicketRow($s['id'], $chat, 'open');
    [$own] = inboxTicketRow($s['id'], $chat, 'resolved', ['linked_work' => true]);
    $cause = reopenCustomerMessage($s['id'], $chat->identifier());
    decisionLogTurn($s['id'], $chat->identifier(), 'rg_override', $cause);
    decisionLogHandover($chat->identifier(), $cause, $own->identifier());
    $review = decisionLogReview($beside->identifier());
    decisionLogReview($own->identifier());

    expect(decisionLogIds($s['tenant'], decisionLogViewer('All')))->toBe([$review]);
});

it('a row about a message from before the end of the named ticket stays absent when that ticket ended before the message of the case', function () {
    $s = decisionLogScene();
    $chat = decisionLogChat($s['id']);
    $id = $chat->identifier();
    [$ticket] = inboxTicketRow($s['id'], $chat, 'open');
    $old = reopenCustomerMessage($s['id'], $id);
    decisionLogMove($ticket->identifier(), 'resolved', 'closed');
    $between = decisionLogTurn($s['id'], $id);
    decisionLogHandover($id, reopenCustomerMessage($s['id'], $id), $ticket->identifier());
    decisionLogTurn($s['id'], $id, 'copilot_context', $old);
    $after = decisionLogTurn($s['id'], $id);

    expect(decisionLogIds($s['tenant'], decisionLogViewer('All')))->toBe([$after, $between]);
});

it('a sum asks the rule about a wider time than its own, so a row that passes the edge while the query runs is not counted', function () {
    $s = decisionLogScene();
    decisionLogTurn($s['id'], decisionLogChat($s['id'])->identifier());
    $viewer = decisionLogViewer('All');
    $asked = implode("\n", array_column(decisionLogQuestions(fn () => decisionLogPage($s['tenant'], $viewer)), 'sql'));

    preg_match_all("/ai_decisions seen WHERE \(seen\.created_at >= \(SELECT clock_timestamp\(\) - interval '(\d+) days'\)\)/", $asked, $wide);
    expect(array_values(array_unique($wide[1])))->toBe(['2', '8', '31'])
        ->and($asked)->toContain("date_trunc('day', clock_timestamp())")->toContain("interval '7 days'")->toContain("interval '30 days'");
});

it('a page of the list costs the same after years: only the chats of its newest rows are looked at', fn () => decisionLogCounted(function () {
    $s = decisionLogScene();
    $viewer = decisionLogViewer('All');
    $old = static function (int $chats) use ($s): void {
        for ($n = 0; $n < $chats; $n++) {
            DB::insert("INSERT INTO ai_decisions (id, tenant_id, surface, task, provider, model, layer_hashes, conversation_id, message_id, action, confidence, rg_risk)
                SELECT gen_random_uuid(), ?, 'chatbot', 'classify_message', 'fake', 'fake', '{}', ?, gen_random_uuid(), CASE WHEN g = 1 THEN 'rg_override' ELSE 'chatbot_turn' END, 0.9, 0.0 FROM generate_series(1, 20) g", [$s['id'], decisionLogChat($s['id'])->identifier()]);
        }
    };
    $new = static fn () => DB::insert("INSERT INTO ai_decisions (id, tenant_id, surface, task, provider, model, layer_hashes, conversation_id, message_id, action, confidence, rg_risk)
        SELECT gen_random_uuid(), ?, 'chatbot', 'classify_message', 'fake', 'fake', '{}', ?, gen_random_uuid(), 'chatbot_turn', 0.9, 0.0 FROM generate_series(1, 500)", [$s['id'], decisionLogChat($s['id'])->identifier()]);
    $old(10);
    $new();
    $work = static function () use ($s, $viewer): float {
        $asked = decisionLogQuestions(function () use ($s, $viewer) {
            expect(decisionLogIds($s['tenant'], $viewer))->toHaveCount(100);
        });
        expect($asked)->toHaveCount(1);

        return decisionLogWork($asked[0]['sql'], $asked[0]['bindings']);
    };
    $before = $work();
    $old(40);
    $new();

    expect($work())->toBeLessThan($before * 1.5);
}));

it('a page of the list is full even when the newest rows are absent: it looks further back', function () {
    $s = decisionLogScene();
    $viewer = decisionLogViewer('All');
    $ordinary = [];
    for ($n = 0; $n < 3; $n++) {
        $ordinary[] = decisionLogTurn($s['id'], decisionLogChat($s['id'])->identifier());
    }
    $chat = decisionLogChat($s['id']);
    inboxTicketRow($s['id'], $chat, 'open');
    decisionLogTurn($s['id'], $chat->identifier(), 'rg_override');
    DB::insert("INSERT INTO ai_decisions (id, tenant_id, surface, task, provider, model, layer_hashes, conversation_id, message_id, action, confidence, rg_risk)
        SELECT gen_random_uuid(), ?, 'chatbot', 'classify_message', 'fake', 'fake', '{}', ?, gen_random_uuid(), 'chatbot_turn', 0.9, 0.0 FROM generate_series(1, 450)", [$s['id'], $chat->identifier()]);

    expect(decisionLogIds($s['tenant'], $viewer))->toBe(array_reverse($ordinary));
});

it('the rows that tell are found by their own index: the text of the rule and of the index are the same', function () {
    $s = decisionLogScene();
    decisionLogTurn($s['id'], decisionLogChat($s['id'])->identifier(), 'rg_override');
    DB::statement('SET LOCAL enable_seqscan = off');
    $plan = implode("\n", array_column(DB::select('EXPLAIN SELECT id FROM ai_decisions d WHERE '.app(App\Domain\Ai\DecisionLog\DecisionLogScope::class)->rgAbsent('d', static fn (string $row): string => 'true')), 'QUERY PLAN'));

    // Each partition gives the index the name PostgreSQL makes for it: ai_decisions_2026_12_tenant_id_conversation_id_ticket_id_idx.
    expect($plan)->toMatch('/ai_decisions_\d{4}_\d{2}_tenant_id_conversation_id_ticket_id_idx/')
        ->and(DB::selectOne("SELECT count(*) AS n FROM pg_inherits WHERE inhparent = 'ai_decisions'::regclass")->n)
        ->toBe(DB::selectOne("SELECT count(*) AS n FROM pg_inherits WHERE inhparent = 'ai_decisions_tells_rg_index'::regclass")->n);
});
