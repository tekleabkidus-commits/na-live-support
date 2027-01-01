<?php

declare(strict_types=1);

use App\Domain\Conversations\Privacy\EraseMessages;
use App\Domain\Customers\Search\CustomerSearch;
use App\Domain\Privacy\Erasure\ErasureHook;
use App\Domain\Privacy\Erasure\ErasureRunner;
use App\Domain\Privacy\Erasure\ErasureScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require_once __DIR__.'/PrivacySupport.php';

/*
| Doc 17 FR-15, FR-16, T-05, FS-03, BR-03, AC-05: what an erasure does to the data. The fixture
| customer has something in every table, and the check afterwards reads every table.
*/

beforeEach(function (): void {
    Storage::fake(config()->string('media.disk'));
    [$this->tenant, $this->asks, $this->decides] = erasureCompany();
});

afterEach(function (): void {
    cleanupTenants([$this->tenant->identifier()]);
});

it('FR-15/AC-05: after an erasure no table of the company holds the person any more, except the opt-out and the audit log; the neighbour is untouched', function (): void {
    $subject = subjectWithEverything($this->tenant, $this->asks);
    $neighbour = subjectWithEverything($this->tenant, $this->asks, 'Neighbour', '+251900002828', '5544332211', 'neighbour_fixture');
    $before = tracesOf($this->tenant, SUBJECT_MARKS);
    expect(count($before))->toBeGreaterThanOrEqual(25, 'the fixture must reach every table, or the test proves little: '.json_encode($before));
    $others = tracesOf($this->tenant, ['Neighbour', '+251900002828', '5544332211']);

    $request = eraseNow($this->tenant, $this->asks, $this->decides, $subject['customer']);

    expect($request->status)->toBe('completed')
        ->and(array_keys(tracesOf($this->tenant, SUBJECT_MARKS)))->toBe(['sms_optouts'])
        ->and(tracesOf($this->tenant, ['Neighbour', '+251900002828', '5544332211']))->toBe($others);
    $disk = Storage::disk(config()->string('media.disk'));
    expect($disk->allFiles("t/{$this->tenant->identifier()}/conversations/{$subject['conversation']}"))->toBe([])
        ->and($disk->exists($neighbour['key']))->toBeTrue();
    // The queue's own list knows no company, so the look into every table above does not see it.
    $failed = DB::connection('pgsql_platform')->table('failed_jobs')->where('payload', 'like', "%{$this->tenant->identifier()}%")->pluck('payload')->implode('');
    expect($failed)->toContain('Neighbour')->not->toContain('Zerubabel')->not->toContain('7788990011')
        // A tag that others use too is a category; one of this person only is not.
        ->and(DB::table('tickets')->where('id', $subject['ticket'])->value('tags'))->toBe('{refund}')
        ->and(json_decode((string) DB::table('ticket_list_items')->where('ticket_id', $subject['ticket'])->value('tags'), true))->toBe(['refund'])
        ->and(DB::table('tickets')->where('id', $neighbour['ticket'])->value('tags'))->toBe('{refund,Neighbour-0911}');
});

it('FR-15: a list of tickets that staff took out as a file goes too, for nobody can take one line out of it; a file of figures stays', function (): void {
    $subject = subjectWithEverything($this->tenant, $this->asks);
    $disk = Storage::disk(config()->string('media.disk'));
    $file = function (string $target) use ($disk): string {
        $id = (string) Str::uuid7();
        $disk->put($path = "t/{$this->tenant->identifier()}/exports/report-{$id}.csv", 'Zerubabel Fixture,+251900001717');
        DB::connection('pgsql_platform')->table('report_exports')->insert(['id' => $id, 'tenant_id' => $this->tenant->identifier(), 'requested_by' => $this->asks->identifier(), 'target' => $target, 'format' => 'csv', 'scope' => '{}', 'state' => 'done', 'path' => $path, 'reference' => 'R-'.Str::random(6), 'expires_at' => now()->addDays(7)]);

        return $path;
    };
    $list = $file('list:tickets.created:value');
    $figures = $file('report:agents');

    $request = eraseNow($this->tenant, $this->asks, $this->decides, $subject['customer']);

    expect($request->status)->toBe('completed')->and($disk->exists($list))->toBeFalse()->and($disk->exists($figures))->toBeTrue()
        ->and(DB::table('report_exports')->pluck('path', 'target')->all())->toEqualCanonicalizing(['list:tickets.created:value' => null, 'report:agents' => $figures])
        ->and(array_column(json_decode($request->report, true)['classes'], null, 'class')['report_files'])->toEqual(['class' => 'report_files', 'before' => 1, 'after' => 0]);
});

it('FR-15: a list that is being written during an erasure does not become a file with the erased person in it', function (): void {
    $subject = subjectWithEverything($this->tenant, $this->asks);
    $running = function (string $target): string {
        $id = (string) Str::uuid7();
        DB::connection('pgsql_platform')->table('report_exports')->insert(['id' => $id, 'tenant_id' => $this->tenant->identifier(), 'requested_by' => $this->asks->identifier(), 'target' => $target, 'format' => 'csv', 'scope' => '{}', 'state' => 'running', 'reference' => 'R-'.Str::random(6), 'started_at' => now()]);

        return $id;
    };
    $list = $running('list:tickets.created:value');
    $figures = $running('report:agents');
    expect(eraseNow($this->tenant, $this->asks, $this->decides, $subject['customer'])->status)->toBe('completed');

    bindTenant($this->tenant);
    $store = app(App\Domain\Reports\Exports\ExportStore::class);
    $done = static fn (string $id): bool => $store->done($id, $store->find($id)->viewer, 'list.csv', 31, 1, []);
    expect($done($list))->toBeFalse()->and($done($figures))->toBeTrue()
        ->and($store->again($list))->toBeTrue()->and($store->take($list)?->attempts)->toBe(1)
        ->and($done($list))->toBeTrue();   // begun after the erasure: it has nothing of that person
});

it('FR-15: a file that was sent goes with its message, also when only what came before a day is erased; one that was never sent goes from the store too', function (): void {
    $subject = subjectWithEverything($this->tenant, $this->asks);
    $disk = Storage::disk(config()->string('media.disk'));
    $upload = DB::table('message_uploads')->where('conversation_id', $subject['conversation'])->sole();
    // A second one, chosen before the erasure was approved and sent after it: the message is younger than the erasure reaches.
    Queue::fake([App\Jobs\Privacy\RunErasure::class]);
    $requests = app(App\Domain\Privacy\Erasure\ErasureRequests::class);
    $id = $requests->create($this->asks, $subject['customer'], ['source' => 'customer_request', 'scope' => 'conversations', 'notes' => 'asked in writing', 'conversations' => [$subject['conversation']]])['id'];
    $requests->approve($this->decides, $id, null, reviewDigest($id));
    commitFixtures();
    $disk->put($sent = dirname($upload->storage_key).'-sent/0.pdf', 'for the new matter');
    DB::connection('pgsql_platform')->table('message_uploads')->insert(['id' => $later = (string) Str::uuid7(), 'client_key' => 'later', 'storage_key' => $sent, 'used_at' => DB::raw("clock_timestamp() + interval '1 second'")] + (array) $upload);

    expect(runErasure($this->tenant, $id)->status)->toBe('completed')
        ->and($disk->exists($upload->storage_key))->toBeFalse()->and($disk->exists($sent))->toBeTrue()
        ->and(DB::table('message_uploads')->pluck('id')->all())->toBe([$later]);
});

it('FR-15/D-10: the profile is a tombstone, the ticket an empty shell, the chat cannot be written to, and a waiting SMS is not sent', function (): void {
    $subject = subjectWithEverything($this->tenant, $this->asks);
    $number = DB::table('tickets')->where('id', $subject['ticket'])->value('number');
    eraseNow($this->tenant, $this->asks, $this->decides, $subject['customer']);

    $customer = DB::table('customers')->where('id', $subject['customer'])->sole();
    expect($customer->display_name)->toBe('Erased customer')->and($customer->erased_at)->not->toBeNull()->and($customer->phone)->toBeNull()->and($customer->rg_flag)->toBeFalse()
        ->and(DB::table('customers')->where('merged_into_id', $subject['customer'])->whereNotNull('erased_at')->count())->toBe(1);
    $ticket = DB::table('tickets')->where('id', $subject['ticket'])->sole();
    expect($ticket->number)->toBe($number)->and($ticket->status)->toBe('closed')->and($ticket->subject)->toBeNull()->and($ticket->form_data)->toBeNull()
        ->and(json_decode($ticket->escalation, true))->toBe(['path' => 'supervisor_review']);
    expect(DB::table('ticket_list_items')->where('ticket_id', $subject['ticket'])->value('customer_display_name'))->toBe('Erased customer');
    $chat = DB::table('conversations')->where('id', $subject['conversation'])->sole();
    expect($chat->external_chat_id)->toBe('erased:'.$subject['conversation'])->and($chat->state)->toBe('blocked');
    expect(DB::table('sms_messages')->orderBy('state')->pluck('skip_reason', 'state')->all())->toBe(['delivered' => null, 'skipped' => 'no_phone'])
        ->and((float) DB::table('sms_messages')->sum('cost_amount'))->toBe(0.04)
        ->and(DB::table('survey_responses')->value('score'))->toBe(4)
        ->and(DB::table('surveys')->whereNull('expired_at')->count())->toBe(0);
});

it('BR-03/FR-15: the report counts each kind before and after, says what stays and why, names the day the last backup is gone, and every step is an audit entry', function (): void {
    $subject = subjectWithEverything($this->tenant, $this->asks);
    $request = eraseNow($this->tenant, $this->asks, $this->decides, $subject['customer']);

    $report = json_decode($request->report, true);
    $classes = array_column($report['classes'], null, 'class');
    expect($classes['messages'])->toEqual(['class' => 'messages', 'before' => 8, 'after' => 0])   // five, the copy of an old hold, the unread one, and the one that waits for its channel
        ->and($classes['files']['before'])->toBe(1)->and($classes['upload_records']['before'])->toBe(1)->and($classes['identities']['before'])->toBe(2)
        ->and(array_sum(array_column($report['classes'], 'after')))->toBe(0)
        ->and(array_column($report['kept'], 'key'))->toEqualCanonicalizing(['opt_outs', 'audit_entries', 'ticket_shells', 'reports'])
        ->and(array_filter(array_column($report['kept'], 'text'), static fn (string $t): bool => $t === ''))->toBe([])
        ->and($report['backups_expired_by'])->toBe(gmdate('Y-m-d', strtotime($report['completed_at']) + 35 * 86400))
        ->and($report['backup_days'])->toBe(35);
    // Neither the report nor the finished request holds what the run searched by.
    expect(json_encode($request))->not->toContain('7788990011')->not->toContain('900001717')->not->toContain('Zerubabel');
    // The flag's history is counted inside "profile"; no line of its own tells of it (Doc 08 BR-03).
    expect(json_encode($report))->not->toContain('rg_')->not->toContain('gaming');

    $steps = DB::table('audit_log')->where('entity', 'erasure_request')->where('entity_id', $request->id)->orderBy('id')->pluck('action_key')->all();
    expect($steps)->toBe(['erasure.requested', 'erasure.approved', ...array_fill(0, 13, 'erasure.stage_completed'), 'erasure.executed', 'erasure.verified'])
        ->and(DB::table('audit_log')->where('action_key', 'erasure.rg_history_erased')->where('entity_id', $subject['customer'])->count())->toBe(1);
});

it('FR-15: a chat that begins after the approval goes too, and whoever writes when the profile is gone is a new person', function (): void {
    $subject = subjectWithEverything($this->tenant, $this->asks);
    Queue::fake([App\Jobs\Privacy\RunErasure::class]);
    $requests = app(App\Domain\Privacy\Erasure\ErasureRequests::class);
    $id = $requests->create($this->asks, $subject['customer'], ['source' => 'customer_request', 'scope' => 'full', 'notes' => 'asked in writing'])['id'];
    $requests->approve($this->decides, $id, null, reviewDigest($id));
    commitFixtures();
    // Another bot of the company: the identity row was still there when this message came.
    $late = anchoredConversation($this->tenant->identifier(), $subject['customer'], '7788990011', 'second_bot');
    DB::connection('pgsql_platform')->table('messages')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $this->tenant->identifier(), 'conversation_id' => $late, 'direction' => 'in', 'author_type' => 'customer', 'kind' => 'text', 'body' => 'Zerubabel at the other bot', 'created_at' => now()]);

    $done = runErasure($this->tenant, $id);
    expect($done->status)->toBe('completed')->and(DB::table('messages')->count())->toBe(0)
        ->and(DB::table('conversations')->where('id', $late)->value('external_chat_id'))->toBe('erased:'.$late)
        ->and(json_decode($done->report, true)['conversations'])->toBe(2);

    // A message whose job had looked up the profile just before it went.
    $persister = app(App\Domain\Conversations\Inbound\InboundPersister::class);
    $live = (new ReflectionMethod($persister, 'liveProfile'))->invoke($persister, $subject['customer'], 'telegram', new App\Domain\Conversations\Adapters\NormalizedInbound('7788990011', 'ext-1', new App\Domain\Conversations\Adapters\InboundSender('7788990011', 'Zerubabel'), App\Domain\Conversations\Messages\MessageKind::Text, 'hello again', [], null, [], Carbon\CarbonImmutable::now('UTC'), 'dedupe-1'));
    expect($live)->not->toBe($subject['customer'])->and(DB::table('customers')->where('id', $live)->value('erased_at'))->toBeNull();
});

it('FR-16: a ticket that is opened after the approval stops the run until it is finished', function (): void {
    $subject = subjectWithEverything($this->tenant, $this->asks);
    Queue::fake([App\Jobs\Privacy\RunErasure::class]);
    $requests = app(App\Domain\Privacy\Erasure\ErasureRequests::class);
    $id = $requests->create($this->asks, $subject['customer'], ['source' => 'customer_request', 'scope' => 'full', 'notes' => 'asked in writing'])['id'];
    $requests->approve($this->decides, $id, null, reviewDigest($id));
    commitFixtures();
    $ticket = rollupTicket($this->tenant->identifier(), $subject['conversation'], $subject['customer'], 'open');
    expect(runErasure($this->tenant, $id)->status)->toBe('failed')->and(DB::table('erasure_stages')->where('status', 'failed')->value('error_reference'))->toBe('TICKET')
        ->and(DB::table('messages')->count())->toBe(5)
        ->and(fn () => $requests->retry($this->asks, $id))->toThrow(App\Domain\Privacy\Erasure\ErasureRefused::class);
    DB::table('tickets')->where('id', $ticket)->update(['status' => 'closed']);
    $requests->retry($this->asks, $id);
    expect(runErasure($this->tenant, $id)->status)->toBe('completed');
});

it('FR-15/AC-05: what the system itself puts on the bus about a person goes with them: the words of a rating, of an escalation and of a rule', function (): void {
    $customer = enforcedCustomer($this->tenant->identifier(), '2026-06-01 10:00:00+00');
    $conversation = anchoredConversation($this->tenant->identifier(), $customer, '7788990011', 'fixture_bot');
    $ticket = rollupTicket($this->tenant->identifier(), $conversation, $customer, 'open');
    $agent = auditReader(['tickets.view', 'tickets.reply', 'tickets.escalate'], 'Agent Fixture', $this->tenant)[1];
    commitFixtures();
    bindTenant($this->tenant);
    DB::connection('pgsql_platform')->table('surveys')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $this->tenant->identifier(), 'conversation_id' => $conversation, 'customer_id' => $customer, 'resolution_event_id' => (string) Str::uuid7(), 'resolver_type' => 'ai', 'token_hash' => hash('sha256', 'fixture-token'), 'channel' => 'telegram', 'sent_at' => now(), 'expires_at' => now()->addDay()]);
    // Through the doors that a customer, a member of staff and a rule use.
    app(App\Domain\Csat\ResponseIngest::class)->capture('fixture-token', 1, 'I am Zerubabel');
    app(App\Domain\Automation\Suppression\MarketingSuppression::class)->suppress($customer, 'wish of Zerubabel', 'rule', null, null);
    app(App\Domain\Tickets\Escalation\EscalateTicket::class)->escalate(App\Models\Ticket::query()->findOrFail($ticket), $agent, App\Domain\Tickets\Escalation\EscalationPath::supervisorReview(), 'Zerubabel is upset');
    DB::table('tickets')->where('id', $ticket)->update(['status' => 'closed']);
    commitFixtures();
    $bus = fn () => DB::connection('pgsql_platform')->table('outbox')->where('tenant_id', $this->tenant->identifier());
    expect($bus()->where('payload', 'like', '%Zerubabel%')->orderBy('name')->pluck('name')->all())->toBe(['csat.received', 'customer.suppression.set', 'ticket.escalated']);
    $events = $bus()->count();

    eraseNow($this->tenant, $this->asks, $this->decides, $customer);

    expect(array_keys(tracesOf($this->tenant, ['Zerubabel'])))->toBe(['audit_log'])
        // That entry cannot change, so the words are hidden wherever it is shown.
        ->and(auditDoor($this->tenant, $this->asks, 'GET', 'audit/entries?action=ticket.escalated&from='.now()->toDateString())->assertOk()->getContent())->toContain('ticket.escalated')->not->toContain('Zerubabel')
        // The event stays and keeps its shape: the number of a rating is a part of the reports.
        ->and(json_decode((string) $bus()->where('name', 'csat.received')->value('payload'), true))->toMatchArray(['score' => 1, 'comment' => null])
        ->and($bus()->where('name', 'not like', 'erasure.%')->count())->toBeGreaterThanOrEqual($events);
});

it('FR-15: some conversations only: what comes after the approval stays whole, also a new ticket and the draft for it', function (): void {
    $subject = subjectWithEverything($this->tenant, $this->asks);
    Queue::fake([App\Jobs\Privacy\RunErasure::class]);
    $requests = app(App\Domain\Privacy\Erasure\ErasureRequests::class);
    $id = $requests->create($this->asks, $subject['customer'], ['source' => 'customer_request', 'scope' => 'conversations', 'notes' => 'asked in writing', 'conversations' => [$subject['conversation']]])['id'];
    $requests->approve($this->decides, $id, null, reviewDigest($id));
    commitFixtures();
    $db = DB::connection('pgsql_platform');
    $ticket = rollupTicket($this->tenant->identifier(), $subject['conversation'], $subject['customer'], 'open');
    $db->table('tickets')->where('id', $ticket)->update(['subject' => 'A new matter', 'created_at' => DB::raw("clock_timestamp() + interval '1 second'")]);
    $db->table('message_drafts')->where('conversation_id', $subject['conversation'])->update(['body' => 'About the new matter', 'updated_at' => DB::raw("clock_timestamp() + interval '1 second'")]);
    expect(runErasure($this->tenant, $id)->status)->toBe('completed')
        ->and(DB::table('tickets')->where('id', $ticket)->value('subject'))->toBe('A new matter')->and(DB::table('message_drafts')->value('body'))->toBe('About the new matter')
        ->and(DB::table('tickets')->where('id', $subject['ticket'])->value('subject'))->toBeNull();
});

it('EC-03: a hold that is made while a slice is running stops the very next deletion', function (): void {
    $subject = subjectWithEverything($this->tenant, $this->asks);
    $tenant = $this->tenant;
    $by = $this->decides;
    app()->bind(App\Domain\Conversations\Privacy\EraseFiles::class, static fn () => new class($tenant, $by, $subject['conversation']) implements ErasureHook
    {
        public function __construct(private App\Models\Tenant $tenant, private App\Models\User $by, private string $conversation) {}

        public function stage(): string
        {
            return 'files';
        }

        public function count(ErasureScope $scope): array
        {
            return ['files' => 0];
        }

        public function erase(ErasureScope $scope, int $limit): int
        {
            // The same people, one connection further: this is another request of the web at this moment.
            $scope->db->table('audit_holds')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $this->tenant->identifier(), 'scope' => 'object', 'object_type' => 'conversation', 'object_id' => $this->conversation, 'reason' => 'made in the middle', 'created_by' => $this->by->identifier(), 'created_by_label' => 'x']);

            return 0;
        }
    });
    $request = eraseNow($this->tenant, $this->asks, $this->decides, $subject['customer']);
    expect($request->status)->toBe('failed')->and(DB::table('messages')->count())->toBe(5)
        ->and(DB::table('erasure_stages')->where('status', 'failed')->value('error_reference'))->toBe('HOLD');
});

it('FR-15: some conversations only: they are emptied, and the profile, the other chat and what is written later stay', function (): void {
    $subject = subjectWithEverything($this->tenant, $this->asks);
    $second = anchoredConversation($this->tenant->identifier(), $subject['customer'], '7788990011', 'second_bot');
    DB::connection('pgsql_platform')->table('messages')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $this->tenant->identifier(), 'conversation_id' => $second, 'direction' => 'in', 'author_type' => 'customer', 'kind' => 'text', 'body' => 'stays', 'created_at' => '2026-06-11 08:00:00+00']);

    $request = eraseNow($this->tenant, $this->asks, $this->decides, $subject['customer'], ['scope' => 'conversations', 'conversations' => [$subject['conversation']]]);

    expect($request->status)->toBe('completed')
        ->and(DB::table('messages')->pluck('body')->all())->toBe(['stays'])
        ->and(DB::table('customers')->where('id', $subject['customer'])->value('display_name'))->toBe('Zerubabel Fixture')
        ->and(DB::table('customers')->where('id', $subject['customer'])->value('erased_at'))->toBeNull()
        ->and(DB::table('customer_identities')->count())->toBe(2)
        ->and(DB::table('conversations')->where('id', $subject['conversation'])->value('external_chat_id'))->toBe('7788990011')
        ->and(DB::table('tickets')->where('id', $subject['ticket'])->value('subject'))->toBeNull();
});

it('FS-03: a stage that fails keeps what it did, is tried five times, then stops with a reference and never says "completed"; "go on" finishes from there', function (): void {
    $subject = subjectWithEverything($this->tenant, $this->asks);
    $broken = new class implements ErasureHook
    {
        public static bool $down = true;

        public function stage(): string
        {
            return 'messages';
        }

        public function count(ErasureScope $scope): array
        {
            return (new EraseMessages)->count($scope);
        }

        public function erase(ErasureScope $scope, int $limit): int
        {
            return self::$down ? throw new RuntimeException('the store is away') : (new EraseMessages)->erase($scope, $limit);
        }
    };
    app()->instance(EraseMessages::class, $broken);

    $request = eraseNow($this->tenant, $this->asks, $this->decides, $subject['customer']);
    $stages = DB::table('erasure_stages')->where('erasure_request_id', $request->id)->pluck('status', 'stage')->all();
    $failed = DB::table('erasure_stages')->where('stage', 'messages')->sole();
    expect($request->status)->toBe('failed')->and($request->report)->toBeNull()->and($request->completed_at)->toBeNull()
        ->and($stages['files'])->toBe('done')->and($stages['messages'])->toBe('failed')->and($stages['tickets'])->toBe('waiting')
        ->and($failed->attempts)->toBe(5)->and($failed->error_reference)->toStartWith('E-')
        ->and(DB::table('customer_identities')->count())->toBe(0)   // what is erased stays erased
        ->and(DB::table('audit_log')->where('action_key', 'erasure.stage_failed')->count())->toBe(1);

    $broken::$down = false;
    app(App\Domain\Privacy\Erasure\ErasureRequests::class)->retry($this->asks, $request->id);
    $request = runErasure($this->tenant, $request->id);
    expect($request->status)->toBe('completed')->and(DB::table('messages')->count())->toBe(0)
        ->and(DB::table('audit_log')->where('action_key', 'erasure.retried')->count())->toBe(1);
});

it('FS-03: a stage whose rows are still there is not finished, whatever the hook said', function (): void {
    $subject = subjectWithEverything($this->tenant, $this->asks);
    app()->instance(EraseMessages::class, new class implements ErasureHook
    {
        public function stage(): string
        {
            return 'messages';
        }

        public function count(ErasureScope $scope): array
        {
            return ['messages' => 3];
        }

        public function erase(ErasureScope $scope, int $limit): int
        {
            return 0;
        }
    });
    expect(eraseNow($this->tenant, $this->asks, $this->decides, $subject['customer'])->status)->toBe('failed');
});

it('T-05: the work is done in short slices, goes on where the last one ended, and two workers never do it at once', function (): void {
    $subject = subjectWithEverything($this->tenant, $this->asks);
    $rows = [];
    for ($i = 0; $i < 1200; $i++) {
        $rows[] = ['id' => (string) Str::uuid7(), 'tenant_id' => $this->tenant->identifier(), 'conversation_id' => $subject['conversation'], 'direction' => 'in', 'author_type' => 'customer', 'kind' => 'text', 'body' => "word {$i}", 'created_at' => '2026-06-12 08:00:00+00'];
    }
    DB::connection('pgsql_platform')->table('messages')->insert($rows);
    Queue::fake([App\Jobs\Privacy\RunErasure::class]);
    $requests = app(App\Domain\Privacy\Erasure\ErasureRequests::class);
    $id = $requests->create($this->asks, $subject['customer'], ['source' => 'customer_request', 'scope' => 'full', 'notes' => 'asked in writing'])['id'];
    $requests->approve($this->decides, $id, null, reviewDigest($id));
    commitFixtures();

    // Somebody else holds the request: nothing happens, and nothing is said.
    $other = new PDO('pgsql:host='.config('database.connections.pgsql_platform.host').';port='.config('database.connections.pgsql_platform.port').';dbname='.config('database.connections.pgsql_platform.database'), config('database.connections.pgsql_platform.username'), config('database.connections.pgsql_platform.password'));
    $other->query("SELECT pg_advisory_lock(1701994867, hashtext('{$id}'))");
    asPlatformWorker(fn () => expect(app(ErasureRunner::class)->advance($this->tenant->identifier(), $id, 5.0))->toBeNull());
    expect(DB::connection('pgsql_platform')->table('erasure_requests')->where('id', $id)->value('status'))->toBe('approved');
    $other = null;

    // No time at all: one bite each, and still it comes to the end.
    $calls = 0;
    asPlatformWorker(function () use ($id, &$calls): void {
        while (app(ErasureRunner::class)->advance($this->tenant->identifier(), $id, 0.0) !== null) {
            expect(++$calls)->toBeLessThan(100);
        }
    });
    bindTenant($this->tenant);
    expect($calls)->toBeGreaterThan(20)->and(DB::table('erasure_requests')->where('id', $id)->value('status'))->toBe('completed')->and(DB::table('messages')->count())->toBe(0);
});

it('FR-15: the search does not find the person any more, and finds the empty ticket by its number', function (): void {
    dropCustomersSearchIndex();
    $subject = subjectWithEverything($this->tenant, $this->asks);
    indexCustomer($subject['customer']);
    (new App\Jobs\Inbox\IndexSearchDocuments($this->tenant->identifier(), $subject['ticket'], DB::table('messages')->where('kind', 'text')->where('direction', 'in')->value('id')))->handle(app(App\Domain\Inbox\Search\SearchIndex::class));
    expect(app(CustomerSearch::class)->search('Zerubabel', $this->asks)['hits'])->toHaveCount(1);

    $request = eraseNow($this->tenant, $this->asks, $this->decides, $subject['customer']);
    $classes = array_column(json_decode($request->report, true)['classes'], 'before', 'class');
    expect($classes['search_entries'])->toBe(3)
        ->and(app(CustomerSearch::class)->search('Zerubabel', $this->asks)['hits'])->toBe([]);
    $index = app(App\Domain\Inbox\Search\SearchIndex::class);
    expect($index->client()->index($index->messagesIndexName())->search('Zerubabel')->getHits())->toBe([]);
    $ticket = $index->client()->index($index->ticketsIndexName())->getDocument($subject['ticket']);
    expect($ticket['customer_display_name'])->toBe('Erased customer')->and($ticket['subject'])->toBeNull();
});
