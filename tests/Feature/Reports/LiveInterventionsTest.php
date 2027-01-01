<?php

declare(strict_types=1);

use App\Domain\Inbox\ReadModels\ListProjector;
use App\Domain\Inbox\Status\AgentStatus;
use App\Domain\Reports\Live\FloorDetails;
use App\Domain\Routing\Supervision\PullInDialog;
use App\Domain\Routing\Supervision\QueueTableRow;
use App\Domain\Routing\Waiting\WaitingSets;
use App\Jobs\Realtime\CloseLiveConnections;
use App\Models\User;
use App\Support\Tenancy\ResolutionSource;
use App\Support\Tenancy\RlsSession;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Inertia\Testing\AssertableInertia;

/*
|--------------------------------------------------------------------------
| Doc 15 FR-11 — stepping in from the live floor (B5-S02 C01 … C08, C14)
|--------------------------------------------------------------------------
|
| The steps themselves belong to Doc 07 and Doc 11 and are proven there (SupervisorOpsTest, TemporaryMembershipTest); what
| is proven here is that the floor reaches them, that each leaves its audit entry, and what the floor shows before and
| after: whom the router would pick, who may be chosen, how many people read a message, and when Undo is still possible.
|
*/

require_once __DIR__.'/../../Support/live-floor.php';

beforeEach(fn () => Bus::fake([CloseLiveConnections::class]));
afterEach(function (): void {
    cleanupTenants($GLOBALS['live_tenants'] ?? []);
    $GLOBALS['live_tenants'] = [];
});

function rebind(string $tenant): void
{
    app(TenantContext::class)->clear();
    app(TenantContext::class)->bind($tenant, ResolutionSource::Console);
    app(RlsSession::class)->set($tenant);
}

/** @return array<string, mixed>|null the newest entry of this action, as an auditor reads it */
function audited(string $action): ?array
{
    $row = DB::table('audit_log')->where('action_key', $action)->orderByDesc('id')->first(['actor_id', 'payload']);

    return $row === null ? null : ['actor' => $row->actor_id] + (array) json_decode((string) $row->payload, true);
}

/** @return list<string> */
function contractKeys(string $name): array
{
    /** @var array{keys: list<string>} $fixture */
    $fixture = json_decode((string) file_get_contents(base_path('fixtures/routing/contracts/'.$name)), true);

    return $fixture['keys'];
}

it('FR-10: the page opens for this right, with its words, its rights and no number in it', function () {
    ['boss' => $boss, 'tenant' => $tenant] = liveScene();
    $agent = grantPermissions(User::factory()->create(), ['tickets.view', 'reports.view'], 'No floor');

    app(TenantContext::class)->clear();
    app(RlsSession::class)->clear();
    $this->actingAs($boss, 'staff')->get('https://localhost/reports/live')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('Reports/Live', false)->where('live.title', 'Live floor')->where('can', fn ($can): bool => collect($can)->every(fn (bool $may): bool => $may))
        ->where('formulas.oldest_wait.key', 'live.oldest_wait')->where('tenantId', $tenant)->missing('floor'));
    foreach (['', '/data', '/alerts', '/queues/'.Str::uuid7(), '/agents/'.$boss->identifier(), '/tickets/'.Str::uuid7().'/reassign', '/queues/'.Str::uuid7().'/pull-in', '/queues/'.Str::uuid7().'/recipients'] as $door) {
        knockAs($agent, 'GET', '/reports/live'.$door)->assertForbidden();
    }
});

it('B5-B03: behind a depth stand the tickets in the router\'s own order; one the mirror lost is not lost here (FS-02)', function () {
    ['scene' => $s, 'boss' => $boss] = liveScene();
    [$a, $b] = [$s->tickets['A']->id, $s->tickets['B']->id];
    $sets = app(WaitingSets::class);
    $sets->add($s->deposits, $b, 10);
    $sets->add($s->deposits, $a, 20);
    $open = fn (): array => app(FloorDetails::class)->queue($boss, $s->deposits, null) ?? [];

    expect(array_column($open()['tickets'], 'id'))->toBe([$b, $a])
        ->and(array_column($open()['tickets'], 'starved'))->toBe([false, true])
        ->and($open()['tickets'][0]['customer'])->toBe('Fixture B');
    $sets->remove($s->deposits, $b);
    expect(array_column($open()['tickets'], 'id'))->toBe([$a, $b]);
    $contract = app(QueueTableRow::class)->row($s->deposits);
    expect($open()['promise'])->toBe(['band' => $contract['band'], 'degraded' => $contract['degraded']]);
    Redis::connection('durable')->del($sets->key($s->deposits));
});

it('SEC-01: what lies outside the scope answers like what is not there, at every door of the floor', function () {
    ['scene' => $s] = liveScene();
    $leader = supervisor('Dept', [$s->bonuses], ['supervision.reassign', 'org.queues.pull_in', 'supervision.broadcast']);
    foreach ([
        "/queues/{$s->deposits}", "/tickets/{$s->tickets['A']->id}/reassign", "/queues/{$s->deposits}/pull-in", "/queues/{$s->deposits}/recipients",
        "/queues/{$s->saferQueue}", "/agents/{$s->people['sara']->identifier()}", "/tickets/{$s->tickets['A']->id}/undo/".Str::uuid7(),
    ] as $door) {
        knockAs($leader, 'GET', '/reports/live'.$door)->assertNotFound();
    }
    knockAs($leader, 'GET', "/reports/live/queues/{$s->bonusQueue}")->assertOk()->assertJsonCount(1, 'tickets');
});

it('B5-C01, C02: the dialog names whom the router would pick and offers only people who may open the ticket; nothing moves by asking', function () {
    ['scene' => $s, 'boss' => $boss, 'tenant' => $tenant] = liveScene();
    $ticket = $s->tickets['A']->id;
    $asked = knockAs($boss, 'GET', "/reports/live/tickets/{$ticket}/reassign")->assertOk()->json();
    [$sara, $hana] = [$s->people['sara']->identifier(), $s->people['hana']->identifier()];

    expect(array_diff(contractKeys('doc15-drag-reassign.json'), array_keys($asked)))->toBe([])
        ->and($asked['router_would_pick'])->toBeIn([$sara, $hana])
        ->and($asked['pick'])->toMatchArray(['id' => $asked['router_would_pick'], 'load' => 1, 'capacity' => 5])
        ->and(collect($asked['may'])->intersect([$sara, $hana])->count())->toBe(2);
    rebind($tenant);
    expect(DB::table('tickets')->where('id', $ticket)->value('assignee_id'))->toBeNull()
        ->and(DB::table('routing_decisions')->where('ticket_id', $ticket)->count())->toBe(0);
});

it('B5-C14: a reassignment is audited, and Undo is the opposite step through the same doors, audited too', function () {
    ['scene' => $s, 'boss' => $boss, 'tenant' => $tenant] = liveScene();
    [$ticket, $sara, $hana] = [$s->tickets['A']->id, $s->people['sara']->identifier(), $s->people['hana']->identifier()];
    $undo = fn (string $record): array => knockAs($boss, 'GET', "/reports/live/tickets/{$ticket}/undo/{$record}")->assertOk()->json();

    $first = knockAs($boss, 'POST', "/inbox/t/{$ticket}/reassign", ['assignee_id' => $sara])->assertOk()->json('record_id');
    rebind($tenant);
    expect(audited('routing.manual_reassign'))->toMatchArray(['actor' => $boss->identifier(), 'ticket_id' => $ticket]);
    // it came from the queue: back to the queue is the way
    expect($undo($first))->toBe(['allowed' => true, 'reason' => null, 'action' => 'unassign', 'to' => null]);

    $second = knockAs($boss, 'POST', "/inbox/t/{$ticket}/reassign", ['assignee_id' => $hana])->assertOk()->json('record_id');
    expect($undo($second))->toBe(['allowed' => true, 'reason' => null, 'action' => 'reassign', 'to' => $sara])
        ->and($undo($first)['reason'])->toBe('moved'); // somebody has moved it since
    knockAs($boss, 'POST', "/inbox/t/{$ticket}/reassign", ['assignee_id' => $sara])->assertOk();
    rebind($tenant);
    expect(DB::table('tickets')->where('id', $ticket)->value('assignee_id'))->toBe($sara)
        ->and(DB::table('audit_log')->where('action_key', 'routing.manual_reassign')->count())->toBe(3)
        ->and(DB::table('routing_decisions')->where('ticket_id', $ticket)->where('trigger', 'manual')->count())->toBe(3); // nothing was erased
});

it('B5-C14: Undo is refused with its reason once the new agent has replied, the ticket is closed, or the right is missing', function () {
    ['scene' => $s, 'boss' => $boss, 'tenant' => $tenant] = liveScene();
    [$a, $b, $sara] = [$s->tickets['A'], $s->tickets['B'], $s->people['sara']->identifier()];
    $reason = fn (User $who, string $ticket, string $record): ?string => knockAs($who, 'GET', "/reports/live/tickets/{$ticket}/undo/{$record}")->assertOk()->json('reason');
    $ofA = knockAs($boss, 'POST', "/inbox/t/{$a->id}/reassign", ['assignee_id' => $sara])->assertOk()->json('record_id');
    $ofB = knockAs($boss, 'POST', "/inbox/t/{$b->id}/reassign", ['assignee_id' => $sara])->assertOk()->json('record_id');
    rebind($tenant);
    $mover = supervisor('All', [], ['supervision.reassign']);
    expect($reason($mover, $a->id, $ofA))->toBe('right') // back to the queue needs tickets.assign
        ->and($reason($boss, $a->id, $ofA))->toBeNull();

    rebind($tenant);
    $s->world->message($s->ago(-0.05), DB::table('tickets')->where('id', $a->id)->value('conversation_id'), 'agent', $sara);
    DB::connection('pgsql_platform')->table('tickets')->where('id', $b->id)->update(['status' => 'closed']);
    expect($reason($boss, $a->id, $ofA))->toBe('replied')->and($reason($boss, $b->id, $ofB))->toBe('gone');
});

it('B5-C03 … C05: the pull-in offers whoever is not in the queue, the floor first, a search for everybody else, and the end from the business hours', function () {
    ['scene' => $s, 'boss' => $boss, 'tenant' => $tenant] = liveScene();
    User::factory()->create(['name' => 'Zeritu Fixture']);
    commitFixtures();
    rebind($tenant);
    $sara = $s->people['sara']->identifier();
    $asked = knockAs($boss, 'GET', "/reports/live/queues/{$s->bonusQueue}/pull-in")->assertOk()->json();
    $names = fn (array $payload): array => array_map(fn (array $one): string => $payload['people'][$one['user_id']]['name'], $payload['candidates']);

    expect(array_diff(contractKeys('doc15-pull-in-dialog.json'), array_keys($asked)))->toBe([])
        ->and($asked['waiting'])->toBe(1)
        ->and($names($asked))->toContain('Sara Fixture', 'ሃና Fixture')->not->toContain('Abel Fixture') // Abel is a member
        ->and($asked['people'][$sara])->toBe(['name' => 'Sara Fixture', 'queues' => ['Deposits'], 'busy' => false]);
    $found = knockAs($boss, 'GET', "/reports/live/queues/{$s->bonusQueue}/pull-in?q=zeri")->json();
    expect($names($found))->toBe(['Zeritu Fixture']);
    // somebody who helps in one queue for a while cannot help in a second one at the same time: said before the door says it
    $safer = knockAs($boss, 'GET', "/reports/live/queues/{$s->saferQueue}/pull-in")->json();
    expect($safer['people'][$s->people['abel']->identifier()]['busy'])->toBeTrue();
    rebind($tenant);
    expect((new DateTimeImmutable($asked['default_expires_at']))->getTimestamp())->toBe((new DateTimeImmutable(app(PullInDialog::class)->payload($s->bonusQueue, 1, 0)['default_expires_at']))->getTimestamp());
});

it('B5-C03: who helps elsewhere since a second ago is offered as busy, although the picture of the floor is older', function () {
    ['scene' => $s, 'boss' => $boss, 'tenant' => $tenant] = liveScene();
    $hana = $s->people['hana']->identifier();
    $busy = fn (): bool => knockAs($boss, 'GET', "/reports/live/queues/{$s->bonusQueue}/pull-in")->assertOk()->json("people.{$hana}.busy");
    expect($busy())->toBeFalse();
    rebind($tenant);
    $s->member($s->saferQueue, 'hana', 30); // written without a word to the floor: nothing was announced, nothing forgotten

    expect($busy())->toBeTrue();
});

it('FR-11: somebody pulled in stands on the floor as temporary with the end, and leaves it again; both are audited', function () {
    ['scene' => $s, 'boss' => $boss, 'tenant' => $tenant] = liveScene();
    $sara = $s->people['sara']->identifier();
    $until = $s->world->at($s->ago(-120));
    knockAs($boss, 'POST', "/inbox/queues/{$s->bonusQueue}/pull-in", ['user_id' => $sara, 'expires_at' => $until, 'reason' => 'Help from the live floor'])->assertCreated();
    rebind($tenant);
    expect(audited('routing.pull_in.created')['actor'])->toBe($boss->identifier());
    $row = fn (): array => collect(floorSeenBy($boss)['queues'])->firstWhere('queue_id', $s->bonusQueue);
    $visit = $row()['temporary'];
    expect($visit)->toHaveCount(1)->and($visit[0]['name'])->toBe('Sara Fixture')->and(strtotime($visit[0]['until']))->toBe(strtotime($until));

    knockAs($boss, 'POST', "/inbox/queues/{$s->bonusQueue}/pull-in/{$sara}/end")->assertOk();
    rebind($tenant);
    expect(audited('routing.pull_in.ended')['actor'])->toBe($boss->identifier())->and($row()['temporary'])->toBe([]);
});

it('B5-C06: a forced status is on the floor with the name of who set it, and in the audit log', function () {
    ['scene' => $s, 'boss' => $boss, 'tenant' => $tenant] = liveScene();
    $hana = $s->people['hana']->identifier();
    knockAs($boss, 'POST', "/inbox/status/{$hana}/force", ['status' => 'away'])->assertOk();
    rebind($tenant);

    expect(collect(floorSeenBy($boss)['agents'])->firstWhere('id', $hana))->toMatchArray(['status' => 'away', 'origin' => 'forced', 'set_by' => 'Marta Fixture'])
        ->and(audited('agent.status_forced'))->toMatchArray(['actor' => $boss->identifier(), 'status' => 'away']);
});

it('B5-C07: the dialog counts exactly the people whom the message then names', function () {
    ['scene' => $s, 'boss' => $boss, 'tenant' => $tenant] = liveScene();
    $counted = knockAs($boss, 'GET', "/reports/live/queues/{$s->deposits}/recipients")->assertOk()->json();
    expect($counted)->toBe(['queue_id' => $s->deposits, 'name' => 'Deposits', 'count' => 3, 'online' => 2, 'away' => 1, 'offline' => 0, 'temporary' => 1]);

    $sent = knockAs($boss, 'POST', "/inbox/queues/{$s->deposits}/broadcast", ['note' => '[FIXTURE] keep it short'])->assertOk()->json('delivery.recipients');
    expect($sent)->toHaveCount($counted['count']);
    rebind($tenant);
    expect(audited('routing.broadcast_sent'))->toMatchArray(['actor' => $boss->identifier(), 'recipient_count' => 3]);
});

it('B5-C08: watching is audited and says who is watched; the page is the ordinary one', function () {
    ['scene' => $s, 'boss' => $boss, 'tenant' => $tenant] = liveScene();
    foreach (['E', 'A'] as $name) {
        app(ListProjector::class)->recomputeTicket($s->tickets[$name]->id);
    }
    $open = function (User $who, string $ticket): ?array {
        app(TenantContext::class)->clear();
        app(RlsSession::class)->clear();
        $seen = null;
        $this->actingAs($who, 'staff')->get("https://localhost/inbox/t/{$ticket}?monitor=1")->assertOk()->assertInertia(function (AssertableInertia $page) use (&$seen): AssertableInertia {
            $seen = $page->toArray()['props']['supervision'];

            return $page->component('Inbox/Workspace', false);
        });

        return $seen;
    };
    $entries = fn (): int => DB::connection('pgsql_platform')->table('audit_log')->where('tenant_id', $tenant)->where('action_key', 'supervision.monitor_opened')->count();

    expect($open($boss, $s->tickets['E']->id))->toMatchArray(['agent' => 'Sara Fixture', 'customer' => 'Fixture E', 'whisper' => true]);
    rebind($tenant);
    expect(audited('supervision.monitor_opened'))->toMatchArray(['actor' => $boss->identifier(), 'ticket_id' => $s->tickets['E']->id, 'agent_id' => $s->people['sara']->identifier()]);
    // nobody works on A, Sara opens her own ticket, and a reader without the right just reads: no banner and no entry
    $reader = grantPermissions(User::factory()->create(), ['tickets.view', 'conversations.view'], 'Plain reader');
    expect($open($boss, $s->tickets['A']->id))->toBeNull()
        ->and($open($s->people['sara'], $s->tickets['E']->id))->toBeNull()
        ->and($open($reader, $s->tickets['E']->id))->toBeNull()
        ->and($entries())->toBe(1);
});

it('B5-C08, BR-01: a whisper is an internal note through the ordinary door, and nothing goes to the customer', function () {
    ['scene' => $s, 'boss' => $boss, 'tenant' => $tenant] = liveScene();
    $chat = DB::table('tickets')->where('id', $s->tickets['E']->id)->value('conversation_id');
    app(ListProjector::class)->recomputeTicket($s->tickets['E']->id); // the inbox finds a chat by its list row
    knockAs($boss, 'POST', "/inbox/thread/{$chat}/note", ['body' => '[FIXTURE] ask for the receipt', 'idempotency_key' => (string) Str::uuid7()])->assertSuccessful();
    rebind($tenant);
    $note = DB::table('messages')->where('conversation_id', $chat)->where('body', '[FIXTURE] ask for the receipt')->first();

    expect((bool) $note->is_internal)->toBeTrue()->and($note->delivery_state)->toBeNull()
        ->and(DB::table('messages')->where('conversation_id', $chat)->where('direction', 'out')->where('is_internal', false)->count())->toBe(0);
});

it('reads the status of many people as it reads one of them (the floor asks once for everybody)', function () {
    ['scene' => $s] = liveScene();
    $ids = array_map(fn (User $user): string => $user->identifier(), array_values($s->people));
    $status = app(AgentStatus::class);
    $many = $status->currentMany($ids);

    foreach ($ids as $id) {
        expect($many[$id]['status'])->toBe($status->current($id)['status']);
    }
    expect($many)->toHaveCount(3);
});
