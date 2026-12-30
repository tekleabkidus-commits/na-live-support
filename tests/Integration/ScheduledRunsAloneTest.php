<?php

declare(strict_types=1);

use App\Domain\Automation\Rules\RuleWriter;
use App\Domain\Inbox\ReadModels\ListProjector;
use App\Domain\Inbox\ReadModels\ViewZsets;
use App\Domain\Inbox\Status\AgentStatus;
use App\Domain\Org\Seeding\OrganizationSeeder;
use App\Domain\Routing\Reopen\CourtesyHold;
use App\Domain\Routing\Rescue\HeartbeatRescue;
use App\Domain\Routing\Rescue\RescueFlags;
use App\Domain\Routing\Rescue\RescueTimers;
use App\Domain\Sla\Instances\StageLifecycle;
use App\Domain\Sms\Gateways\FixtureGatewaySeeder;
use App\Domain\Sms\Pipeline\EnqueueSms;
use App\Domain\Sms\Pipeline\SendRequest;
use App\Domain\Telegram\Window\WindowTracker;
use App\Domain\Tickets\Assignment\AssignTicket;
use App\Domain\Tickets\Creation\CreateTicket;
use App\Domain\Tickets\Creation\NewTicket;
use App\Domain\Tickets\Creation\TicketSource;
use App\Models\Ticket;
use App\Support\Settings\SettingsRepository;
use App\Support\Timers\DueSet;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\Process;

require_once __DIR__.'/../Feature/Sms/PipelineSupport.php';

/*
|--------------------------------------------------------------------------
| A scheduled command that two runs would spoil runs alone
|--------------------------------------------------------------------------
|
| First line: every entry of routes/console.php that refuses to overlap names how long its
| lock may live. Second line, for nine commands: a database lock that ends with its process.
| The first run stops here in the middle of its work, and the second one is a real process.
|
*/

const RUN_ALONE = [
    'automation:schedule-sweep', 'routing:rescue-sweep', 'sla:timers-sweep', 'sms:circuit-probe', 'sms:release-held',
    'sms:sweep-expired', 'sms:sweep-queued-ttl', 'telegram:health-poll', 'telegram:window-sweep',
];

/** The command as the scheduler or a person starts it: a process of its own. */
function anotherRun(string $command): Process
{
    $run = new Process([PHP_BINARY, 'artisan', ...explode(' ', $command)], base_path(), [
        'APP_ENV' => 'local', 'QUEUE_CONNECTION' => 'sync', 'TELEGRAM_API_BASE' => 'http://mock-telegram:8081', 'LOG_CHANNEL' => 'stderr',
    ], timeout: 60);
    $run->run();

    return $run;
}

/**
 * Run a command, stop it right after its first query that matches, start a second run beside it,
 * wait for that one, then let the first go on.
 */
function twoAtOnce(string $command, string $query, ?Closure $then = null, ?Closure $before = null): void
{
    commitFixtures();
    $second = null;
    DB::listen(static function ($event) use ($command, $query, $then, $before, &$second): void {
        if ($second === null && preg_match($query, $event->sql) === 1) {
            $second = '';
            $before?->__invoke();
            $run = anotherRun($command);
            $second = $run->getOutput().$run->getErrorOutput();
            expect($run->getExitCode())->toBe(0, $second);
            $then?->__invoke();
        }
    });

    [$exit, $output] = asPlatformWorker(static fn (): array => [Artisan::call($command), Artisan::output()]);
    expect($exit)->toBe(0, $output)
        ->and($second)->not->toBeNull('the first run was never stopped in the middle');
}

/** The database session of the first run is replaced, and its lock went with it: the second run works beside it. */
function loseTheLock(): void
{
    DB::connection('pgsql')->disconnect();
}

function outboxCount(string $tenantId, string $name): int
{
    return DB::connection('pgsql_platform')->table('outbox')->where('tenant_id', $tenantId)->where('name', $name)->count();
}

/** One SMS in this state, and its timer due. Returns the tenant. */
function smsDueFor(string $timer, string $state): string
{
    $scene = smsPipeScene();
    $settings = app(SettingsRepository::class);
    $settings->set('sms.hold_all_sends', $state === 'held');
    $queue = Queue::getFacadeRoot();
    Queue::fake();
    $made = DB::transaction(static fn () => app(EnqueueSms::class)->enqueue(new SendRequest(
        App\Domain\Sms\Catalog\SendableEvent::TicketResolved, $scene['ticket']->customer_id, $scene['ticket']->identifier(),
    )));
    $id = (string) $made->smsMessageId;
    if ($state === 'sent') {
        smsPipeRunJob($id);
    }
    $settings->set('sms.hold_all_sends', false);
    Queue::swap($queue); // the real queue again: here it does the job at once
    $tenant = $scene['tenant']->identifier();
    app(DueSet::class)->schedule($timer, DueSet::member($tenant, $id), 1);

    return $tenant;
}

/** A Telegram account with one chat whose reply window ends after this time. @return array{tenant: string, bot: string, conversation: string} */
function windowEndingIn(string $time): array
{
    $tenant = activateTenant(createTenant())->identifier();
    [, $conversation] = conversationFixture();
    $number = random_int(8_144_100_000, 8_144_999_999);
    $bot = App\Models\TelegramBot::query()->create([
        'telegram_bot_id' => $number, 'username' => 'fixture_alone_bot_'.$number, 'display_name' => 'Fixture Alone Bot',
        'bot_token' => $number.':FAKECREDssssssssssssssssssssssssssss', 'mode' => 'business',
    ]);
    $id = $conversation->identifier();
    DB::statement("UPDATE conversations SET channel = 'telegram', channel_ref_id = ?, reply_window_expires_at = clock_timestamp() + ?::interval, reply_window_state = 'open' WHERE id = ?", [$bot->id, $time, $id]);
    app(WindowTracker::class)->index($id, (string) DB::table('conversations')->where('id', $id)->value('reply_window_expires_at'));

    return ['tenant' => $tenant, 'bot' => (string) $bot->id, 'conversation' => $id];
}

it('every scheduled entry that refuses to overlap names how long its lock may live', function (): void {
    $seen = 0;
    foreach (app(Schedule::class)->events() as $event) {
        if (! $event->withoutOverlapping) {
            continue;
        }
        $seen++;
        [$minute, $hour] = explode(' ', $event->expression);
        $most = match (true) {
            $hour === '*' && str_contains($minute, '*') => 10, // every minute, every few minutes
            $hour === '*' => 59, // hourly: the next run is never blocked
            default => 1439, // 1440 is what Laravel takes when nobody names a number
        };
        expect($event->expiresAt)->toBeLessThanOrEqual($most, (string) $event->command);
    }
    expect($seen)->toBeGreaterThanOrEqual(19);
});

it('one SMS goes out once, also when a second run releases it at the same time', function (): void {
    $tenant = smsDueFor('sms_hold_release', 'held');
    Http::delete('http://mock-sms:8082/_recorded');
    try {
        twoAtOnce('sms:release-held', '/^select \* from "sms_messages"/');

        expect(Http::get('http://mock-sms:8082/_recorded')->json('sends'))->toHaveCount(1)
            ->and(outboxCount($tenant, 'sms.queued'))->toBe(1);
    } finally {
        cleanupTenants([$tenant]);
    }
});

it('an SMS ends once', function (string $command, string $timer, string $state, string $event): void {
    $tenant = smsDueFor($timer, $state);
    try {
        // The database stamps the hour of an SMS itself, so the clock of the run is three days ahead.
        twoAtOnce($command.' --now='.(int) ((microtime(true) + 3 * 86400) * 1_000_000), '/^select \* from "sms_messages"/');

        expect(outboxCount($tenant, $event))->toBe(1);
    } finally {
        cleanupTenants([$tenant]);
    }
})->with([
    'expired' => ['sms:sweep-expired', 'sms_expiry', 'sent', 'sms.expired'],
    'never sent' => ['sms:sweep-queued-ttl', 'sms_queued_ttl', 'queued', 'sms.failed'],
]);

/** Tickets of an agent who is away, and one timer for them that is due. @return array{tenant: string, agent: App\Models\User, tickets: list<Ticket>, due: string} */
function ticketsOfALostAgent(string $timer, int $tickets = 1): array
{
    $tenant = activateTenant(createTenant())->identifier();
    app(OrganizationSeeder::class)->seed();
    app(SettingsRepository::class)->set('routing.rescue.auto', true);
    $department = (string) DB::table('departments')->where('slug', 'payments')->value('id');
    [$lost, $admin] = array_map(static fn (string $name) => ticketActor(['tickets.view', 'tickets.assign', 'tickets.assign_self', 'tickets.status.change'], $name), ['Fixture Lost Agent', 'Fixture Alone Admin']);
    $made = [];
    for ($i = 0; $i < $tickets; $i++) {
        [, $conversation] = conversationFixture();
        $ticket = app(CreateTicket::class)->create(new NewTicket($conversation, TicketSource::Agent, departmentId: $department));
        app(AssignTicket::class)->assign($ticket->fresh(), $lost, $admin);
        $made[] = $ticket->fresh();
    }
    app(AgentStatus::class)->set($lost, 'away', 'heartbeat_lost');

    return ['tenant' => $tenant, 'agent' => $lost, 'tickets' => $made, 'due' => $timer === CourtesyHold::KIND ? (string) app(CourtesyHold::class)->onReopened($made[0]) : $lost->identifier()];
}

it('a ticket goes back also while somebody writes a row that only names it', function (string $timer): void {
    // A split does that: it writes a link to the ticket, and holds the chat that the return needs next. If the
    // return shut out such a writer, each of the two would wait for the other.
    $scene = ticketsOfALostAgent($timer);
    commitFixtures();
    $other = DB::connection('pgsql_platform');
    $other->beginTransaction();
    $other->select('SELECT 1 FROM tickets WHERE id = ? FOR KEY SHARE', [$scene['tickets'][0]->identifier()]); // what a foreign key takes
    DB::connection('pgsql')->statement("SET lock_timeout = '2s'");

    try {
        $visited = app($timer === CourtesyHold::KIND ? CourtesyHold::class : HeartbeatRescue::class)->visit($scene['due']);

        expect(is_array($visited) ? $visited['outcome'] : $visited)->toBe('returned')
            ->and($scene['tickets'][0]->fresh()->assignee_id)->toBeNull();
    } finally {
        $other->rollBack();
        DB::connection('pgsql')->statement('RESET lock_timeout');
        cleanupTenants([$scene['tenant']]);
    }
})->with([HeartbeatRescue::KIND, CourtesyHold::KIND]);

it('"the agent is back" waits for the sweep that is writing a flag of theirs', function (): void {
    $scene = ticketsOfALostAgent(HeartbeatRescue::KIND);
    commitFixtures();
    $sweep = DB::connection('pgsql_platform');
    $sweep->beginTransaction();
    $sweep->select('SELECT 1 FROM tickets WHERE id = ? FOR NO KEY UPDATE', [$scene['tickets'][0]->identifier()]);
    DB::connection('pgsql')->statement("SET lock_timeout = '300ms'");

    try {
        // Without the wait it would read past the flag that is not committed yet, and nobody would end that one.
        expect(fn () => app(RescueFlags::class)->agentIsBack($scene['agent']->identifier(), (string) Illuminate\Support\Str::uuid7()))->toThrow(QueryException::class, 'lock timeout');
    } finally {
        $sweep->rollBack();
        DB::connection('pgsql')->statement('RESET lock_timeout');
        cleanupTenants([$scene['tenant']]);
    }
});

it('an agent who comes back while the sweep is at work keeps what is left', function (string $status): void {
    $scene = ticketsOfALostAgent(HeartbeatRescue::KIND, 3);
    $back = false;
    $shown = null;
    DB::listen(static function ($event) use ($scene, $status, &$back, &$shown): void {
        if (! $back && str_starts_with($event->sql, 'insert into "rescue_flags"')) {
            $back = true;
            app(AgentStatus::class)->set($scene['agent'], $status);
        }
        if ($back && $shown === null && str_starts_with($event->sql, 'update "rescue_flags"')) {
            $shown = false;
        } elseif ($back && $shown === null && str_contains($event->sql, 'FOR NO KEY UPDATE') && DB::table('rescue_flags')->whereNull('cleared_at')->exists()) {
            app(ListProjector::class)->recomputeTicket($scene['tickets'][0]->identifier()); // the list has heard of the flag
            $shown = in_array($scene['tickets'][0]->identifier(), app(ViewZsets::class)->allIds('rescue'), true);
        }
    });

    try {
        $visited = app(HeartbeatRescue::class)->visit($scene['due']);

        expect($back)->toBeTrue()
            ->and($shown)->toBeTrue()
            ->and($visited)->toBe(['flagged' => 1, 'returned' => 0, 'outcome' => 'flagged'])
            ->and(Ticket::query()->where('assignee_id', $scene['agent']->identifier())->count())->toBe(3)
            ->and(DB::table('rescue_flags')->whereNull('cleared_at')->count())->toBe(0)
            ->and(app(ViewZsets::class)->allIds('rescue'))->toBe([]);
    } finally {
        commitFixtures();
        cleanupTenants([$scene['tenant']]);
    }
})->with(['online', 'away']);

it('a ticket that went back to the queue is not taken from its new agent', function (string $timer, string $query, string $told, bool $lockLost): void {
    $tenant = activateTenant(createTenant())->identifier();
    app(OrganizationSeeder::class)->seed();
    app(SettingsRepository::class)->set('routing.rescue.auto', true);
    $department = (string) DB::table('departments')->where('slug', 'payments')->value('id');
    [$lost, $new, $admin] = array_map(
        static fn (string $name) => ticketActor(['tickets.view', 'tickets.assign', 'tickets.assign_self', 'tickets.status.change'], $name),
        ['Fixture Lost Agent', 'Fixture New Agent', 'Fixture Alone Admin'],
    );
    [, $conversation] = conversationFixture();
    $ticket = app(CreateTicket::class)->create(new NewTicket($conversation, TicketSource::Agent, departmentId: $department));
    app(AssignTicket::class)->assign($ticket->fresh(), $lost, $admin);
    app(AgentStatus::class)->set($lost, 'away', 'heartbeat_lost');
    $due = $timer === CourtesyHold::KIND ? app(CourtesyHold::class)->onReopened($ticket->fresh()) : $lost->identifier();
    app(RescueTimers::class)->arm($tenant, $timer, (string) $due, 1);

    try {
        twoAtOnce('routing:rescue-sweep', $query, function () use ($ticket, $new, $admin): void {
            $now = Ticket::query()->findOrFail($ticket->identifier());
            if ($now->assignee_id === null) { // the second run gave it back: somebody else gets it
                app(AssignTicket::class)->assign($now, $new, $admin);
            }
        }, $lockLost ? loseTheLock(...) : null);

        $platform = DB::connection('pgsql_platform');
        $given = $platform->table('outbox')->where('tenant_id', $tenant)->where('name', 'ticket.assigned')
            ->whereRaw("payload->>'new_assignee_id' = ?", [$new->identifier()])->exists();
        expect($platform->table('tickets')->where('id', $ticket->identifier())->value('assignee_id'))->toBe($given ? $new->identifier() : null)
            ->and($platform->table('audit_log')->where('tenant_id', $tenant)->where('action_key', 'ticket.assigned')->whereRaw("payload->>'reason' = ?", [$told])->count())->toBe(1)
            ->and($platform->table('rescue_flags')->where('tenant_id', $tenant)->whereNull('cleared_at')->count())->toBe(0)
            ->and(outboxCount($tenant, 'rescue.flagged'))->toBe($timer === HeartbeatRescue::KIND ? 1 : 0)
            ->and(outboxCount($tenant, 'rescue.auto_returned'))->toBe($timer === HeartbeatRescue::KIND ? 1 : 0);
    } finally {
        cleanupTenants([$tenant]);
    }
})->with([
    'a lost agent' => [HeartbeatRescue::KIND, '/^select \* from "tickets" where "assignee_id"/', 'rescue:heartbeat_lost'],
    'a hold that ended' => [CourtesyHold::KIND, '/^select \* from "tickets" where "tickets"."id"/', 'reopen:hold_expired'],
])->with(['the lock holds' => [false], 'the lock was lost' => [true]]);

it('a rule of the clock fires once', function (bool $armed, bool $lockLost): void {
    $tenant = activateTenant(createTenant())->identifier();
    $author = grantAllPermissions(ticketActor([]));
    $writer = app(RuleWriter::class);
    $made = $writer->create(['name' => 'Nightly', 'trigger' => 'schedule', 'schedule_cron' => '0 2 * * *', 'conditions' => ['all' => []], 'actions' => [['type' => 'add_note', 'body' => 'tick']], 'cooldown_seconds' => 0], $author);
    $writer->activate($made['rule_id'], $made['revision_id'], $author);
    DB::table('automation_rules')->where('id', $made['rule_id'])->update(['schedule_next_run_at' => $armed ? DB::raw("clock_timestamp() - interval '1 minute'") : null]);

    try {
        twoAtOnce('automation:schedule-sweep', '/FROM automation_rules\s+WHERE trigger = \'schedule\' AND active/', before: $lockLost ? loseTheLock(...) : null);

        expect(DB::connection('pgsql_platform')->table('automation_rule_executions')->where('rule_id', $made['rule_id'])->count())->toBe($armed ? 1 : 0);
    } finally {
        $platform = DB::connection('pgsql_platform');
        $platform->table('automation_rules')->where('tenant_id', $tenant)->update(['active_revision_id' => null]);
        foreach (['automation_rule_executions', 'automation_rule_revisions', 'automation_rules'] as $table) {
            $platform->table($table)->where('tenant_id', $tenant)->delete();
        }
        cleanupTenants([$tenant]);
    }
})->with(['due' => [true], 'not armed yet: it does not fire' => [false]])
    ->with(['the lock holds' => [false], 'the lock was lost' => [true]]);

it('a clock that ran out is told once', function (): void {
    [$tenant, $ticket, $instance] = timerScene(60);
    commitFixtures();
    DB::connection('pgsql_platform')->table('sla_instance_stages')->where('instance_id', $instance->id)->where('stage', 'first_response')
        ->update(['clock_start_at' => DB::raw("clock_timestamp() - interval '10 minutes'")]);
    app(StageLifecycle::class)->recomputeTicket($ticket->identifier());

    try {
        twoAtOnce('sla:timers-sweep', '/^select \* from "sla_instance_stages" where "id"/');

        expect(outboxCount($tenant->identifier(), 'sla.warned'))->toBe(1)
            ->and(outboxCount($tenant->identifier(), 'sla.breached'))->toBe(1);
    } finally {
        cleanupTenants([$tenant->identifier()]);
    }
});

it('a reply window that ended stays ended', function (): void {
    $scene = windowEndingIn('3 seconds');
    try {
        // The first run looked at the clock before the end, the second one after it.
        twoAtOnce('telegram:window-sweep', '/^select "channel", "channel_ref_id", "reply_window_expires_at"/', before: static fn () => DB::select('SELECT pg_sleep(3)'));
        anotherRun('telegram:window-sweep');
        $row = DB::connection('pgsql_platform')->table('conversations')->where('id', $scene['conversation'])->value('reply_window_state');

        expect($row)->toBe('expired')
            ->and(outboxCount($scene['tenant'], 'telegram.window.expired'))->toBe(1);
    } finally {
        cleanupTenants([$scene['tenant']]);
    }
});

it('the health of a Telegram account changes once', function (): void {
    $scene = windowEndingIn('1 day');
    DB::table('telegram_bots')->where('id', $scene['bot'])->update(['health_status' => 'down']);
    config(['telegram.api_base' => 'http://mock-telegram:8081']); // the first run is this process; never the real Telegram
    app()->forgetInstance(App\Domain\Telegram\Api\TelegramBotApi::class);
    app()->forgetInstance(App\Domain\Telegram\Api\TelegramApi::class);
    try {
        twoAtOnce('telegram:health-poll', '/^select "health_status" from "telegram_bots"/');

        expect(outboxCount($scene['tenant'], 'channel.health.changed'))->toBe(1);
    } finally {
        cleanupTenants([$scene['tenant']]);
    }
});

it('an SMS gateway is asked once and changes once', function (): void {
    $tenant = activateTenant(createTenant());
    bindTenant($tenant);
    $gateway = app(FixtureGatewaySeeder::class)->seed('00000000-0000-7000-8000-0000000000aa')['geezsms'];
    commitFixtures();
    // The database stamps the hour of a change itself; a new row may bring its own.
    $platform = DB::connection('pgsql_platform');
    $platform->table('sms_gateways')->insert([
        'id' => (string) Illuminate\Support\Str::uuid7(), 'name' => 'Fixture Alone Gateway', 'circuit_state' => 'open', 'health' => 'down',
        'circuit_opened_at' => DB::raw("clock_timestamp() - interval '5 minutes'"),
    ] + (array) $platform->table('sms_gateways')->where('id', $gateway->identifier())->first());
    try {
        twoAtOnce('sms:circuit-probe', '/^select \* from "sms_gateways" where "circuit_state"/');

        expect($platform->table('audit_log')->where('tenant_id', $tenant->identifier())->where('action_key', 'sms.gateway.circuit_changed')->count())->toBe(1);
    } finally {
        cleanupTenants([$tenant->identifier()]);
    }
});

it('a second run ends at once, without an error, and says why', function (string $command): void {
    DB::connection('pgsql_platform')->selectOne('SELECT pg_advisory_lock(?, hashtext(?))', [0x73776570, $command]);
    try {
        $run = anotherRun($command);

        expect($run->getExitCode())->toBe(0)
            ->and($run->getOutput())->toContain($command.' is already running')
            ->and($run->getErrorOutput())->toContain('scheduled command: already running')->toContain('"command":"'.$command.'"');
    } finally {
        DB::connection('pgsql_platform')->selectOne('SELECT pg_advisory_unlock(?, hashtext(?))', [0x73776570, $command]);
    }
    expect(anotherRun($command)->getOutput())->not->toContain('already running');
})->with(RUN_ALONE);

it('the repair of the SLA clocks by hand is never skipped', function (): void {
    DB::connection('pgsql_platform')->selectOne('SELECT pg_advisory_lock(?, hashtext(?))', [0x73776570, 'sla:timers-sweep']);
    try {
        expect(anotherRun('sla:timers-sweep --rebuild')->getOutput())->toContain('rebuilt ');
    } finally {
        DB::connection('pgsql_platform')->selectOne('SELECT pg_advisory_unlock(?, hashtext(?))', [0x73776570, 'sla:timers-sweep']);
    }
});

it('says so when the database session was replaced during the run', function (): void {
    $said = [];
    Log::listen(static function ($line) use (&$said): void {
        $said[] = $line->message;
    });
    commitFixtures();
    DB::listen(static function ($event): void {
        if (str_contains($event->sql, 'pg_try_advisory_lock')) {
            DB::connection('pgsql')->disconnect(); // the next question makes a new session
        }
    });

    expect(asPlatformWorker(static fn (): int => Artisan::call('sms:release-held')))->toBe(0)
        ->and($said)->toContain('scheduled command: the lock was not held any more at the end (the database session was replaced during the run)');
});

it('after a hard kill the next run starts at once', function (): void {
    $holder = new Process([PHP_BINARY, 'tests/Support/hold-a-sweep.php'], base_path(), timeout: 60);
    $holder->start();
    $holder->waitUntil(static fn (string $type, string $said): bool => str_contains($said, 'working'));
    expect(anotherRun('sms:release-held')->getOutput())->toContain('already running');

    $holder->signal(SIGKILL);
    $holder->wait();

    expect(anotherRun('sms:release-held')->getOutput())->not->toContain('already running')->toContain('released 0');
});

it('shows the error of the work, and gives the lock back', function (bool $broken): void {
    $command = new class($broken) extends Illuminate\Console\Command
    {
        use App\Support\Operations\RunsAlone;

        protected $signature = 'fixture:alone';

        public function __construct(private readonly bool $broken)
        {
            parent::__construct();
        }

        public function handle(): int
        {
            // Broken: the work leaves its transaction as the error left it, and nothing more can be asked in it.
            return $this->broken ? (int) DB::statement('SELECT 1/0') : throw new RuntimeException('division by zero');
        }
    };
    $command->setLaravel(app());
    $run = static fn () => $command->run(new Symfony\Component\Console\Input\ArrayInput([]), new Symfony\Component\Console\Output\BufferedOutput);

    expect($run)->toThrow('division by zero');

    if ($broken) { // here the lock ends with the process; this process goes on, so by hand
        DB::connection('pgsql')->rollBack(0);
        DB::connection('pgsql')->selectOne('SELECT pg_advisory_unlock(?, hashtext(?))', [0x73776570, 'fixture:alone']);
    }
    // Another session of this database can take it (pg_locks would show every database of the server).
    expect(DB::connection('pgsql_platform')->scalar('SELECT pg_try_advisory_xact_lock(?, hashtext(?))', [0x73776570, 'fixture:alone']))->toBeTrue();
})->with(['a plain error' => [false], 'a broken transaction' => [true]]);
