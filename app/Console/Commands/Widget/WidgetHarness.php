<?php

declare(strict_types=1);

namespace App\Console\Commands\Widget;

use App\Domain\Conversations\Outbound\ComposeOutbound;
use App\Domain\Routing\Intake\TenantDefaultDepartment;
use App\Domain\Routing\Pipeline\RoutingPipeline;
use App\Domain\Tickets\Assignment\AssignTicket;
use App\Domain\Tickets\Assignment\RoutingCommit;
use App\Domain\Tickets\Creation\CreateTicket;
use App\Domain\Tickets\Creation\NewTicket;
use App\Domain\Tickets\Creation\TicketSource;
use App\Domain\Tickets\Resolution\ResolveTicket;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Tenancy\ResolutionSource;
use App\Support\Tenancy\RlsSession;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\BrowserFixtureSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Doc 13 SESSION-13 — THE HARNESS DRIVER (R-D13-1.1; local/testing/ci ONLY,
 * fixtures only). The browser suites cannot reach the staff side, so the
 * things a staff member or the platform would do to the harness visitor's
 * conversation are driven through the REAL doors from here — never a
 * shortcut past them:
 *
 *   widget:harness handoff      --visitor=<id>   the visitor's ticket through Doc 06's create door,
 *                                                routed by Doc 11 into the default queue (the queue card)
 *   widget:harness queue-jump                    an URGENT fixture ticket ahead of everyone (EC-06's test)
 *   widget:harness queue-clear                   every waiting ticket assigned away (a deterministic #1)
 *   widget:harness queue-fill   --value=N        N ordinary fixture tickets waiting in the default queue (the slower bands)
 *   widget:harness queue-unfill                  the fill's tickets marked spam (Doc 06's door; no assignment — the throughput window stays honest)
 *   widget:harness agent-join   --visitor=<id>   Doc 11's system assignment to the fixture agent
 *   widget:harness staff-reply  --visitor=<id> --text=…   a staff message through Doc 04's outbound door
 *   widget:harness resolve      --visitor=<id>   Doc 06's resolve door (Doc 12's CSAT armer follows)
 *   widget:harness split        --visitor=<id>   Doc 06's split door on the newest message (BR-04's test)
 *   widget:harness seed-messages --value=N       N staff messages through Doc 04's outbound door (the fold scene)
 *   widget:harness setting      --key=widget.cache.content --value=false   a registered setting through the one writer
 *
 * `--latest` picks the tenant's newest webchat conversation. Actor = the
 * fixture tenant's primary Super Admin (BrowserFixtureSeeder).
 */
final class WidgetHarness extends Command
{
    public const OPEN_SHIFT = ['open' => '00:00', 'close' => '24:00'];

    public const CLOSED_SHIFTS = [['open' => '06:00', 'close' => '06:01'], ['open' => '18:00', 'close' => '18:01']];

    protected $signature = 'widget:harness {action} {--visitor=} {--latest} {--text=} {--key=} {--value=}';

    protected $description = 'Doc 13 HARNESS driver: staff-side actions on the harness visitor through the real doors (local/testing/ci only)';

    /**
     * "Closed" still needs one drawn minute, so that the widget can say when it opens. That minute is
     * always more than 6 hours ahead: with a fixed one (00:00) the harness was open for one
     * minute every night, and a browser test that ran across midnight in Addis Ababa failed.
     *
     * @return array{open: string, close: string}
     */
    public static function closedShift(\DateTimeImmutable $localNow): array
    {
        return self::CLOSED_SHIFTS[(int) $localNow->format('G') < 12 ? 1 : 0];
    }

    public function handle(TenantContext $context, RlsSession $rls): int
    {
        if (! app()->environment(['local', 'testing', 'ci'])) {
            $this->error('widget:harness runs in local/testing/ci only');

            return self::FAILURE;
        }
        $row = DB::connection('pgsql_platform')->table('tenants')->where('name', 'Fixture Operator A')->first(['id']);
        if ($row === null || ! is_string($row->id)) {
            $this->error('run BrowserFixtureSeeder first');

            return self::FAILURE;
        }
        $context->clear();
        $context->bind($row->id, ResolutionSource::Console);
        $rls->set($row->id);
        // S13 Batch C: the driver heals its own fixture. On a fresh DB whose FIRST browser action is a staff-side
        // command (before any spec has fetched the key through the seeder) the harness widget row did not exist
        // (ModelNotFound on `config`) — found by the Batch C fresh-DB verdict's --last-failed subset. The seeder is
        // idempotent and clears the console context when it finishes, so the binding is re-applied after it.
        if (! \App\Models\Widget::query()->whereKey(\Database\Seeders\WidgetHarnessSeeder::WIDGET_ID)->exists()) {
            $this->callSilently('db:seed', ['--class' => \Database\Seeders\WidgetHarnessSeeder::class, '--force' => true]);
            $context->clear();
            $context->bind($row->id, ResolutionSource::Console);
            $rls->set($row->id);
        }
        // Same lesson, one layer down: on a fresh DB the default department/queue the driver routes into come from
        // Doc 07's InboxBrowserSeeder, which every inbox spec runs BEFORE the widget specs in a full battery (the
        // alphabetical order CI's Stage 4 has). A subset run had no such predecessor. The driver runs that same
        // seeder — the full battery's own precondition, not a new structure — when the default is missing.
        if (app(TenantDefaultDepartment::class)->resolve() === null) {
            $this->callSilently('db:seed', ['--class' => \Database\Seeders\InboxBrowserSeeder::class, '--force' => true]);
            $context->clear();
            $context->bind($row->id, ResolutionSource::Console);
            $rls->set($row->id);
        }
        try {
            return $this->run_((string) $this->argument('action'));
        } finally {
            $context->clear();
            $rls->clear();
        }
    }

    private function run_(string $action): int
    {
        $agent = User::query()->where('email', BrowserFixtureSeeder::PRIMARY_EMAIL)->firstOrFail();
        $general = app(TenantDefaultDepartment::class)->resolve();
        $department = $general['department_id'] ?? null;
        $queue = $general['queue_id'] ?? null;
        if (! is_string($department) || ! is_string($queue)) {
            $this->error('no default department/queue');

            return self::FAILURE;
        }

        if ($action === 'kb-seed') {
            // Doc 10's doors: a category + a PUBLISHED public article in en (the am fallback serves en — E07), reindexed.
            $slug = 'harness-payments-'.Str::lower(Str::random(5));
            $categoryId = app(\App\Domain\Kb\Categories\CategoryTree::class)->create(['en' => '[FIXTURE] Deposits & withdrawals', 'am' => '[FIXTURE] ተቀማጭ እና ማውጣት'], $slug, null, true, 'public', $agent->identifier());
            $article = app(\App\Domain\Kb\Articles\ArticleWriter::class)->create($categoryId, 'public', 'en', '[FIXTURE] How long do withdrawals take?', $agent->identifier());
            app(\App\Domain\Kb\Editor\WorkingCopy::class)->save($article['variant_id'], ['blocks' => [
                ['id' => 'b1', 'type' => 'paragraph', 'text' => '[FIXTURE] Withdrawals to telebirr and CBE Birr normally arrive within 15 minutes of approval. Bank transfers take up to one business day.'],
                ['id' => 'b2', 'type' => 'paragraph', 'text' => '[FIXTURE] Requests made after 17:00 are processed the next morning.'],
            ]]);
            app(\App\Domain\Kb\Workflow\Transitions::class)->publish($article['variant_id'], $agent, 'harness');
            app(\App\Domain\Kb\Search\KbSearchDocuments::class)->writeFor($article['variant_id']);
            $this->line('KB_CATEGORY='.$categoryId);
            $this->line('KB_ARTICLE='.$article['article_id']);
            $this->line('KB_VARIANT='.$article['variant_id']);

            return self::SUCCESS;
        }

        if ($action === 'config') {
            // A LIVE widget config version for the harness widget (the Designer's publish door lands at step 10 and
            // replaces this fixture write): pre-chat mode, the seeded forms, a proactive rule, the context allowlist.
            $widget = \App\Models\Widget::query()->findOrFail(\Database\Seeders\WidgetHarnessSeeder::WIDGET_ID);
            app(\App\Domain\Webchat\Seeding\WidgetFormSeeder::class)->seed($agent->identifier());
            $preChat = DB::table('forms')->where('name', \App\Domain\Webchat\Seeding\WidgetFormSeeder::PRE_CHAT)->value('id');
            $offline = DB::table('forms')->where('name', \App\Domain\Webchat\Seeding\WidgetFormSeeder::OFFLINE)->value('id');
            $mode = (string) ($this->option('value') ?: 'off');
            $messagesOnly = $mode === 'messages-only'; // B3-A01's matrix: Messages-only mode (no Home, no Help)
            if ($mode === 'file-prechat') {
                // Step 13b (SEC-04): a pre-chat form CARRYING A FILE FIELD, minted through Doc 12's own
                // doors exactly as WidgetFormSeeder mints the canonical pair (presence-by-name, no reseed).
                // The canonical Pre-chat stays two fields (the drawn law, B3-S05 F03/F04) — this is a
                // separate fixture form for the inert-render assertion only.
                $fileFormName = '[FIXTURE] File pre-chat';
                if (! DB::table('forms')->where('name', $fileFormName)->exists()) {
                    $fileFormId = app(\App\Domain\Forms\FormWriter::class)->create(['name' => $fileFormName, 'entity_bindings' => []], $agent->identifier());
                    app(\App\Domain\Forms\FormPublisher::class)->publish($fileFormId, [
                        'languages' => ['en', 'am'],
                        'steps' => [
                            ['key' => 'identity', 'title' => ['en' => 'So we can find your account', 'am' => 'መለያዎን እንድናገኝ'],
                                'fields' => [
                                    ['key' => 'name', 'type' => 'text', 'required' => true, 'label' => ['en' => 'Name', 'am' => 'ስም']],
                                    ['key' => 'screenshot', 'type' => 'file', 'required' => false, 'label' => ['en' => 'Screenshot', 'am' => 'ቅጽበታዊ ገጽ እይታ']],
                                ]],
                        ],
                        'completion' => ['tags' => ['pre-chat']],
                    ], $agent->identifier());
                }
                $preChat = DB::table('forms')->where('name', $fileFormName)->value('id');
            }
            $config = [
                'content' => ['tabs' => ['home' => ! $messagesOnly, 'help' => ! $messagesOnly], 'pre_chat_form_id' => $preChat, 'pre_chat_mode' => in_array($mode, ['optional', 'required'], true) || $mode === 'file-prechat' ? ($mode === 'file-prechat' ? 'optional' : $mode) : 'off', 'offline_form_id' => $offline,
                    'shortcuts' => [['kind' => 'chat', 'label' => ['en' => 'Where is my withdrawal?', 'am' => 'ገንዘቤ የት ደረሰ?'], 'target' => 'withdrawal'], ['kind' => 'url', 'label' => ['en' => 'Payment methods', 'am' => 'የክፍያ ዘዴዎች'], 'target' => 'https://customer.harness.localhost:8443/payments.html']]],
                'behavior' => [
                    'proactive' => [['id' => 'deposit-help', 'condition' => ['kind' => 'url', 'match' => '/deposit'], 'action' => ['kind' => 'message', 'message' => ['en' => '[FIXTURE] Stuck? I can check how long your deposit should take.', 'am' => '[FIXTURE] ተጣብቀዋል? ተቀማጭዎ ምን ያህል ጊዜ እንደሚወስድ ማረጋገጥ እችላለሁ።']]], ['id' => 'payments-help', 'condition' => ['kind' => 'url', 'match' => '/payments'], 'action' => ['kind' => 'message', 'message' => ['en' => '[FIXTURE] Questions about a payment method? Ask here.', 'am' => '[FIXTURE] ስለ ክፍያ ዘዴ ጥያቄ አለዎት? እዚህ ይጠይቁ።']]]],
                    'context_allowlist' => ['page', 'plan'],
                ],
            ];
            // S13 step 10: the Designer's publish door (validation + the A-62 gate + the audit + the config push) replaces the fixture write.
            $published = app(\App\Domain\Webchat\Designer\WidgetConfigPublisher::class)->publish($widget, $config, $agent->identifier(), 'harness');
            $id = $published['version_id'];
            $this->line('CONFIG_VERSION='.$id.' pre_chat='.$mode);

            return self::SUCCESS;
        }

        if ($action === 'chatbot-off' || $action === 'chatbot-on') {
            // K04 / FS-04: Doc 09's kill switch for the webchat chatbot surface — the widget shows the straight-to-queue
            // experience (no AI bubble, the handoff line + the queue card); `capabilities.chatbot` answers false.
            $id = app(\App\Domain\Ai\KillSwitch\KillSwitches::class)->flip('chatbot', null, null, $action === 'chatbot-off', 'harness fixture', $agent->identifier()); // tenant-wide: the switch grid's channel names are Doc 09's (telegram|web), the surface switch covers webchat
            $this->line('SWITCH='.$id.' '.$action);

            return self::SUCCESS;
        }

        if ($action === 'hours-close' || $action === 'hours-open') {
            // Doc 12's calendar door: the tenant default calendar's weekdays — closed = one minute, hours away from now; open = all day.
            $writer = app(\App\Domain\Hours\CalendarWriter::class);
            $calendar = DB::table('business_calendars')->where('is_tenant_default', true)->whereNull('department_id')->first(['id', 'timezone']);
            $calendarId = $calendar?->id;
            $timezone = is_string($calendar?->timezone) ? $calendar->timezone : 'Africa/Addis_Ababa';
            $now = app(\App\Domain\Routing\Hours\HoursContract::class)->now()->setTimezone(new \DateTimeZone($timezone));
            $weekdays = array_fill(1, 7, [$action === 'hours-open' ? self::OPEN_SHIFT : self::closedShift($now)]);
            if (is_string($calendarId)) {
                $writer->update($calendarId, ['weekdays' => $weekdays], $agent->identifier());
            } else {
                $calendarId = $writer->create('[FIXTURE] Harness hours', $timezone, $weekdays, $agent->identifier(), true, null);
            }
            $this->line('CALENDAR='.$calendarId.' '.$action);

            return self::SUCCESS;
        }

        if ($action === 'identity-sign') {
            // FR-07: a signed payload for THIS widget — the secret minted through the one minter when none exists.
            $widget = \App\Models\Widget::query()->findOrFail(\Database\Seeders\WidgetHarnessSeeder::WIDGET_ID);
            $secret = app(\App\Domain\Webchat\Identity\WidgetSecretMinter::class)->mint($widget, $agent->identifier());
            $payload = ['user_ref' => (string) ($this->option('key') ?: 'ab_4417'), 'name' => (string) ($this->option('text') ?: 'አበበ ታደሰ'), 'ts' => time()];
            ksort($payload);
            $sig = hash_hmac('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $secret);
            $this->line('SIGNED='.json_encode(['payload' => $payload, 'sig' => $sig], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        if ($action === 'setting') {
            $key = (string) $this->option('key');
            $raw = (string) $this->option('value');
            $value = match ($raw) {
                'true' => true, 'false' => false, default => is_numeric($raw) ? (int) $raw : $raw
            };
            app(\App\Support\Settings\SettingsRepository::class)->set($key, $value, \App\Support\Audit\AuditActor::PlatformAdmin, null, null, false);
            $this->line('SETTING='.$key.'='.$raw);

            return self::SUCCESS;
        }

        if ($action === 'queue-clear') {
            // Every waiting ticket of the default queue leaves it through Doc 11's system assignment
            // (fixture tickets from earlier runs) — the next handoff is #1 by construction.
            $waiting = app(\App\Domain\Routing\Waiting\WaitingSets::class);
            $n = 0;
            foreach ($waiting->head($queue, max(1, $waiting->depth($queue))) as $ticketId) {
                $ticket = Ticket::query()->find($ticketId);
                if ($ticket instanceof Ticket && $ticket->assignee_id === null) {
                    app(AssignTicket::class)->assignBySystem($ticket, $agent, new RoutingCommit((string) Str::uuid7(), $queue, 1000, false));
                    $n++;
                } else {
                    $waiting->remove($queue, $ticketId);
                }
            }
            app(\App\Domain\Routing\Estimator\BandMapper::class)->forget($queue); // the shown-band memory follows the emptied queue (step 13b)
            $this->line('QUEUE_CLEARED='.$n);

            return self::SUCCESS;
        }

        if ($action === 'queue-jump') {
            // The URGENT jump lands in the VISITOR's queue, and jumps only where that queue's priority rules say so
            // (Doc 11 FR-12: `urgent_priority` is a per-queue boost). Found by CI run 33984364961 and reproduced
            // locally: once the Doc 11 structure specs swap the department order, the tenant default is the
            // secondary department, whose queue has NO priority rules — the urgent ticket queued BEHIND the visitor
            // by plain FIFO and the position never rose. The scene now guarantees its own precondition through the
            // real door (audited `org.queue.boosts_changed`), never by assuming which queue is the default.
            $visitorTicket = $this->conversation()?->open_ticket_id;
            $visitorQueue = is_string($visitorTicket) ? DB::table('tickets')->where('id', $visitorTicket)->value('queue_id') : null;
            if (is_string($visitorQueue)) {
                $queue = $visitorQueue;
                $dept = DB::table('queues')->where('id', $queue)->value('department_id');
                if (is_string($dept)) {
                    $department = $dept;
                }
            }
            $rawRules = DB::table('queues')->where('id', $queue)->value('priority_rules');
            $decoded = is_string($rawRules) ? json_decode($rawRules, true) : null;
            /** @var list<string> $rules */
            $rules = is_array($decoded) ? array_values(array_filter($decoded, 'is_string')) : [];
            if (! in_array('urgent_priority', $rules, true)) {
                app(\App\Domain\Org\Structure\QueueWriter::class)->update($queue, ['priority_rules' => [...$rules, 'urgent_priority']], $agent->identifier());
                $this->line('QUEUE_RULES=urgent_priority added to '.$queue);
            }
            $customer = Customer::query()->create(['display_name' => 'Fixture Urgent Player', 'username' => '@fixture_urgent_'.Str::random(6), 'is_shell' => true, 'created_source' => 'staff']);
            $conversationId = (string) Str::uuid7();
            DB::table('conversations')->insert(['id' => $conversationId, 'tenant_id' => app(TenantContext::class)->tenantId(), 'channel' => 'fakechan', 'channel_ref_id' => 'harness', 'external_chat_id' => 'urgent-'.Str::random(8), 'customer_id' => $customer->getKey(), 'state' => 'active']);
            $conversation = Conversation::query()->findOrFail($conversationId);
            $ticket = app(CreateTicket::class)->create(new NewTicket($conversation, TicketSource::Agent, actor: $agent, priority: 'urgent', departmentId: $department));
            app(RoutingPipeline::class)->route($ticket, 'created', ['explicit_department_id' => $department, 'explicit_queue_id' => $queue]);
            $this->line('QUEUE_JUMP_TICKET='.$ticket->identifier());

            return self::SUCCESS;
        }

        if ($action === 'queue-fill') {
            // S13 step 13b (B3-S02 "busy, and a slower band" — register row 13): N ordinary fixture tickets routed
            // into the default queue through Doc 06's create door + Doc 11's pipeline, so the depth-driven
            // estimate (Doc 11 FR-13) reaches the slower bands. The shown-band memory is forgotten through the
            // mapper's own heal hook so the band answers the depth NOW (hysteresis otherwise holds the last band
            // for 30 s); the vocabulary and thresholds are untouched. Prints the depth and the band the widget's
            // Home will read (`Estimator::forQueue` — the same call `GET config` makes).
            $value = $this->option('value');
            $n = max(0, min(60, is_string($value) && $value !== '' ? (int) $value : 6)); // `--value=0` reads the estimate without filling
            for ($i = 0; $i < $n; $i++) {
                $customer = Customer::query()->create(['display_name' => 'Fixture Waiting Player', 'username' => '@fixture_waiting_'.Str::random(6), 'is_shell' => true, 'created_source' => 'staff']);
                $conversationId = (string) Str::uuid7();
                DB::table('conversations')->insert(['id' => $conversationId, 'tenant_id' => app(TenantContext::class)->tenantId(), 'channel' => 'fakechan', 'channel_ref_id' => 'harness', 'external_chat_id' => 'waiting-'.Str::random(8), 'customer_id' => $customer->getKey(), 'state' => 'active']);
                $conversation = Conversation::query()->findOrFail($conversationId);
                $ticket = app(CreateTicket::class)->create(new NewTicket($conversation, TicketSource::Agent, actor: $agent, departmentId: $department));
                app(RoutingPipeline::class)->route($ticket, 'created', ['explicit_department_id' => $department, 'explicit_queue_id' => $queue]);
            }
            $this->drainLanes();
            app(\App\Domain\Routing\Estimator\BandMapper::class)->forget($queue);
            // The estimator's internal detail is printed for the DRIVER only (a console line, never a customer surface):
            // the throughput of the last 30 minutes decides how deep the queue must be for the slower bands, and the
            // battery's own assignments (queue-clear, agent-join) raise it — the scene sizes its fill from this line.
            $detail = app(\App\Domain\Routing\Estimator\Estimator::class)->detail($queue, null);
            $this->line('QUEUE_FILLED='.$n);
            $this->line('QUEUE_DEPTH='.app(\App\Domain\Routing\Waiting\WaitingSets::class)->depth($queue));
            $this->line('THROUGHPUT30='.($detail['throughput30'] ?? 'null').' RAW_MINUTES='.round($detail['raw_minutes'], 1));
            $this->line('BAND='.$detail['band'].' DEGRADED='.($detail['degraded'] ? '1' : '0'));

            return self::SUCCESS;
        }

        if ($action === 'queue-unfill') {
            // The fill's own tickets leave through Doc 06's SPAM door (new → spam is the one legal exit that neither
            // assigns nor re-routes: the routing consumer skips spam, and N-14 keeps spam out of every metric) — never
            // through an assignment, which counts in Doc 11's 30-minute throughput window and inflates the very
            // estimate the scene reads (the third 13b run measured throughput30 = 239, then 485, after clears of
            // 128-ticket fills); new → resolved is illegal (Doc 06's matrix). The waiting set forgets them, the band
            // memory follows, and the lanes drain before returning.
            $ids = DB::table('tickets as t')->join('conversations as c', 'c.id', '=', 't.conversation_id')
                ->where('c.channel', 'fakechan')->where('c.external_chat_id', 'like', 'waiting-%')
                ->whereNull('t.assignee_id')->whereNotIn('t.status', ['resolved', 'closed', 'spam'])->pluck('t.id');
            $waiting = app(\App\Domain\Routing\Waiting\WaitingSets::class);
            $n = 0;
            foreach ($ids as $id) {
                $ticket = is_string($id) ? Ticket::query()->find($id) : null;
                if (! is_string($id) || ! $ticket instanceof Ticket) {
                    continue;
                }
                try {
                    app(\App\Domain\Tickets\Spam\SpamTicket::class)->mark($ticket, $agent, '[FIXTURE] queue-fill cleanup (S13 step 13b)');
                } catch (\Throwable $e) {
                    $this->line('UNFILL_SKIPPED='.$ticket->identifier().' '.$e::class);
                }
                $waiting->remove($queue, $id);
                $n++;
            }
            $this->drainLanes();
            app(\App\Domain\Routing\Estimator\BandMapper::class)->forget($queue);
            $this->line('QUEUE_UNFILLED='.$n);
            $this->line('QUEUE_DEPTH='.$waiting->depth($queue));

            return self::SUCCESS;
        }

        $conversation = $this->conversation();
        if ($conversation === null) {
            $this->error('no webchat conversation for that visitor');

            return self::FAILURE;
        }
        $this->line('CONVERSATION='.$conversation->identifier());

        switch ($action) {
            case 'handoff':
                if (is_string($conversation->open_ticket_id)) {
                    // Doc 09 already handed off (the fixture-tagged message reached the mock AI): the open ticket IS the handoff.
                    $this->line('TICKET='.$conversation->open_ticket_id.' (existing)');

                    return self::SUCCESS;
                }
                try {
                    $ticket = app(CreateTicket::class)->create(new NewTicket($conversation, TicketSource::AiHandoff, departmentId: $department));
                } catch (\App\Domain\Conversations\Storage\OpenTicketExists) {
                    // The AI handoff raced this command (its queued turn created the ticket between our read and our create): same outcome.
                    $this->line('TICKET=(raced: the AI handoff created it)');

                    return self::SUCCESS;
                }
                app(RoutingPipeline::class)->route($ticket, 'created', ['explicit_department_id' => $department, 'explicit_queue_id' => $queue]);
                $this->line('TICKET='.$ticket->identifier());

                return self::SUCCESS;
            case 'agent-join':
                $ticket = $this->openTicket($conversation);
                app(AssignTicket::class)->assignBySystem($ticket, $agent, new RoutingCommit((string) Str::uuid7(), $queue, 1000, false)); // a fixture agent: the capacity is not the lesson here
                $this->line('ASSIGNED='.$agent->identifier());

                return self::SUCCESS;
            case 'staff-reply':
                $text = (string) $this->option('text');
                $message = app(ComposeOutbound::class)->compose($conversation, 'agent', $agent->identifier(), 'text', $text !== '' ? $text : 'Hello from the fixture agent.', 'harness:'.Str::uuid7());
                $this->line('MESSAGE='.$message->identifier());

                return self::SUCCESS;
            case 'seed-messages':
                // S13 step 13c (P-FOLD, frame row 20): N staff messages through Doc 04's outbound door —
                // the 200-message scene the fold leg needs. Bounded; the lanes drain after (the bulk law).
                $n = max(1, min(250, is_string($this->option('value')) && $this->option('value') !== '' ? (int) $this->option('value') : 210));
                for ($i = 1; $i <= $n; $i++) {
                    app(ComposeOutbound::class)->compose($conversation, 'agent', $agent->identifier(), 'text', sprintf('[FIXTURE] history line %03d', $i), null);
                }
                $this->drainLanes(300);
                $this->line('SEEDED='.$n);

                return self::SUCCESS;

            case 'split':
                // Doc 06 FR-21 through the REAL split door (permission-checked, audited, its own internal
                // note): the newest message becomes the linked ticket's anchor. BR-04's law is what the
                // widget spec then asserts — the visitor's thread shows NOTHING of it (step 13b, FR-10/BR-04).
                $ticket = $this->openTicket($conversation);
                $messageId = DB::table('messages')->where('conversation_id', $conversation->identifier())->orderByDesc('created_at')->value('id');
                if (! is_string($messageId)) {
                    $this->error('no message to split on');

                    return self::FAILURE;
                }
                $linked = app(\App\Domain\Tickets\Split\SplitTicket::class)->split($ticket, [$messageId], $agent, $department, null, '[FIXTURE] split (harness)');
                $this->line('SPLIT='.$linked->identifier());

                return self::SUCCESS;
            case 'block':
            case 'unblock':
                // G02: a blocked visitor sees the paused copy (vocabulary-gated), never a failure word; through Doc 04's own door.
                $blocking = app(\App\Domain\Conversations\Actions\ConversationBlocking::class);
                $conversation = $action === 'block' ? $blocking->block($conversation, null, 'harness fixture') : $blocking->unblock($conversation, null, 'harness fixture');
                $this->line('STATE='.$conversation->state);

                return self::SUCCESS;
            case 'note':
                // SEC-06's positive control: an internal note in the visitor's conversation — the staff thread sees it, the visitor never does.
                $text = (string) $this->option('text');
                $note = app(\App\Domain\Conversations\Notes\NotesWriter::class)->addSystemNote($conversation, $text !== '' ? $text : '[FIXTURE] STAFF ONLY note');
                $this->line('NOTE='.$note->identifier());

                return self::SUCCESS;
            case 'resolve':
                $ticket = $this->openTicket($conversation);
                app(ResolveTicket::class)->resolve($ticket, $agent, 'Resolved from the harness (fixture).');
                $this->line('RESOLVED='.$ticket->identifier());

                return self::SUCCESS;
            default:
                $this->error('action must be handoff|queue-jump|agent-join|staff-reply|resolve|split|seed-messages|block|unblock|note');

                return self::FAILURE;
        }
    }

    /**
     * Bulk fixture work leaves the platform's own lanes with events to consume (routing, automation, SLA, projections,
     * indexing — the dev/CI compose runs ONE process per family). The driver waits for them to drain, bounded, so the
     * next scene meets a quiet platform and its waits stay honest; the wait is printed, never hidden.
     */
    private function drainLanes(int $maxSeconds = 150): void
    {
        $redis = app('redis')->connection('durable');
        $start = microtime(true);
        $pending = 0;
        $settled = 0; // the relay hands the outbox to the lanes about once a second — two quiet readings in a row count as drained
        do {
            $pending = DB::table('outbox')->whereNull('relayed_at')->count();
            foreach (['automation', 'default', 'routing', 'ai', 'search'] as $lane) { // `ai`: every fixture ticket also queues Doc 09's subject generation
                $len = $redis->command('llen', ['queues:'.$lane]);
                $pending += is_numeric($len) ? (int) $len : 0;
            }
            $settled = $pending === 0 ? $settled + 1 : 0;
            if ($settled >= 2) {
                break;
            }
            usleep(500_000);
        } while (microtime(true) - $start < $maxSeconds);
        $this->line('LANES_DRAINED='.($pending === 0 ? '1' : '0').' AFTER_MS='.(int) ((microtime(true) - $start) * 1000).' PENDING='.$pending);
    }

    private function conversation(): ?Conversation
    {
        $visitor = $this->option('visitor');
        $q = Conversation::query()->where('channel', 'webchat');
        if (is_string($visitor) && $visitor !== '') {
            $q->where('external_chat_id', $visitor);
        } elseif (! $this->option('latest')) {
            return null;
        }
        $found = $q->orderByDesc('created_at')->first();

        return $found instanceof Conversation ? $found : null;
    }

    private function openTicket(Conversation $conversation): Ticket
    {
        $id = $conversation->open_ticket_id;
        if (! is_string($id)) {
            throw new \RuntimeException('the conversation has no open ticket — run handoff first');
        }

        return Ticket::query()->findOrFail($id);
    }
}
