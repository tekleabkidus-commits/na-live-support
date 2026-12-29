<?php

declare(strict_types=1);

use App\Domain\Org\Seeding\OrganizationSeeder;
use App\Domain\Routing\Pipeline\RoutingPipeline;
use App\Domain\Tickets\Creation\CreateTicket;
use App\Domain\Tickets\Creation\NewTicket;
use App\Domain\Tickets\Creation\TicketSource;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/*
|--------------------------------------------------------------------------
| Doc 11 FR-08 step 2 / SEC-06 — an RG intake that meets no active special queue is written down
|--------------------------------------------------------------------------
| The routing record has the step, the audit log has one row (routing.rg_queue_missing) and the error log has
| one line with a fixed code and no ticket, customer or reason in it.
*/

/** @return array{queue: string, department: string, admin: App\Models\User} */
function noQueueScene(): array
{
    createTenant();
    app(OrganizationSeeder::class)->seed();
    $queue = DB::table('queues')->where('is_rg', true)->first(['id', 'department_id']);

    return ['queue' => (string) $queue->id, 'department' => (string) $queue->department_id, 'admin' => ticketActor(['org.queues.manage'], 'Fixture No Queue Admin')];
}

it('an RG intake with no active special queue: the resolved queue stands and the case is written down — record step, audit row, error log line', function () {
    $s = noQueueScene();
    DB::table('queues')->where('id', $s['queue'])->update(['is_rg' => false]);   // fixture: this company has no special queue
    $payments = (string) DB::table('departments')->where('slug', 'payments')->value('id');
    [, $conversation] = conversationFixture();
    $ticket = app(CreateTicket::class)->create(new NewTicket($conversation, TicketSource::Agent));
    DB::table('customers')->where('id', $ticket->customer_id)->update(['rg_flag' => true]);

    Log::spy();

    $result = app(RoutingPipeline::class)->route($ticket, 'created', ['explicit_department_id' => $payments]);

    $record = json_decode((string) DB::table('routing_decisions')->where('id', $result['record_id'])->value('record'), true, 16, JSON_THROW_ON_ERROR);
    $override = array_values(array_filter($record['steps'], static fn (array $step): bool => $step['step'] === 'rg_override'));
    expect($result['department_id'])->toBe($payments)
        ->and($result['queue_id'])->toBe(DB::table('departments')->where('id', $payments)->value('default_queue_id'))
        ->and($override)->toHaveCount(1)
        ->and(array_key_exists('queue_id', $override[0]['input']))->toBeFalse()
        ->and(DB::table('audit_log')->where('action_key', 'routing.rg_routed')->count())->toBe(0);

    // The case is written down: one audit row and one error log line with fixed, neutral words.
    $audit = DB::table('audit_log')->where('action_key', 'routing.rg_queue_missing')->where('entity_id', $ticket->identifier())->get(['payload'])->all();
    expect($audit)->toHaveCount(1)
        ->and((array) json_decode((string) $audit[0]->payload, true))->toMatchArray(['ticket_id' => $ticket->identifier(), 'source' => 'flag', 'placed_queue_id' => $result['queue_id']]);
    Log::shouldHaveReceived('error')->once()->withArgs(static fn (string $message, array $context = []): bool => $message === 'routing.forced_queue_missing' && $context === []);
});
