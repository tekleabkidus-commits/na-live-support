<?php

declare(strict_types=1);

use App\Domain\Inbox\ReadModels\ListProjector;
use App\Domain\Tickets\Spam\SpamTicket;
use App\Models\Role;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * Doc 01 AC-01 / SEC-06 / C-10 on real staff doors: a signed-in person of company A, with scope All and the needed
 * permissions, sends an id of company B. The answer is the same as for an id that does not exist, and company B never
 * changes: 404 at a door for one row; in a bulk request the id is left out and counted as skipped, and 422 when no other
 * id is left (Doc 07 FR-25). The same person on company A's own row succeeds, so the 404 is not a missing route, a missing
 * permission or a refused body.
 *
 * This proves the OUTCOME with both layers of N-01 on (Eloquent scope and row-level security), not each layer alone.
 */

/** One company with an open ticket, its conversation, its customer and one message. @return array<string, string> */
function crossTenantCompany(): array
{
    [$tenant, $conversation, $ticket] = ticketFixture('open');
    activateTenant($tenant);
    reopenCustomerMessage($tenant->identifier(), $conversation->identifier());
    app(ListProjector::class)->recomputeTicket($ticket->identifier());

    return [
        'tenant' => $tenant->identifier(),
        'ticket' => $ticket->identifier(),
        'conversation' => $conversation->identifier(),
        'customer' => (string) $ticket->customer_id,
    ];
}

/** Company B first, then company A with the acting person. @return array{0: array<string, string>, 1: array<string, string>, 2: User} */
function crossTenantScene(): array
{
    config(['app.debug' => false]); // the answers as they are live, without a stack trace
    $b = crossTenantCompany();
    $a = crossTenantCompany();
    registerFakeChannel();

    $actor = ticketActor([
        'tickets.view', 'conversations.view', 'views.manage', 'tickets.assign', 'tickets.assign_self', 'tickets.reply',
        'tickets.close', 'customers.view', 'customers.edit',
    ], 'Fixture Cross Tenant Role');

    return [$a, $b, $actor];
}

/** What the tests compare before and after, read as that company. @return array<string, mixed> */
function crossTenantState(array $company): array
{
    return asTenant($company['tenant'], static fn (): array => [
        'ticket' => DB::table('tickets')->where('id', $company['ticket'])->sole(),
        'conversation' => DB::table('conversations')->where('id', $company['conversation'])->sole(),
        'customer' => DB::table('customers')->where('id', $company['customer'])->sole(),
        'messages' => DB::table('messages')->count(),
        'outbox' => DB::table('outbox')->count(),
        'audit' => DB::table('audit_log')->count(),
        'list' => DB::table('ticket_list_items')->orderBy('ticket_id')->get()->all(),
        'bulk' => DB::table('ticket_bulk_jobs')->count(),
    ]);
}

/** The answer without its trace id (C-04 gives every answer its own); the id the caller sent reads "{id}". @return array<string, mixed> */
function crossTenantBody(TestResponse $response, string $sent): array
{
    /** @var array<string, mixed> $body */
    $body = json_decode(str_replace($sent, '{id}', (string) $response->getContent()), true, 16, JSON_THROW_ON_ERROR);
    unset($body['trace_id']);

    return $body;
}

it('answers an id of another company like an id that does not exist, and changes nothing there', function (string $method, string $path, string $kind, array $body): void {
    [$a, $b, $actor] = crossTenantScene();
    if (array_key_exists('assignee_id', $body)) {
        $body['assignee_id'] = $actor->identifier();
    }
    $send = fn (string $id): TestResponse => $this->actingAs($actor, 'staff')
        ->json($method, 'https://localhost'.str_replace('{id}', $id, $path), $body);
    $before = [crossTenantState($a), crossTenantState($b)];

    $unknown = (string) Str::uuid7();
    $missing = $send($unknown);
    $logs = &capturedLogsRef();
    $foreign = $send($b[$kind]);
    $probes = array_filter($logs, static fn (array $log): bool => ($log['context']['metric'] ?? null) === 'security.cross_tenant_probe');

    $foreign->assertNotFound();
    $missing->assertNotFound();
    expect(crossTenantBody($foreign, $b[$kind]))->toBe(crossTenantBody($missing, $unknown))
        ->and([crossTenantState($a), crossTenantState($b)])->toEqual($before)
        ->and($probes)->toHaveCount(1);

    $send($a[$kind])->assertSuccessful();
})->with([
    'ticket timeline' => ['GET', '/inbox/t/{id}/timeline', 'ticket', []],
    'ticket claim' => ['POST', '/inbox/t/{id}/claim', 'ticket', []],
    'ticket assign' => ['POST', '/inbox/t/{id}/assign', 'ticket', ['assignee_id' => '']],
    'conversation thread' => ['GET', '/inbox/thread/{id}', 'conversation', []],
    'reply' => ['POST', '/inbox/thread/{id}/reply', 'conversation', ['body' => '[FIXTURE] hello']],
    'customer panel' => ['GET', '/api/staff/customers/{id}/panel', 'customer', []],
    'customer profile' => ['PATCH', '/api/staff/customers/{id}/profile', 'customer', ['display_name' => 'Fixture Changed']],
]);

it('leaves a ticket of another company out of a bulk request, like one that does not exist, and does the rest', function (): void {
    [$a, $b, $actor] = crossTenantScene();
    $before = crossTenantState($b);
    $send = fn (string $id): TestResponse => $this->actingAs($actor, 'staff')
        ->postJson('https://localhost/inbox/bulk', ['action' => 'close', 'ticket_ids' => [$a['ticket'], $id]]);

    $unknown = (string) Str::uuid7();
    $answers = [$send($unknown), $send($b['ticket'])];

    // Company A's own ticket is worked on, so only company B is compared before and after.
    foreach ([$unknown, $b['ticket']] as $n => $sent) {
        $answers[$n]->assertCreated();
        $jobs = $answers[$n]->json('bulk_job_ids');
        $inJob = asTenant($a['tenant'], static fn (): array => DB::table('ticket_bulk_job_items')->whereIn('bulk_job_id', $jobs)->pluck('ticket_id')->all());
        expect($jobs)->toHaveCount(1)
            ->and($inJob)->toBe([$a['ticket']])
            // The job's own number differs in every answer; everything else is the same.
            ->and(array_diff_key(crossTenantBody($answers[$n], $sent), ['bulk_job_ids' => true]))->toBe(['resolved' => 1, 'skipped' => 1]);
    }
    expect(crossTenantState($b))->toEqual($before);
});

it('refuses a bulk request with only a ticket of another company, like one that does not exist', function (): void {
    [$a, $b, $actor] = crossTenantScene();
    $before = [crossTenantState($a), crossTenantState($b)];
    $send = fn (string $id): TestResponse => $this->actingAs($actor, 'staff')
        ->postJson('https://localhost/inbox/bulk', ['action' => 'close', 'ticket_ids' => [$id]]);

    $unknown = (string) Str::uuid7();
    $missing = $send($unknown);
    $foreign = $send($b['ticket']);

    $foreign->assertUnprocessable();
    $missing->assertUnprocessable();
    expect(crossTenantBody($foreign, $b['ticket']))->toBe(crossTenantBody($missing, $unknown))
        ->and([crossTenantState($a), crossTenantState($b)])->toEqual($before);

    $send($a['ticket'])->assertCreated();
});

/**
 * One company with a row on which each door below really does its work, so the own request is a real control.
 *
 * @return array<string, string>
 */
function crossTenantReadyCompany(): array
{
    $company = crossTenantCompany();
    $actor = grantAllPermissions(ticketActor([]));
    $add = function (string $table, array $values) use ($company): string {
        $id = (string) Str::uuid7();
        DB::table($table)->insert(['id' => $id, 'tenant_id' => $company['tenant']] + $values);

        return $id;
    };
    $ticket = fn (string $label, string $status): Ticket => machineClosedTicket(anotherConversation($company['tenant'], $label, $company['customer']), $status);

    $closed = $ticket('closed', 'closed');
    $second = $ticket('second', 'open');
    $spam = $ticket('spam', 'open');
    app(SpamTicket::class)->mark($spam, $actor, 'Fixture reason, long enough');
    foreach ([$closed, $second, $spam] as $one) {
        app(ListProjector::class)->recomputeTicket($one->identifier());
    }
    $person = User::factory()->create(['name' => 'Fixture Person']);
    $person->forceFill(['two_factor_secret' => encrypt('fixture'), 'two_factor_confirmed_at' => '2026-09-01 10:00:00+00'])->save();
    $category = $add('kb_categories', ['name' => json_encode(['en' => 'Fixture']), 'slug' => 'fixture', 'depth' => 1]);
    $article = $add('kb_articles', ['category_id' => $category, 'audience' => 'public', 'source_language' => 'en', 'created_by' => $actor->identifier()]);
    $telegram = anotherConversation($company['tenant'], 'telegram', $company['customer'])->identifier();
    DB::table('conversations')->where('id', $telegram)->update(['channel' => 'telegram', 'reply_window_state' => 'open', 'reply_window_expires_at' => DB::raw("clock_timestamp() + interval '1 hour'")]);

    return $company + [
        'closed ticket' => $closed->identifier(),
        'second ticket' => $second->identifier(),
        'spam ticket' => $spam->identifier(),
        'person' => $person->identifier(),
        'other role' => (string) Role::query()->create(['name' => 'Fixture Other', 'color' => 'role-agent', 'permissions' => ['tickets.view'], 'scopes' => ['tickets' => 'All']])->getKey(),
        'empty category' => $add('kb_categories', ['name' => json_encode(['en' => 'Fixture']), 'slug' => 'fixture-empty', 'depth' => 1]),
        'variant in review' => $add('kb_article_variants', ['article_id' => $article, 'language' => 'en', 'title' => 'Fixture', 'slug' => 'fixture', 'status' => 'in_review', 'working_copy' => json_encode(['blocks' => [['id' => 'b1', 'type' => 'paragraph', 'text' => '[FIXTURE] text']]])]),
        'telegram conversation' => $telegram,
    ];
}

it('does the same at doors that work only on a row in a certain state', function (string $method, string $path, string $kind, array $body, array $same): void {
    config(['app.debug' => false]);
    Queue::fake(); // an AI door answers when the work is handed over (Doc 10 FR-06)
    $b = crossTenantReadyCompany();
    $a = crossTenantReadyCompany();
    $actor = grantAllPermissions(ticketActor([]));
    // "{id}" is the id that is asked about, "{name of a row}" is that row of the acting person's company.
    $fill = fn (string $text, string $id): string => str_replace(['{id}', ...array_map(static fn (string $k): string => '{'.$k.'}', array_keys($a))], [$id, ...array_values($a)], $text);
    $send = function (string $id) use ($method, $path, $body, $actor, $fill, $a): TestResponse {
        $answer = $this->actingAs($actor, 'staff')->json($method, 'https://localhost'.$fill($path, $id), json_decode($fill(json_encode($body, JSON_THROW_ON_ERROR), $id), true));
        bindTenant($a['tenant']);

        return $answer;
    };
    $state = static fn (array $company): array => crossTenantState($company) + asTenant($company['tenant'], static fn (): array => array_map(
        static fn (string $table): array => DB::table($table)->orderBy('id')->get()->all(),
        ['tickets', 'conversations', 'users', 'roles', 'kb_categories', 'kb_article_variants'],
    ));
    $before = [$state($a), $state($b)];

    $unknown = (string) Str::uuid7();
    $missing = $send($unknown);
    $foreign = $send($b[$kind]);

    expect([$foreign->getStatusCode(), $missing->getStatusCode()])->toBe($same)
        ->and(crossTenantBody($foreign, $b[$kind]))->toBe(crossTenantBody($missing, $unknown))
        ->and([$state($a), $state($b)])->toEqual($before);

    $send($a[$kind])->assertSuccessful();
    expect($state($b))->toEqual($before[1]);
})->with([
    'reset of the second step' => ['DELETE', '/api/staff/admin/users/{id}/two-factor', 'person', ['confirm_name' => 'Fixture Person'], [404, 404]],
    'another role' => ['PUT', '/api/staff/admin/users/{person}/role', 'other role', ['role_id' => '{id}'], [404, 404]],
    'draft of a reply' => ['PATCH', '/inbox/thread/{id}/draft', 'conversation', ['body' => '[FIXTURE] draft'], [404, 404]],
    'reopen' => ['POST', '/inbox/t/{id}/reopen', 'closed ticket', ['reason' => 'Fixture reason, long enough'], [404, 404]],
    'not spam' => ['POST', '/inbox/t/{id}/unspam', 'spam ticket', ['reason' => 'Fixture reason, long enough'], [404, 404]],
    'merge from' => ['POST', '/inbox/merge', 'second ticket', ['target_id' => '{ticket}', 'source_ids' => ['{id}']], [404, 404]],
    'merge into' => ['POST', '/inbox/merge', 'second ticket', ['target_id' => '{id}', 'source_ids' => ['{ticket}']], [404, 404]],
    'delete a category' => ['DELETE', '/admin/kb/categories/{id}', 'empty category', [], [422, 422]],
    'ask for changes' => ['POST', '/admin/kb/variants/{id}/request-changes', 'variant in review', ['comment' => 'Fixture comment'], [404, 404]],
    'simpler text' => ['POST', '/admin/kb/variants/{id}/ai/simplify', 'variant in review', [], [422, 422]],
    'question forms' => ['POST', '/admin/kb/variants/{id}/ai/faq', 'variant in review', [], [422, 422]],
    'end of the reply window' => ['POST', '/admin/telegram/tools/simulate-window-expiry', 'telegram conversation', ['conversation_id' => '{id}'], [422, 422]],
]);
