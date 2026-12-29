<?php

declare(strict_types=1);

use App\Domain\Customers\Search\CustomerSearch;
use App\Domain\Inbox\ReadModels\ListProjector;
use App\Domain\Inbox\ReadModels\ViewZsets;
use App\Domain\Inbox\Realtime\ViewHash;
use App\Domain\Inbox\Search\SearchIndex;
use App\Domain\Inbox\Search\SearchProxy;
use App\Domain\Inbox\Views\ViewVariants;
use App\Jobs\Customers\RefreshCustomerSearch;
use App\Jobs\Inbox\IndexSearchDocuments;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| tickets:repair-departments — old tickets get the department of their queue (Doc 11 A-49, 2026-12-29)
|--------------------------------------------------------------------------
| Old tickets are made the way the old code left them: a queue, no department, and copies of that
| in the list row and the search.
*/

/** @return array{0: string, 1: string} [departmentId, queueId] */
function repairQueue(string $name, bool $isRg = false): array
{
    $departmentId = departmentFixture($name, $isRg);

    return [$departmentId, (string) DB::table('departments')->where('id', $departmentId)->value('default_queue_id')];
}

/** @param array<string, mixed> $attributes */
function oldTicket(?string $queueId, string $status = 'open', array $attributes = []): Ticket
{
    [$tenantId, $conversation] = conversationFixture();
    [$ticket] = inboxTicketRow($tenantId, $conversation, $status, ['queue_id' => $queueId] + $attributes);
    Queue::fake(); // the search jobs are asserted and run by hand
    app(ListProjector::class)->recomputeTicket($ticket->identifier());

    return $ticket;
}

function repairDepartments(string $tenantId): string
{
    expect(Artisan::call('tickets:repair-departments', ['--tenant' => $tenantId]))->toBe(0);

    return Artisan::output();
}

function departmentOf(Ticket $ticket): ?string
{
    return $ticket->refresh()->department_id;
}

it('fills open and closed tickets, leaves the others alone and says how many — a second run changes nothing', function (): void {
    $tenantId = createTenant()->identifier();
    [$general, $generalQueue] = repairQueue('Fixture General');
    [$payments] = repairQueue('Fixture Payments');
    [, $rgQueue] = repairQueue('Fixture Quiet', isRg: true);
    [, $goneQueue] = repairQueue('Fixture Gone');
    DB::table('queues')->where('id', $goneQueue)->update(['deleted_at' => DB::raw('clock_timestamp()')]);

    $open = oldTicket($generalQueue);
    $closed = oldTicket($generalQueue, 'closed');
    $transferred = oldTicket($generalQueue, 'open', ['department_id' => $payments]);
    $gamblingHelp = oldTicket($rgQueue);
    $deletedQueue = oldTicket($goneQueue);
    $noQueue = oldTicket(null);
    $unchanged = fn (Ticket $t): array => (array) DB::table('tickets')->where('id', $t->identifier())->first(['status', 'queue_id', 'updated_at', 'queued_at', 'assignee_id']);
    $before = [$unchanged($open), $unchanged($closed)];

    $output = repairDepartments($tenantId);

    expect(departmentOf($open))->toBe($general)
        ->and(departmentOf($closed))->toBe($general)
        ->and(departmentOf($transferred))->toBe($payments, 'the repair changed a department somebody chose')
        ->and(departmentOf($gamblingHelp))->toBeNull('the gambling-help ticket got a department (Doc 08 BR-03)')
        ->and(departmentOf($deletedQueue))->toBeNull()
        ->and(departmentOf($noQueue))->toBeNull()
        ->and([$unchanged($open), $unchanged($closed)])->toBe($before, 'the repair touched more than the department');
    expect($output)->toContain("tenant {$tenantId}: filled 2, refreshed 2, left alone: 1 in the gambling-help queue, 1 in a deleted queue, 1 in no queue")
        ->toContain('tickets:repair-departments finished: 1 tenant(s), 0 failed');

    // No event: nobody is told, nothing is routed again. One audit entry names the tickets.
    expect(DB::table('outbox')->count())->toBe(0);
    $audit = DB::table('audit_log')->where('action_key', 'ticket.department_repaired')->pluck('payload')->all();
    expect($audit)->toHaveCount(1)
        ->and(json_decode($audit[0], true)['ticket_ids'])->toEqualCanonicalizing([$open->identifier(), $closed->identifier()]);

    expect(repairDepartments($tenantId))->toContain('filled 0, refreshed 0, left alone: 1 in the gambling-help queue')
        ->and(DB::table('audit_log')->where('action_key', 'ticket.department_repaired')->count())->toBe(1);
});

it('refreshes every copy: the list row, a department\'s own cached list, the ticket search and the customer search', function (): void {
    $tenantId = createTenant()->identifier();
    [$general, $generalQueue] = repairQueue('Fixture General');
    $ticket = oldTicket($generalQueue);
    DB::table('ticket_list_items')->where('ticket_id', $ticket->identifier())->update(['subject' => 'bushbuck-old-ticket']);
    DB::table('tickets')->where('id', $ticket->identifier())->update(['subject' => 'bushbuck-old-ticket']);
    DB::table('customers')->where('id', $ticket->customer_id)->update(['display_name' => 'Bushbuck Fixture']);
    (new IndexSearchDocuments($tenantId, $ticket->identifier()))->handle(app(SearchIndex::class));
    indexCustomer((string) $ticket->customer_id);

    $join = function (User $user) use ($tenantId, $general): User {
        DB::table('user_departments')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $tenantId, 'user_id' => $user->identifier(), 'department_id' => $general, 'kind' => 'direct']);

        return $user;
    };
    $staff = $join(inboxScopedActor('Dept', 'Fixture Dept Reader'));
    $finder = $join(customersScopedActor('Dept', 'Fixture Dept Finder'));
    // The department's own list was opened, and cached EMPTY, before the repair.
    $cached = app(ViewVariants::class)->ensure('unassigned', app(ViewHash::class)->scopeSignature($staff));
    $found = fn (): array => [
        app(ViewZsets::class)->allIds($cached),
        array_column(app(SearchProxy::class)->search('bushbuck-old-ticket', $staff)['tickets'], 'id'),
        array_column(app(CustomerSearch::class)->search('Bushbuck', $finder)['hits'], 'id'),
    ];

    try {
        expect($found())->toBe([[], [], []]);

        Queue::fake();
        repairDepartments($tenantId);

        // The search jobs wait: they must read the row AFTER it was corrected.
        $jobs = [...Queue::pushed(IndexSearchDocuments::class), ...Queue::pushed(RefreshCustomerSearch::class)];
        expect($jobs)->toHaveCount(2);
        foreach ($jobs as $job) {
            expect($job->delay)->toBeGreaterThanOrEqual(60)->and($job->queue)->toBe('search');
            app()->call([$job, 'handle']);
        }

        expect(DB::table('ticket_list_items')->where('ticket_id', $ticket->identifier())->value('department_id'))->toBe($general)
            ->and($found())->toBe([[$ticket->identifier()], [$ticket->identifier()], [$ticket->customer_id]]);
    } finally {
        dropCustomersSearchIndex();
        $search = app(SearchIndex::class);
        $search->client()->waitForTask($search->client()->deleteIndex($search->ticketsIndexName())['taskUid']);
    }
});

it('finishes the work of a run that stopped after the tickets were filled: the copies are still refreshed', function (): void {
    $tenantId = createTenant()->identifier();
    [$general, $generalQueue] = repairQueue('Fixture General');
    $ticket = oldTicket($generalQueue);
    app(App\Domain\Tickets\Placement\DepartmentRepair::class)->fillChunk(); // …and the server stopped here
    expect(DB::table('ticket_list_items')->where('ticket_id', $ticket->identifier())->value('department_id'))->toBeNull();

    Queue::fake();
    expect(repairDepartments($tenantId))->toContain('filled 0, refreshed 1');

    expect(DB::table('ticket_list_items')->where('ticket_id', $ticket->identifier())->value('department_id'))->toBe($general);
    Queue::assertPushed(IndexSearchDocuments::class, 1);
    Queue::assertPushed(RefreshCustomerSearch::class, 1);
});

it('visits every company, a SUSPENDED one too, each with its own departments (N-01)', function (): void {
    $tenants = [];
    $tickets = [];
    $departments = [];
    foreach (['a', 'b'] as $label) {
        $tenants[$label] = createTenant();
        [$departments[$label], $queue] = repairQueue('Fixture '.$label);
        $tickets[$label] = oldTicket($queue)->identifier();
        activateTenant($tenants[$label]);
    }
    suspendTenant($tenants['b']);

    try {
        expect(runScheduledCommand('tickets:repair-departments'))->toBe(0);
        foreach (['a', 'b'] as $label) {
            expect(asTenant($tenants[$label], fn () => DB::table('tickets')->where('id', $tickets[$label])->value('department_id')))
                ->toBe($departments[$label]);
        }
    } finally {
        cleanupTenants(array_map(fn (Tenant $t): string => $t->identifier(), array_values($tenants)));
    }
});

it('refreshes the customer search also when a live event corrected the list row first', function (): void {
    $tenantId = createTenant()->identifier();
    [$general, $generalQueue] = repairQueue('Fixture General');
    $ticket = oldTicket($generalQueue);
    // A customer message arrived between the fill and the refresh: the row is right already.
    DB::table('ticket_list_items')->where('ticket_id', $ticket->identifier())->update(['department_id' => $general]);

    expect(repairDepartments($tenantId))->toContain('filled 1, refreshed 0');

    Queue::assertPushed(RefreshCustomerSearch::class, fn (RefreshCustomerSearch $job): bool => $job->customerId === $ticket->customer_id);
});
