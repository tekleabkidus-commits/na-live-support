<?php

declare(strict_types=1);

use App\Domain\Foundation\Tenancy\TenantLifecycle;
use App\Domain\Foundation\Tenancy\TenantState;
use App\Domain\Telegram\Window\WindowTracker;
use App\Models\Conversation;
use App\Models\TelegramBot;
use App\Support\Audit\AuditActor;
use App\Support\Tenancy\TenantContext;
use App\Support\Tenancy\VisitsActiveTenants;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Process\Process;

/*
|--------------------------------------------------------------------------
| The scheduler's own commands, run the way the scheduler runs them
|--------------------------------------------------------------------------
|
| `schedule:work` starts every entry of routes/console.php as its own `php artisan`
| process, with NO tenant bound. So do these tests: the command line is the schedule
| entry's own, the process is new, and the fixtures are committed. Five commands passed
| their in-process tests for months and crashed on every real run, because the test had
| already bound the tenant for them.
|
*/

/** Run a routes/console.php entry as the scheduler does. */
function runScheduled(string $command): Process
{
    $event = collect(app(Schedule::class)->events())
        ->first(static fn ($event): bool => preg_match('/ '.preg_quote($command, '/').'$/', (string) $event->command) === 1);
    expect($event)->not->toBeNull("{$command} is not in routes/console.php");

    $process = Process::fromShellCommandline((string) $event->command, base_path(), [
        'APP_ENV' => 'local',
        'TELEGRAM_API_BASE' => 'http://mock-telegram:8081',
        // No AI provider: nothing listens there. The supervisor falls back to its templates.
        'ADDIS_AI_BASE_URL' => 'http://127.0.0.1:1', 'ADDIS_AI_API_KEY' => 'FAKECRED', 'AI_EGRESS_PROXY' => '',
        'AI_EMBEDDINGS_BASE_URL' => 'http://127.0.0.1:1',
        'QUEUE_CONNECTION' => 'sync',
    ], timeout: 60);
    $process->run();

    return $process;
}

/** A committed, active tenant with something for each of the five commands to do. */
function scheduledScene(): array
{
    [$tenant, $tenantId, , $ticket] = supervisorScene();
    DB::connection('pgsql')->beginTransaction();
    bindTenant($tenant);

    $number = random_int(8_144_100_000, 8_144_999_999);
    $bot = TelegramBot::query()->create([
        'telegram_bot_id' => $number, 'username' => 'fixture_sched_bot_'.$number, 'display_name' => 'Fixture Scheduler Bot',
        'bot_token' => $number.':FAKECREDssssssssssssssssssssssssssss', 'mode' => 'business',
    ]);
    $conversation = Conversation::query()->create([
        'customer_id' => $ticket->customer_id, 'channel' => 'telegram', 'channel_ref_id' => $bot->id, 'external_chat_id' => (string) $number,
    ]);
    DB::statement("UPDATE conversations SET reply_window_expires_at = clock_timestamp() - interval '1 minute', reply_window_state = 'open' WHERE id = ?", [$conversation->identifier()]);

    $manager = inboxScopedActor('All', 'Fixture Scheduler Manager');
    grantPermissions($manager, ['reports.supervisor.live', 'tickets.view', 'conversations.view'], 'Fixture Scheduler Manager Role');
    commitFixtures();
    resolveScheduledTicket($ticket->identifier());

    for ($i = 0; $i < 17; $i++) {
        classifyRow($tenantId, $conversation->identifier(), 'withdrawals', -1, "date_trunc('hour', clock_timestamp()) - interval '30 minutes'");
    }

    return ['model' => $tenant, 'tenant' => $tenantId, 'bot' => $bot, 'conversation' => $conversation->identifier(), 'ticket' => $ticket->identifier()];
}

/** Straight to `resolved`: the app role may not write the status column outside its service. */
function resolveScheduledTicket(string $ticketId): void
{
    DB::connection('pgsql_platform')->table('tickets')->where('id', $ticketId)->update(['status' => 'resolved', 'resolved_at' => DB::raw('clock_timestamp()')]);
}

function scheduledOutbox(string $tenantId, string $name): int
{
    return DB::connection('pgsql_platform')->table('outbox')->where('tenant_id', $tenantId)->where('name', $name)->count();
}

it('telegram:window-sweep expires a due reply window in EVERY active tenant, and in no suspended one', function (): void {
    $scenes = [scheduledScene(), scheduledScene(), scheduledScene()];
    $platform = DB::connection('pgsql_platform');

    try {
        DB::connection('pgsql')->beginTransaction();
        $suspended = $scenes[2]['model'];
        asTenant($suspended, fn () => app(TenantLifecycle::class)->transition($suspended->refresh(), TenantState::Suspended, AuditActor::System, reason: 'fixture pause'));
        commitFixtures();

        // After ALL scenes: building one flushes the cache store the window index lives in.
        foreach ($scenes as $scene) {
            asTenant($scene['model'], fn () => app(WindowTracker::class)->index($scene['conversation'], (string) DB::table('conversations')->where('id', $scene['conversation'])->value('reply_window_expires_at')));
        }

        $run = runScheduled('telegram:window-sweep');

        expect($run->getExitCode())->toBe(0, $run->getOutput().$run->getErrorOutput());
        $states = array_map(static fn (array $scene): mixed => $platform->table('conversations')->where('id', $scene['conversation'])->value('reply_window_state'), $scenes);
        expect($states)->toBe(['expired', 'expired', 'open'])
            ->and(scheduledOutbox($scenes[0]['tenant'], 'telegram.window.expired'))->toBe(1)
            ->and(scheduledOutbox($scenes[1]['tenant'], 'telegram.window.expired'))->toBe(1);
    } finally {
        cleanupTenants(array_column($scenes, 'tenant'));
    }
});

it('telegram:health-poll asks Telegram about each active bot, with that bot\'s own token', function (): void {
    $scenes = [scheduledScene(), scheduledScene()];
    Http::delete('http://mock-telegram:8081/_recorded');

    try {
        $run = runScheduled('telegram:health-poll');

        expect($run->getExitCode())->toBe(0, $run->getOutput().$run->getErrorOutput());
        $asked = collect(Http::get('http://mock-telegram:8081/_recorded')->json('calls'))->where('method', 'getWebhookInfo')->pluck('token')->all();
        foreach ($scenes as $scene) {
            expect($asked)->toContain($scene['bot']->bot_token)
                ->and(DB::connection('pgsql_platform')->table('telegram_bots')->where('id', $scene['bot']->id)->value('last_polled_at'))->not->toBeNull();
        }
    } finally {
        cleanupTenants(array_column($scenes, 'tenant'));
    }
});

it('telegram:health-poll leaves the browser fixture\'s "down" bot down, and a new seed repairs an old one', function (): void {
    // The poll runs beside the browser suite. A "down" written on the row with no cause behind
    // it was healed mid-suite, and the S06 health screen then showed the other bot.
    $platform = DB::connection('pgsql_platform');
    $fixtures = ['Fixture Operator A', 'Fixture Operator B'];
    $before = $platform->table('tenants')->whereIn('name', $fixtures)->pluck('id')->all();
    $bot = fn () => $platform->table('telegram_bots')->where('username', 'fixture_promo_bot');
    $seed = function (): void {
        foreach (['BrowserFixtureSeeder', 'TelegramBrowserSeeder'] as $seeder) {
            $run = Process::fromShellCommandline(Illuminate\Console\Application::formatCommandString("db:seed --class={$seeder} --force"), base_path(), ['APP_ENV' => 'local'], timeout: 60);
            expect($run->run())->toBe(0, $run->getOutput().$run->getErrorOutput());
        }
    };
    $poll = function (): void {
        $run = runScheduled('telegram:health-poll');
        expect($run->getExitCode())->toBe(0, $run->getOutput().$run->getErrorOutput());
    };

    try {
        $seed();
        expect($bot()->value('health_status'))->toBe('down');
        $poll();
        expect($bot()->value('health_status'))->toBe('down', 'the poll found the cause behind it');

        // A database seeded hours ago: the failures left the one-hour window, the poll healed the bot.
        $platform->table('messages')->where('tenant_id', $bot()->value('tenant_id'))->update(['created_at' => DB::raw("created_at - interval '2 hours'")]);
        $poll();
        expect($bot()->value('health_status'))->toBe('healthy');
        $seed();
        $poll();
        expect($bot()->value('health_status'))->toBe('down');
    } finally {
        cleanupTenants($platform->table('tenants')->whereIn('name', $fixtures)->whereNotIn('id', $before)->pluck('id')->all());
    }
});

it('ai:supervisor-hourly, ai:supervisor-daily and ai:embed-ticket-summaries reach the tenant\'s own work', function (): void {
    $scene = scheduledScene();

    try {
        $hourly = runScheduled('ai:supervisor-hourly');
        expect($hourly->getExitCode())->toBe(0, $hourly->getOutput().$hourly->getErrorOutput())
            ->and(scheduledOutbox($scene['tenant'], 'ai.anomaly.detected'))->toBe(1, 'the withdrawals spike raised its alert');

        $daily = runScheduled('ai:supervisor-daily');
        expect($daily->getExitCode())->toBe(0, $daily->getOutput().$daily->getErrorOutput())
            ->and(scheduledOutbox($scene['tenant'], 'ai.digest.ready'))->toBeGreaterThan(0, 'the manager got a digest');

        // With no provider the ticket is skipped for the next night; "1 skipped" is the tenant's
        // one resolved ticket, found. The success half is the next test.
        $embed = runScheduled('ai:embed-ticket-summaries');
        expect($embed->getExitCode())->toBe(0, $embed->getOutput().$embed->getErrorOutput())
            ->and($embed->getOutput())->toContain('0 embedded, 1 skipped');
    } finally {
        cleanupTenants([$scene['tenant']]);
    }
});

it('ai:embed-ticket-summaries stores the summary when the provider answers — no tenant bound', function (): void {
    [$tenant, $tenantId, $conversation, $ticket] = supervisorScene();

    try {
        DB::connection('pgsql')->beginTransaction();
        bindTenant($tenant);
        copilotCustomerMessage($tenantId, $conversation, '[FIXTURE] my deposit is late');
        commitFixtures();
        resolveScheduledTicket($ticket->identifier());
        copilotDriver(new App\Domain\Ai\Providers\ProviderResponse('[FIXTURE] Deposit was late; resolved.', 10, 5), copilotEmbedding(5));

        [$exit, $output] = asPlatformWorker(fn (): array => [Artisan::call('ai:embed-ticket-summaries'), Artisan::output()]);

        expect($exit)->toBe(0)
            ->and($output)->toContain('1 embedded, 0 skipped')
            ->and(DB::connection('pgsql_platform')->table('ai_ticket_summaries')->where('ticket_id', $ticket->identifier())->count())->toBe(1);
    } finally {
        cleanupTenants([$tenantId]);
    }
});

it('one tenant\'s failure is reported and does not stop the next tenant; nothing stays bound', function (): void {
    $ids = [];
    for ($i = 0; $i < 2; $i++) {
        $ids[] = activateTenant(createTenant())->identifier();
    }
    commitFixtures();
    sort($ids);

    $command = new class($ids) extends Command
    {
        use VisitsActiveTenants;

        protected $signature = 'fixture:visit';

        /** @var list<string> */
        public array $visited = [];

        /** @param list<string> $ids */
        public function __construct(private readonly array $ids)
        {
            parent::__construct();
        }

        public function handle(): int
        {
            $list = implode(', ', array_map(static fn (string $id): string => "'{$id}'", $this->ids));

            return $this->visitActiveTenants('fixture', "SELECT id FROM tenants WHERE id IN ({$list})", function (): void {
                $this->visited[] = app(TenantContext::class)->tenantId();
                if (count($this->visited) === 1) {
                    throw new RuntimeException('fixture failure');
                }
            });
        }
    };
    $command->setLaravel(app());

    try {
        $output = new BufferedOutput;
        $failed = asPlatformWorker(fn (): int => $command->run(new ArrayInput([]), $output));

        expect($command->visited)->toBe($ids)
            ->and($failed)->toBe(1)
            ->and($output->fetch())->toContain($ids[0])
            ->and(app(TenantContext::class)->isBound())->toBeFalse();
    } finally {
        cleanupTenants($ids);
    }
});

it('EVERY command in routes/console.php starts with no tenant bound and finishes without an error', function (): void {
    $scene = scheduledScene();

    try {
        [$broken, $ran] = [[], []];
        foreach (app(Schedule::class)->events() as $event) {
            if (preg_match('/ ([a-z-]+:[a-z-]+(?: --[a-z-]+)*)$/', (string) $event->command, $match) !== 1) {
                expect((string) $event->command)->toBe('', 'a command that this test does not understand');

                continue; // a queued job, not a command
            }
            $ran[] = $match[1];
            $run = runScheduled($match[1]);
            // A monitor may exit non-zero for a finding; a crash names its exception.
            if (preg_match('/SQLSTATE|Exception|LogicException|\bError\b|failed \(/', $run->getOutput().$run->getErrorOutput(), $why) === 1) {
                $broken[$match[1]] = Str::limit($run->getOutput().$run->getErrorOutput(), 400);
            }
        }

        expect($broken)->toBe([])->and($ran)->toContain('ops:doctor --scheduled');
    } finally {
        cleanupTenants([$scene['tenant']]);
    }
});
