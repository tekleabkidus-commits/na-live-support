<?php

declare(strict_types=1);

use App\Domain\Privacy\Erasure\ErasureRequests;
use App\Jobs\Privacy\RunErasure;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require_once __DIR__.'/PrivacySupport.php';

/*
| Doc 17 FR-15, FR-16, SEC-04, EC-04, EC-05, EC-10, AC-05: who may do what, and in which order.
*/

beforeEach(function (): void {
    Storage::fake(config()->string('media.disk'));
    Queue::fake([RunErasure::class]);
    [$this->tenant, $this->asks, $this->decides] = erasureCompany();
    $this->customer = enforcedCustomer($this->tenant->identifier(), '2026-06-01 10:00:00+00');
    $this->ask = fn (array $input = []): string => auditDoor($this->tenant, $this->asks, 'POST', 'privacy/erasures', $input + ['customer_id' => $this->customer, 'source' => 'customer_request', 'scope' => 'full', 'notes' => 'asked in writing'])->assertStatus(201)->json('id');
    $this->reference = fn (string $id): string => (string) DB::table('erasure_requests')->where('id', $id)->value('reference');
    $this->approve = fn (User $by, string $id) => auditDoor($this->tenant, $by, 'POST', "privacy/erasures/{$id}/approve", ['reference' => ($this->reference)($id), 'review' => reviewDigest($id)]);
});

afterEach(function (): void {
    cleanupTenants([$this->tenant->identifier()]);
});

it('SEC-04/AC-05: whoever asked cannot approve or refuse, and the database refuses it too', function (): void {
    $id = ($this->ask)();

    ($this->approve)($this->asks, $id)->assertStatus(409)->assertJsonPath('reason', 'own_request');
    auditDoor($this->tenant, $this->asks, 'POST', "privacy/erasures/{$id}/reject", ['reason' => 'changed my mind'])->assertStatus(409);
    expect(DB::table('erasure_requests')->where('id', $id)->value('status'))->toBe('requested');
    Queue::assertNothingPushed();

    expect(fn () => DB::transaction(fn () => DB::table('erasure_requests')->where('id', $id)->update(['status' => 'approved', 'decided_by' => $this->asks->identifier()])))->toThrow(QueryException::class, 'erasure_requests_two_people')
        ->and(fn () => DB::transaction(fn () => DB::table('erasure_requests')->where('id', $id)->update(['status' => 'approved'])))->toThrow(QueryException::class, 'erasure_requests_decided');

    ($this->approve)($this->decides, $id)->assertStatus(202);
    $row = DB::table('erasure_requests')->where('id', $id)->sole();
    expect($row->status)->toBe('approved')->and($row->decided_by)->toBe($this->decides->identifier())->and($row->decided_by_label)->toBe('Dawit Fixture');
    Queue::assertPushed(RunErasure::class, 1);
});

it('SEC-04: there is no setting for the second person', function (): void {
    $keys = array_keys(require base_path('registries/settings.php'));
    $all = json_encode(require base_path('registries/settings.php'));
    expect($all)->not->toContain('erasure')->and($keys)->not->toBe([]);
    // The company's own "four eyes" switch for permissions has no say here, on or off.
    $id = ($this->ask)();
    ($this->approve)($this->asks, $id)->assertStatus(409);
});

it('FR-15: asking, seeing and deciding need customers.delete; without it the doors are closed', function (): void {
    $id = ($this->ask)();
    [, $reader] = auditReader(['customers.view', 'customers.export', 'audit.view'], 'Reader Fixture', $this->tenant);
    foreach ([['GET', 'privacy/erasures/list'], ['GET', "privacy/erasures/{$id}/state"], ['POST', "privacy/erasures/{$id}/approve"], ['POST', 'privacy/erasures'], ['GET', "privacy/erasures/{$id}/report"], ['GET', "privacy/customers/{$this->customer}"]] as [$method, $path]) {
        auditDoor($this->tenant, $reader, $method, $path)->assertStatus(403);
    }
    // Permission, but another scope: the request is not there (C-10).
    $scoped = customersScopedActor('Own', 'Own customers only');
    $role = DB::table('roles')->where('id', $scoped->role_id);
    $role->update(['permissions' => json_encode(['customers.view', 'customers.delete'])]);
    app(App\Support\Rbac\CapabilityCacheInvalidator::class)->forgetUser($scoped);
    auditDoor($this->tenant, $scoped, 'GET', "privacy/erasures/{$id}/state")->assertStatus(404);
    auditDoor($this->tenant, $scoped, 'POST', "privacy/erasures/{$id}/reject", ['reason' => 'no reason'])->assertStatus(404);
    expect(auditDoor($this->tenant, $scoped, 'GET', 'privacy/erasures/list')->assertOk()->json('items'))->toBe([]);
});

it('FR-15: approving needs the reference typed; one request per customer is open at a time; only the one who asked takes it back', function (): void {
    $id = ($this->ask)();
    auditDoor($this->tenant, $this->decides, 'POST', "privacy/erasures/{$id}/approve", ['reference' => 'ERA-00000000'])->assertStatus(422);
    auditDoor($this->tenant, $this->decides, 'POST', 'privacy/erasures', ['customer_id' => $this->customer, 'source' => 'regulator', 'scope' => 'full', 'notes' => 'asked again'])
        ->assertStatus(409)->assertJsonPath('reason', 'already_open')->assertJsonPath('reference', ($this->reference)($id));

    auditDoor($this->tenant, $this->decides, 'POST', "privacy/erasures/{$id}/cancel", ['reason' => 'not mine to take back'])->assertStatus(409);
    auditDoor($this->tenant, $this->asks, 'POST', "privacy/erasures/{$id}/cancel", ['reason' => 'the customer called it off'])->assertOk();
    ($this->approve)($this->decides, $id)->assertStatus(409)->assertJsonPath('reason', 'wrong_state');

    $second = ($this->ask)();
    auditDoor($this->tenant, $this->decides, 'POST', "privacy/erasures/{$second}/reject", ['reason' => 'nobody asked for it'])->assertOk();
    expect(DB::table('erasure_requests')->orderBy('id')->pluck('status')->all())->toBe(['canceled', 'rejected'])
        ->and(DB::table('audit_log')->where('entity', 'erasure_request')->orderBy('id')->pluck('action_key')->all())->toBe(['erasure.requested', 'erasure.canceled', 'erasure.requested', 'erasure.rejected'])
        ->and(DB::table('audit_log')->where('entity', 'erasure_request')->where('visibility', '<>', 'high')->count())->toBe(0);
});

it('FR-15: the review shows how much would go, what stays and why; the reason can be changed, and the change is an entry', function (): void {
    $subject = subjectWithEverything($this->tenant, $this->asks);
    $this->customer = $subject['customer'];
    $id = ($this->ask)();
    $review = auditDoor($this->tenant, $this->decides, 'GET', "privacy/erasures/{$id}/state")->assertOk()->json('review');
    expect($review['counts'])->toMatchArray(['messages' => 8, 'files' => 1, 'upload_records' => 1, 'notes' => 1, 'drafts' => 1, 'sms' => 2, 'identities' => 2])
        ->and($review['open_tickets'])->toBe([])->and($review['profiles'])->toBe(2)->and($review['needs_merged_scope'])->toBeFalse();
    $kept = array_column($review['kept'], null, 'key');
    expect($kept['opt_outs'])->toMatchArray(['count' => 1, 'kind' => 'legal'])->and($kept['opt_outs']['text'])->not->toBe('');

    auditDoor($this->tenant, $this->decides, 'POST', "privacy/erasures/{$id}/review", ['retained' => ['opt_outs' => 'Kept so that nobody writes to +251900003344 again.', 'unknown' => 'is ignored']])->assertOk();
    $again = array_column(auditDoor($this->tenant, $this->asks, 'GET', "privacy/erasures/{$id}/state")->json('review.kept'), 'text', 'key');
    expect($again['opt_outs'])->toStartWith('Kept so that nobody writes to ')->not->toContain('900003344')
        ->and(DB::table('audit_log')->where('action_key', 'erasure.review_updated')->count())->toBe(1);
});

it('FR-15/SEC-04: what is approved is what the second person had before them; a change since then needs another look', function (): void {
    $old = enforcedCustomer($this->tenant->identifier(), '2026-05-01 10:00:00+00');
    DB::table('customers')->where('id', $old)->update(['merged_into_id' => $this->customer]);
    [$survivor, $this->customer] = [$this->customer, $old];
    $id = ($this->ask)();
    auditDoor($this->tenant, $this->asks, 'POST', "privacy/erasures/{$id}/review", ['merged_scope' => 'record_only'])->assertOk();
    $seen = auditDoor($this->tenant, $this->decides, 'GET', "privacy/erasures/{$id}/state")->json('review.digest');
    // Now the one who asked widens it to the whole person.
    auditDoor($this->tenant, $this->asks, 'POST', "privacy/erasures/{$id}/review", ['merged_scope' => 'whole_family'])->assertOk();
    $body = ['reference' => ($this->reference)($id), 'review' => $seen];
    auditDoor($this->tenant, $this->decides, 'POST', "privacy/erasures/{$id}/approve", $body)->assertStatus(409)->assertJsonPath('reason', 'changed_since');
    auditDoor($this->tenant, $this->decides, 'POST', "privacy/erasures/{$id}/approve", array_diff_key($body, ['review' => 1]))->assertStatus(422);
    expect(DB::table('erasure_requests')->value('status'))->toBe('requested');
    ($this->approve)($this->decides, $id)->assertStatus(202);
    expect(ErasureRequests::stateOf($survivor))->toBe('running');
});

it('EC-04: a customer that others were merged into later is simply the whole person', function (): void {
    $id = ($this->ask)();
    $other = enforcedCustomer($this->tenant->identifier(), '2026-05-01 10:00:00+00');
    DB::table('customers')->where('id', $other)->update(['merged_into_id' => $this->customer]);
    expect(auditDoor($this->tenant, $this->asks, 'GET', "privacy/erasures/{$id}/state")->json('review'))->toMatchArray(['needs_merged_scope' => false, 'profiles' => 2]);
    ($this->approve)($this->decides, $id)->assertStatus(202);
});

it('EC-10: a person who is being erased cannot be merged away or exported under another number', function (): void {
    $old = enforcedCustomer($this->tenant->identifier(), '2026-05-01 10:00:00+00');
    DB::table('customers')->where('id', $old)->update(['merged_into_id' => $this->customer]);
    [$survivor, $this->customer] = [$this->customer, $old];
    $id = ($this->ask)();
    auditDoor($this->tenant, $this->asks, 'POST', "privacy/erasures/{$id}/review", ['merged_scope' => 'whole_family'])->assertOk();
    ($this->approve)($this->decides, $id)->assertStatus(202);
    grantAllPermissions($this->asks);
    $third = enforcedCustomer($this->tenant->identifier(), '2026-05-01 10:00:00+00');
    test()->actingAs($this->asks, 'staff')->postJson("https://localhost/api/staff/customers/{$third}/merge", ['merged_id' => $survivor, 'reason' => 'same person', 'confirm' => 'MERGE', 'fields' => []])->assertStatus(422);
    bindTenant($this->tenant);
    expect(DB::table('customers')->where('id', $survivor)->value('merged_into_id'))->toBeNull()
        ->and(fn () => app(App\Domain\Customers\Merge\MergePlan::class)->build($third, $survivor))->toThrow(InvalidArgumentException::class, 'being erased');
    auditDoor($this->tenant, $this->asks, 'POST', 'privacy/exports', ['customer_id' => $survivor])->assertStatus(409)->assertJsonPath('reason', 'export_running');
});

it('FR-16: open tickets come first', function (): void {
    $chat = anchoredConversation($this->tenant->identifier(), $this->customer, '900100200');
    $ticket = rollupTicket($this->tenant->identifier(), $chat, $this->customer, 'open');
    $id = ($this->ask)();
    ($this->approve)($this->decides, $id)->assertStatus(409)->assertJsonPath('reason', 'open_tickets');
    expect(auditDoor($this->tenant, $this->asks, 'GET', "privacy/erasures/{$id}/state")->json('review.open_tickets.0.id'))->toBe($ticket);
    DB::table('tickets')->where('id', $ticket)->update(['status' => 'closed']);
    ($this->approve)($this->decides, $id)->assertStatus(202);
});

it('EC-05/FR-16: a hold on one ticket needs a written decision that names both duties; one on the customer stops everything', function (): void {
    $chat = anchoredConversation($this->tenant->identifier(), $this->customer, '900100200');
    $ticket = rollupTicket($this->tenant->identifier(), $chat, $this->customer, 'closed');
    $id = ($this->ask)();
    $hold = fn (string $type, string $object): string => app(App\Domain\Audit\Holds\HoldService::class)->create($this->decides, ['scope' => 'object', 'object_type' => $type, 'object_id' => $object], 'a court case about a payment');
    $hold('ticket', $ticket);

    ($this->approve)($this->decides, $id)->assertStatus(409)->assertJsonPath('reason', 'hold_undecided');
    $shown = auditDoor($this->tenant, $this->asks, 'GET', "privacy/erasures/{$id}/state")->json('review');
    expect($shown['undecided'])->toBe(1)->and($shown['holds'][0])->toMatchArray(['whole' => false, 'reason' => 'a court case about a payment', 'conversations' => 1]);

    auditDoor($this->tenant, $this->decides, 'POST', "privacy/erasures/{$id}/review", ['hold_decision' => 'keep_held'])->assertStatus(422); // not without a reason
    auditDoor($this->tenant, $this->decides, 'POST', "privacy/erasures/{$id}/review", ['hold_decision' => 'keep_held', 'hold_note' => 'The court needs the payment chat; the rest goes, as the law on privacy asks.'])->assertOk();
    $state = auditDoor($this->tenant, $this->asks, 'GET', "privacy/erasures/{$id}/state")->json();
    expect($state['review']['undecided'])->toBe(0)->and($state['hold_decision'])->toMatchArray(['decision' => 'keep_held', 'by_label' => 'Dawit Fixture'])
        ->and($state['hold_decision']['holds'][0]['reason'])->toBe('a court case about a payment')
        ->and(array_column($state['review']['kept'], 'count', 'key')['held_records'])->toBe(1);

    // A second hold after the decision asks for a new one.
    $hold('customer', $this->customer);
    ($this->approve)($this->decides, $id)->assertStatus(409)->assertJsonPath('reason', 'hold_whole');
    auditDoor($this->tenant, $this->decides, 'POST', "privacy/erasures/{$id}/review", ['hold_decision' => 'keep_held', 'hold_note' => 'cannot be decided like this'])->assertStatus(409)->assertJsonPath('reason', 'hold_whole');
});

it('EC-04: a profile that was merged away: a person says whether the whole person is meant, and both answers do what they say', function (): void {
    $old = enforcedCustomer($this->tenant->identifier(), '2026-05-01 10:00:00+00');
    DB::table('customers')->where('id', $old)->update(['merged_into_id' => $this->customer, 'phone' => '+251900003939']);
    $survivor = $this->customer;
    $this->customer = $old;
    $id = ($this->ask)();
    ($this->approve)($this->decides, $id)->assertStatus(409)->assertJsonPath('reason', 'merged_scope_missing');

    foreach (['whole_family' => 2, 'record_only' => 1] as $choice => $profiles) {
        auditDoor($this->tenant, $this->asks, 'POST', "privacy/erasures/{$id}/review", ['merged_scope' => $choice])->assertOk();
        expect(auditDoor($this->tenant, $this->asks, 'GET', "privacy/erasures/{$id}/state")->json('review'))->toMatchArray(['profiles' => $profiles, 'family' => 2, 'can_choose_merged' => true, 'needs_merged_scope' => false]);
    }
    ($this->approve)($this->decides, $id)->assertStatus(202);
    $done = runErasure($this->tenant, $id);
    expect($done->status)->toBe('completed')
        ->and(DB::table('customers')->whereNotNull('erased_at')->pluck('id')->all())->toBe([$old])
        ->and(DB::table('customers')->where('id', $survivor)->value('display_name'))->toStartWith('Fixture ');
    // The document does not say more than was done.
    $report = json_decode($done->report, true);
    expect($report['merged_scope'])->toBe('record_only')->and(array_column($report['kept'], 'count', 'key'))->toMatchArray(['other_profiles' => 1])
        ->and(auditDoor($this->tenant, $this->asks, 'GET', "privacy/erasures/{$id}/report?format=html")->getContent())->toContain('Only what was left in an old profile')->not->toContain('The whole customer');
});

it('EC-05: with a hold decided, the held chat stays whole and everything else goes; when the hold is over, a new request takes the rest', function (): void {
    $subject = subjectWithEverything($this->tenant, $this->asks);
    $this->customer = $subject['customer'];
    $held = anchoredConversation($this->tenant->identifier(), $subject['customer'], '7788990011', 'second_bot');
    DB::connection('pgsql_platform')->table('messages')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $this->tenant->identifier(), 'conversation_id' => $held, 'direction' => 'in', 'author_type' => 'customer', 'kind' => 'text', 'body' => 'evidence', 'created_at' => '2026-06-11 08:00:00+00']);
    $holds = app(App\Domain\Audit\Holds\HoldService::class);
    $hold = $holds->create($this->decides, ['scope' => 'object', 'object_type' => 'conversation', 'object_id' => $held], 'a court case about a payment');
    // The rows of the held chat that carry the customer's number too: evidence as well (EC-05).
    $row = ['tenant_id' => $this->tenant->identifier(), 'conversation_id' => $held, 'customer_id' => $subject['customer']];
    $db = DB::connection('pgsql_platform');
    $db->table('sms_messages')->insert($row + ['id' => (string) Str::uuid7(), 'state' => 'delivered', 'event' => 'ticket_created', 'language' => 'en', 'phone' => '+251900001717', 'rendered_body' => 'evidence sms', 'guard_log' => '[]', 'attempts' => '[]', 'raw_dlrs' => '[]', 'lane' => 'sms-transactional']);
    $db->table('ai_decisions')->insert($row + ['id' => (string) Str::uuid7(), 'surface' => 'chatbot', 'task' => 'chatbot_turn', 'provider' => 'fake', 'model' => 'fake', 'layer_hashes' => '{}', 'tokens_in' => 1, 'tokens_out' => 1, 'latency_ms' => 1, 'request_payload' => json_encode(['text' => 'evidence ai'])]);
    $db->table('surveys')->insert($row + ['id' => $survey = (string) Str::uuid7(), 'resolution_event_id' => (string) Str::uuid7(), 'resolver_type' => 'human', 'token_hash' => Str::random(40), 'channel' => 'telegram', 'sent_at' => now(), 'expires_at' => now()]);
    $db->table('survey_responses')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $this->tenant->identifier(), 'survey_id' => $survey, 'score' => 1, 'comment' => 'evidence survey', 'responded_at' => now()]);
    foreach (['outbox' => ['event_id' => (string) Str::uuid7()], 'events' => []] as $bus => $more) {
        $db->table($bus)->insert($more + ['id' => (string) Str::uuid7(), 'tenant_id' => $this->tenant->identifier(), 'name' => 'csat.received', 'schema_version' => 1, 'payload' => json_encode(['survey_id' => $survey, 'ticket_id' => null, 'customer_id' => $subject['customer'], 'score' => 1, 'comment' => 'evidence event']), 'occurred_at' => now()]);
    }
    $db->table('message_dead_letters')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $this->tenant->identifier(), 'channel' => 'telegram', 'channel_ref_id' => 'second_bot', 'payload' => json_encode(['chat' => ['id' => 7788990011], 'text' => 'evidence raw']), 'error_class' => 'X', 'error_message' => 'x', 'attempts' => 1, 'status' => 'parked']);
    $evidence = fn (): array => [DB::table('sms_messages')->where('rendered_body', 'evidence sms')->count(), DB::table('ai_decisions')->whereNotNull('request_payload')->count(), DB::table('survey_responses')->whereNotNull('comment')->count(), DB::table('message_dead_letters')->count(),
        $db->table('outbox')->where('tenant_id', $this->tenant->identifier())->where('payload', 'like', '%evidence event%')->count(), $db->table('events')->where('tenant_id', $this->tenant->identifier())->where('payload', 'like', '%evidence event%')->count()];
    $id = ($this->ask)();
    auditDoor($this->tenant, $this->decides, 'POST', "privacy/erasures/{$id}/review", ['hold_decision' => 'keep_held', 'hold_note' => 'The court needs this chat; the rest goes.'])->assertOk();
    ($this->approve)($this->decides, $id)->assertStatus(202);
    $done = runErasure($this->tenant, $id);

    expect($done->status)->toBe('completed')->and(DB::table('messages')->pluck('body')->all())->toBe(['evidence'])
        // The person's next message must not land in the held chat, and the address is not lost.
        ->and(DB::table('conversations')->where('id', $held)->value('external_chat_id'))->toBe('erased:'.$held)
        ->and(json_decode($done->hold_decision, true)['addresses'][0]['external_chat_id'])->toBe('7788990011')
        ->and(json_encode(auditDoor($this->tenant, $this->asks, 'GET', "privacy/erasures/{$id}/state")->json()))->not->toContain('7788990011')
        ->and(json_decode($done->report, true)['hold'])->toMatchArray(['decided' => true, 'holds' => 1])
        ->and(array_column(json_decode($done->report, true)['kept'], 'count', 'key'))->toMatchArray(['held_records' => 1, 'held_addresses' => 1])
        ->and($evidence())->toBe([1, 1, 1, 1, 1, 1]);

    $rest = fn (): ?array => auditDoor($this->tenant, $this->asks, 'GET', "privacy/erasures/{$id}/state")->json('rest');
    expect($rest())->toBe(['conversations' => 1, 'held' => 1]);
    $holds->release($this->decides, $hold, 'the case is over');
    expect($rest())->toBe(['conversations' => 1, 'held' => 0]); // the page of the finished request offers the rest
    $second = ($this->ask)();
    expect($rest())->toBeNull();
    ($this->approve)($this->decides, $second)->assertStatus(202);
    expect(runErasure($this->tenant, $second)->status)->toBe('completed')->and(DB::table('messages')->count())->toBe(0)->and($evidence())->toBe([0, 0, 0, 0, 0, 0])->and($rest())->toBeNull()
        ->and(DB::table('erasure_requests')->pluck('hold_decision')->implode(''))->not->toContain('7788990011');
});

it('EC-03/EC-05: a hold made after the approval stops the run before it touches anything more; after a decision it goes on', function (): void {
    $subject = subjectWithEverything($this->tenant, $this->asks);
    $this->customer = $subject['customer'];
    $id = ($this->ask)();
    ($this->approve)($this->decides, $id)->assertStatus(202);
    app(App\Domain\Audit\Holds\HoldService::class)->create($this->decides, ['scope' => 'object', 'object_type' => 'conversation', 'object_id' => $subject['conversation']], 'made a second later');

    $row = runErasure($this->tenant, $id);
    expect($row->status)->toBe('failed')->and(DB::table('messages')->count())->toBe(5)->and(DB::table('customer_identities')->count())->toBe(2)
        ->and(DB::table('erasure_stages')->where('status', 'failed')->value('error_reference'))->toBe('HOLD');
    auditDoor($this->tenant, $this->asks, 'POST', "privacy/erasures/{$id}/retry")->assertStatus(409)->assertJsonPath('reason', 'hold_undecided');
    auditDoor($this->tenant, $this->asks, 'POST', "privacy/erasures/{$id}/review", ['hold_decision' => 'keep_held', 'hold_note' => 'Keep the chat, erase the profile.'])->assertOk();
    auditDoor($this->tenant, $this->asks, 'POST', "privacy/erasures/{$id}/retry")->assertStatus(202);
    $done = runErasure($this->tenant, $id);
    expect($done->status)->toBe('completed')->and(DB::table('messages')->count())->toBe(5)->and(DB::table('customer_identities')->count())->toBe(0)
        // The report tells of what was kept in the end, not of what the reviewers saw at first.
        ->and(array_column(json_decode($done->report, true)['kept'], 'count', 'key'))->toMatchArray(['held_records' => 1])->and(json_decode($done->report, true)['conversations'])->toBe(0);
});

it('EC-10/FR-15: once approved, nothing is written into the profile and no package is made; the report is the last document', function (): void {
    $id = ($this->ask)();
    $write = fn (string $method, string $path, array $body = []) => tap(test()->actingAs($this->asks, 'staff')->json($method, "https://localhost/api/staff/customers/{$this->customer}/{$path}", $body), fn () => bindTenant($this->tenant));
    grantAllPermissions($this->asks);
    $write('POST', 'notes', ['body' => 'still allowed'])->assertSuccessful();

    ($this->approve)($this->decides, $id)->assertStatus(202);
    foreach ([['POST', 'notes', ['body' => 'too late']], ['PATCH', 'profile', ['display_name' => 'Back again']], ['POST', 'export', []], ['POST', 'block', ['reason' => 'too late']]] as [$method, $path, $body]) {
        $write($method, $path, $body)->assertStatus(409)->assertJsonPath('code', 'customer_erased')->assertJsonPath('reason', 'running');
    }
    auditDoor($this->tenant, $this->asks, 'POST', 'privacy/exports', ['customer_id' => $this->customer])->assertStatus(409)->assertJsonPath('reason', 'export_running');

    expect(runErasure($this->tenant, $id)->status)->toBe('completed');
    $write('POST', 'notes', ['body' => 'too late'])->assertStatus(409)->assertJsonPath('reason', 'erased');
    expect(test()->actingAs($this->asks, 'staff')->getJson('https://localhost/api/staff/customers/directory')->json('total'))->toBe(0);
    bindTenant($this->tenant);
});

it('FR-15: the report is handed out as PDF, page and JSON, names nobody of the staff, shows the seals, and each download is an entry', function (): void {
    DB::table('tenants')->where('id', $this->tenant->identifier())->update(['default_language_code' => 'am']);
    $id = ($this->ask)();
    auditDoor($this->tenant, $this->asks, 'GET', "privacy/erasures/{$id}/report")->assertStatus(404);
    ($this->approve)($this->decides, $id)->assertStatus(202);
    runErasure($this->tenant, $id);

    $html = auditDoor($this->tenant, $this->asks, 'GET', "privacy/erasures/{$id}/report?format=html")->assertOk()->getContent();
    expect($html)->toContain('<html lang="am">')->toContain('<div lang="en">')->toContain('Backups')->toContain(($this->reference)($id))
        ->not->toContain('Hana Fixture')->not->toContain('Dawit Fixture')->toContain('<th scope="col">')
        ->and(auditDoor($this->tenant, $this->asks, 'GET', "privacy/erasures/{$id}/report?format=html&annex=0")->getContent())->not->toContain('<div lang="en">')
        ->and(auditDoor($this->tenant, $this->asks, 'GET', "privacy/erasures/{$id}/report")->assertHeader('Content-Type', 'application/pdf')->getContent())->toStartWith('%PDF-');
    $json = auditDoor($this->tenant, $this->asks, 'GET', "privacy/erasures/{$id}/report?format=json")->json();
    expect(array_unique(array_column($json['entries'], 'seal')))->toBe(['pending'])->and(count($json['entries']))->toBeGreaterThan(12)
        ->and(DB::table('audit_log')->where('action_key', 'erasure.report_downloaded')->count())->toBe(4);
});

it('FS-03: an approved erasure whose worker was lost is handed on after ten minutes; one that nobody approved never is', function (): void {
    $id = ($this->ask)();
    ($this->approve)($this->decides, $id)->assertStatus(202);
    $other = enforcedCustomer($this->tenant->identifier(), '2026-06-01 10:00:00+00');
    $waiting = app(ErasureRequests::class)->create($this->asks, $other, ['source' => 'regulator', 'scope' => 'full', 'notes' => 'asked in writing'])['id'];
    commitFixtures();
    Queue::fake([RunErasure::class]);
    expect(runScheduledCommand('erasures:resume'))->toBe(0);
    Queue::assertNothingPushed();
    DB::connection('pgsql_platform')->table('erasure_requests')->whereIn('id', [$id, $waiting])->update(['progress_at' => DB::raw("now() - interval '11 minutes'")]);
    runScheduledCommand('erasures:resume');
    Queue::assertPushed(RunErasure::class, fn (RunErasure $job): bool => $job->requestId === $id);
    Queue::assertPushed(RunErasure::class, 1);
});

it('FS-03: an erasure that stopped half way shows up where the owner looks, until somebody goes on with it', function (): void {
    $check = fn (): string => asPlatformWorker(fn (): string => (string) (collect(app(App\Support\Operations\AuditChecks::class)->all())->firstWhere('name', 'erasures')->probe)());
    expect($check())->toBe('none stands still');
    $id = ($this->ask)();
    ($this->approve)($this->decides, $id)->assertStatus(202);
    commitFixtures();
    DB::connection('pgsql_platform')->table('erasure_requests')->where('id', $id)->update(['status' => 'failed']);
    expect($check)->toThrow(App\Support\Operations\Finding::class, '1 approved erasure(s)');
});

it('FS-03: while the search server is away, a request can be read and decided, and the erasure does not finish before it answers', function (): void {
    $subject = subjectWithEverything($this->tenant, $this->asks);
    $this->customer = $subject['customer'];
    $id = ($this->ask)();
    $key = config('services.meilisearch.key');
    config(['services.meilisearch.key' => 'a-key-that-it-refuses']);

    $state = auditDoor($this->tenant, $this->decides, 'GET', "privacy/erasures/{$id}/state")->assertOk();
    expect($state->json('review.counts'))->toMatchArray(['search_entries' => null, 'packages' => 0])->and($state->json('review.counts.messages'))->toBeGreaterThan(0);
    ($this->approve)($this->decides, $id)->assertStatus(202);
    $stopped = runErasure($this->tenant, $id);
    expect($stopped->status)->toBe('failed')->and($stopped->report)->toBeNull()
        ->and(DB::table('erasure_stages')->where('status', 'failed')->value('stage'))->toBe('copies');
    // The page where the owner looks for the reason opens too.
    auditDoor($this->tenant, $this->decides, 'GET', "privacy/erasures/{$id}/state")->assertOk()->assertJsonPath('status', 'failed')->assertJsonPath('review.counts.search_entries', null);

    config(['services.meilisearch.key' => $key]);
    auditDoor($this->tenant, $this->decides, 'POST', "privacy/erasures/{$id}/retry")->assertStatus(202);
    expect(runErasure($this->tenant, $id)->status)->toBe('completed');
});

it('FR-15: the profile and the panel of an erased customer say so and offer nothing to write', function (): void {
    commitFixtures();
    $customer = enforcedCustomer($this->tenant->identifier(), '2026-06-01 10:00:00+00');
    $request = eraseNow($this->tenant, $this->asks, $this->decides, $customer);
    $page = test()->actingAs($this->asks, 'staff')->get("https://localhost/customers/{$customer}")->assertOk()->viewData('page')['props'];
    bindTenant($this->tenant);
    expect($page['can'])->toBe([])->and($page['erasure'])->toMatchArray(['reference' => $request->reference, 'status' => 'completed', 'href' => '/admin/privacy/erasures/'.$request->id]);
    expect(test()->actingAs($this->asks, 'staff')->getJson("https://localhost/api/staff/customers/{$customer}/panel")->assertOk()->json('can'))->toBe([]);
});
