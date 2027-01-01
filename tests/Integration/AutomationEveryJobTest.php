<?php

declare(strict_types=1);

use App\Domain\Automation\Actions\ActionRegistry;
use App\Domain\Automation\Webhooks\WebhookDestinations;
use App\Domain\Fields\DefinitionWriter;
use App\Domain\Macros\MacroWriter;
use App\Domain\Tickets\Creation\CreateTicket;
use App\Domain\Tickets\Creation\NewTicket;
use App\Domain\Tickets\Creation\TicketSource;
use App\Jobs\Automation\ActionChainJob;
use App\Models\TelegramBot;
use App\Models\Ticket;
use App\Support\Settings\SettingsRepository;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/*
|--------------------------------------------------------------------------
| Every action works for every job of a queue worker (Doc 12 FR-03, Doc 01 T-05)
|--------------------------------------------------------------------------
|
| One worker process does job after job, for one company after the other. So this is one real
| worker with four jobs — company A, A, B, A — and each job runs all fifteen actions.
|
*/

/** A company with everything the fifteen actions need. @return array{tenant: string, bot: string, actions: list<array<string, mixed>>} */
function companyWithEveryAction(string $name): array
{
    $tenant = activateTenant(createTenant())->identifier();
    $admin = grantAllPermissions(ticketActor([], $name.' Admin'));
    $by = $admin->identifier();
    $from = departmentFixture($name.' First');
    $to = departmentFixture($name.' Second');
    $queue = (string) DB::table('queues')->where('department_id', $from)->value('id');
    $number = random_int(8_144_200_000, 8_144_299_999);
    $bot = TelegramBot::query()->create([
        'telegram_bot_id' => $number, 'username' => 'fixture_rules_bot_'.$number, 'display_name' => 'Fixture Rules Bot',
        'bot_token' => $number.':FAKECREDrrrrrrrrrrrrrrrrrrrrrrrrrrrr', 'mode' => 'direct',
    ]);
    app(SettingsRepository::class)->set('tenant.outbound_webhook_secret', 'fixture-secret-0001');
    $destination = app(WebhookDestinations::class)->create($name.' CRM', 'https://hooks.example.test/live', $by)['id'];
    $macro = app(MacroWriter::class)->create(['name' => 'Hello', 'scope' => 'tenant', 'body' => 'We are on it.'], $by);
    app(DefinitionWriter::class)->create(['entity' => 'ticket', 'key' => 'rule_note', 'label' => ['en' => 'Rule note', 'am' => 'ማስታወሻ'], 'type' => 'text'], $by);

    return ['tenant' => $tenant, 'bot' => (string) $bot->id, 'actions' => [
        ['type' => 'set_status', 'status' => 'open'],
        ['type' => 'set_priority', 'priority' => 'high'],
        ['type' => 'add_note', 'body' => 'a rule was here'],
        ['type' => 'add_tags', 'tags' => ['one', 'two']],
        ['type' => 'remove_tags', 'tags' => ['two']],
        ['type' => 'set_custom_field', 'key' => 'rule_note', 'value' => $name],
        ['type' => 'assign', 'queue_id' => $queue],
        ['type' => 'transfer_department', 'department_id' => $to],
        ['type' => 'send_macro_reply', 'macro_id' => $macro],
        ['type' => 'webhook_out', 'destination_id' => $destination],
        ['type' => 'notify', 'user_ids' => [$by], 'role_ids' => []],
        ['type' => 'send_sms_template', 'template_ref' => 'fixture_template'],
        ['type' => 'run_ai_task', 'task' => 'summarize_thread'],
        ['type' => 'suppress', 'reason' => 'fixture'],
        ['type' => 'escalate', 'reason' => 'fixture: please look'],
    ]];
}

/** One ticket of this company, and the chain for it in the queue. @return array{execution: string, ticket: string} */
function queueEveryAction(array $company): array
{
    bindTenant($company['tenant']);
    [, $conversation] = conversationFixture();
    DB::statement("UPDATE conversations SET channel = 'telegram', channel_ref_id = ? WHERE id = ?", [$company['bot'], $conversation->identifier()]);
    $ticket = app(CreateTicket::class)->create(new NewTicket($conversation->refresh(), TicketSource::Agent));
    $tenant = App\Models\Tenant::query()->findOrFail($company['tenant']);
    $execution = automationActionScene($tenant, $ticket, $company['actions']);
    dispatch((new ActionChainJob($execution, $company['actions'], 1))->onConnection('database')->onQueue('automation'));

    return ['execution' => $execution, 'ticket' => $ticket->identifier()];
}

it('one worker, four jobs, two companies: all fifteen actions work in each job, each in its own company', function (): void {
    [$a, $b] = [companyWithEveryAction('Fixture A'), companyWithEveryAction('Fixture B')];
    expect(array_column($a['actions'], 'type'))->toHaveCount(15)->toEqualCanonicalizing(ActionRegistry::TYPES);
    $jobs = [];
    foreach ([$a, $a, $b, $a] as $company) {
        $jobs[] = ['tenant' => $company['tenant']] + queueEveryAction($company);
    }
    commitFixtures();
    $platform = DB::connection('pgsql_platform');

    try {
        // The jobs that the actions themselves queue stay in the table: nothing leaves this machine.
        $worker = new Process(
            [PHP_BINARY, 'artisan', 'queue:work', 'database', '--queue=automation', '--max-jobs=4', '--stop-when-empty', '--sleep=0', '--tries=1'],
            base_path(), ['APP_ENV' => 'local', 'QUEUE_CONNECTION' => 'database', 'LOG_CHANNEL' => 'stderr'], timeout: 120,
        );
        $worker->run();
        expect($worker->getExitCode())->toBe(0, $worker->getOutput().$worker->getErrorOutput());

        foreach ($jobs as $number => $job) {
            $row = $platform->table('automation_rule_executions')->where('id', $job['execution'])->first();
            $failed = array_values(array_filter(
                json_decode((string) $row->action_outcomes, true, 8),
                static fn (array $outcome): bool => ! in_array($outcome['outcome'], ['ok', 'queued'], true),
            ));
            expect($failed)->toBe([], 'job '.($number + 1).' has actions that failed')
                ->and(json_decode((string) $row->action_outcomes, true, 8))->toHaveCount(15);

            // What the actions did stands in the job's own company, on the job's own ticket.
            $ticket = $platform->table('tickets')->where('id', $job['ticket'])->first();
            expect($ticket->tenant_id)->toBe($job['tenant'])->and($ticket->priority)->toBe('high');
            $of = static fn (string $event): array => $platform->table('outbox')->where('name', $event)
                ->whereRaw("payload->>'execution_id' = ?", [$job['execution']])->pluck('tenant_id')->all();
            expect($of('automation.notify.requested'))->toBe([$job['tenant']])
                ->and($of('automation.sms.requested'))->toBe([$job['tenant']])
                ->and($platform->table('automation_webhook_deliveries')->where('execution_id', $job['execution'])->pluck('tenant_id')->all())->toBe([$job['tenant']])
                ->and($platform->table('customer_marketing_suppressions')->where('rule_ref', 'rule:'.$job['execution'])->pluck('tenant_id')->all())->toBe([$job['tenant']])
                ->and($platform->table('messages')->where('conversation_id', $ticket->conversation_id)->where('body', 'We are on it.')->pluck('tenant_id')->all())->toBe([$job['tenant']]);
        }
    } finally {
        $tenants = [$a['tenant'], $b['tenant']];
        $platform->table('jobs')->delete();
        $platform->table('automation_rules')->whereIn('tenant_id', $tenants)->update(['active_revision_id' => null]);
        foreach (['automation_webhook_deliveries', 'automation_webhook_destinations', 'customer_marketing_suppressions', 'automation_rule_executions', 'automation_rule_revisions', 'automation_rules', 'macros', 'field_definitions'] as $table) {
            $platform->table($table)->whereIn('tenant_id', $tenants)->delete();
        }
        cleanupTenants($tenants);
    }
});
