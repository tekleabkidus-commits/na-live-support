<?php

declare(strict_types=1);

use App\Domain\Privacy\Erasure\ErasureRequests;
use App\Domain\Privacy\Erasure\ErasureRunner;
use App\Jobs\Privacy\RunErasure;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Events\EventCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require_once __DIR__.'/../Audit/AuditSupport.php';

/** Every piece of text the fixture customer leaves anywhere holds one of these. */
const SUBJECT_MARKS = ['Zerubabel', '+251900001717', 'zeru_fixture', '7788990011', 'ዘሩባቤል'];

/**
 * A customer with something in every table that can hold anything about them. Its words hold one
 * of SUBJECT_MARKS, so a test can look for what is left in the whole database.
 *
 * Written by the platform's role, because the application may not choose a message's time; so
 * everything is committed, and the caller cleans up with cleanupTenants().
 *
 * @return array{customer: string, conversation: string, ticket: string, key: string}
 */
function subjectWithEverything(Tenant $tenant, User $staff, string $mark = 'Zerubabel', string $phone = '+251900001717', string $chat = '7788990011', string $username = 'zeru_fixture'): array
{
    commitFixtures();
    $db = DB::connection('pgsql_platform');
    $t = $tenant->identifier();
    $id = static fn (): string => (string) Str::uuid7();
    $add = static function (string $table, array $row) use ($db, $t, $id): string {
        $row += ['tenant_id' => $t] + ($table === 'ticket_list_items' ? [] : ['id' => $id()]);
        $db->table($table)->insert(array_map(static fn (mixed $v): mixed => is_array($v) ? json_encode($v) : $v, $row));

        return $row['id'] ?? '';
    };
    $now = '2026-06-10 08:00:00+00';
    $customer = $add('customers', ['display_name' => "{$mark} Fixture", 'username' => $username, 'phone' => $phone, 'is_shell' => false, 'created_source' => 'telegram', 'language' => 'en', 'language_source' => 'detected', 'rg_flag' => true, 'rg_flag_reason' => "{$mark} asked for help", 'rg_flag_set_at' => $now, 'blocked_reason' => "{$mark} shouted", 'tags' => '{"'.$mark.'-vip"}', 'created_at' => $now]);
    $conversation = $add('conversations', ['channel' => 'telegram', 'channel_ref_id' => 'fixture_bot', 'external_chat_id' => $chat, 'customer_id' => $customer, 'state' => 'active', 'created_at' => $now]);
    $ticket = $add('tickets', ['conversation_id' => $conversation, 'customer_id' => $customer, 'number' => random_int(1, 2_000_000_000), 'status' => 'closed', 'priority' => 'normal', 'source' => 'ai_handoff', 'subject' => "Deposit of {$mark}", 'subject_source' => 'ai', 'form_data' => ['full_name' => $mark], 'escalation' => ['path' => 'supervisor_review', 'reason' => "{$mark} is upset"]]);

    foreach (['telegram' => [$chat, ['username' => $username, 'first_name' => $mark]], 'phone' => [$phone, []]] as $type => [$value, $metadata]) {
        $add('customer_identities', ['customer_id' => $customer, 'channel' => $type, 'external_user_id' => $value, 'type' => $type, 'value' => $value, 'source' => 'channel_auto', 'metadata' => (object) $metadata === (object) [] ? '{}' : $metadata]);
    }
    $add('customer_field_values', ['customer_id' => $customer, 'field_key' => 'player_id', 'value' => "{$mark}-77"]);
    $add('customer_notes', ['customer_id' => $customer, 'author_id' => $staff->identifier(), 'body' => "Called {$mark} back"]);
    $add('rg_flag_history', ['customer_id' => $customer, 'action' => 'set', 'source' => 'staff', 'actor_id' => $staff->identifier(), 'reason' => "{$mark} asked for a break"]);
    $add('customer_marketing_suppressions', ['customer_id' => $customer, 'reason' => "wish of {$mark}", 'source' => 'staff']);
    $other = $add('customers', ['display_name' => 'Old profile', 'is_shell' => true, 'created_source' => 'staff', 'merged_into_id' => $customer]);
    $add('customer_merge_snapshots', ['survivor_id' => $customer, 'merged_id' => $other, 'payload' => ['survivor' => ['display_name' => $mark]], 'expires_at' => '2026-07-10 08:00:00+00']);
    $add('customer_identity_conflicts', ['type' => 'phone', 'value' => $phone, 'keeper_customer_id' => $customer, 'loser_customer_id' => $other]);
    $add('customer_block_cascade_items', ['customer_id' => $customer, 'conversation_id' => $conversation]);

    $key = "t/{$t}/conversations/{$conversation}/m1/0.jpg";
    foreach ([$key, "t/{$t}/conversations/{$conversation}/m1/0-thumb.jpg", "t/{$t}/conversations/{$conversation}/lost/9.jpg"] as $path) {
        Storage::disk(config()->string('media.disk'))->put($path, "picture of {$mark}");
    }
    $message = static fn (array $row): string => $add('messages', $row + ['conversation_id' => $conversation, 'direction' => 'in', 'author_type' => 'customer', 'author_id' => $customer, 'kind' => 'text', 'created_at' => $now]);
    $first = $message(['body' => "My name is {$mark}, my number is {$phone}"]);
    $message(['kind' => 'photo', 'body' => null, 'media' => [['kind' => 'photo', 'mime' => 'image/jpeg', 'bytes' => 1234, 'storage_key' => $key, 'thumbs' => ['s' => "t/{$t}/conversations/{$conversation}/m1/0-thumb.jpg"], 'scan_status' => 'clean', 'transcript' => "receipt of {$mark}"]]]);
    $message(['direction' => 'out', 'author_type' => 'agent', 'author_id' => $staff->identifier(), 'body' => "Hello {$mark}", 'delivery_state' => 'delivered']);
    $message(['direction' => 'out', 'author_type' => 'agent', 'author_id' => $staff->identifier(), 'body' => "Never arrived, {$mark}", 'delivery_state' => 'failed_final']);
    $message(['direction' => 'out', 'author_type' => 'agent', 'author_id' => $staff->identifier(), 'kind' => 'note', 'is_internal' => true, 'body' => "Internal: {$mark} lies", 'delivery_state' => 'sent']);
    $add('message_revisions', ['message_id' => $first, 'message_created_at' => $now, 'conversation_id' => $conversation, 'revision_kind' => 'edit', 'source' => 'customer', 'prior_body' => "I am {$mark}"]);
    $add('legal_hold_messages', ['conversation_id' => $conversation, 'direction' => 'in', 'author_type' => 'customer', 'kind' => 'text', 'body' => "older words of {$mark}", 'media' => '[]', 'channel_meta' => '{}', 'message_created_at' => $now, 'held_at' => $now]);
    $add('message_drafts', ['user_id' => $staff->identifier(), 'conversation_id' => $conversation, 'body' => "Dear {$mark}"]);
    $add('message_dead_letters', ['channel' => 'telegram', 'channel_ref_id' => 'fixture_bot', 'payload' => ['message' => ['chat' => ['id' => (int) $chat], 'text' => "{$mark} again"]], 'error_class' => 'X', 'error_message' => 'x', 'attempts' => 1, 'status' => 'parked']);
    $form = $add('forms', ['name' => 'Fixture form '.Str::random(6)]);
    $version = $add('form_versions', ['form_id' => $form, 'version' => 1, 'schema' => '{}', 'published_by' => $staff->identifier(), 'published_at' => $now]);
    $add('form_flow_checkpoints', ['conversation_id' => $conversation, 'form_id' => $form, 'version_id' => $version, 'step_index' => 1, 'answers' => ['name' => $mark], 'language' => 'en', 'mode' => 'direct']);
    $add('widget_visitor_contexts', ['conversation_id' => $conversation, 'visitor_id' => (string) Str::uuid7(), 'url' => "https://fixture.example/{$mark}", 'custom' => '{}']);

    $add('ticket_list_items', ['ticket_id' => $ticket, 'conversation_id' => $conversation, 'number' => 1, 'status' => 'closed', 'priority' => 'normal', 'source' => 'ai_handoff', 'customer_id' => $customer, 'customer_display_name' => "{$mark} Fixture", 'channel' => 'telegram', 'subject' => "Deposit of {$mark}", 'snippet' => "I am {$mark}"]);
    $add('ticket_handoff_packets', ['ticket_id' => $ticket, 'payload' => ['summary' => "{$mark} wants money"], 'schema_version' => 1]);
    $add('ai_ticket_summaries', ['ticket_id' => $ticket, 'summary' => "{$mark} asked for a deposit", 'language' => 'en']);
    $add('ticket_merge_snapshots', ['source_ticket_id' => $ticket, 'target_ticket_id' => $ticket, 'snapshot' => ['subject' => $mark]]);
    $add('ai_decisions', ['surface' => 'chatbot', 'task' => 'chatbot_turn', 'provider' => 'fake', 'model' => 'fake', 'layer_hashes' => '{}', 'conversation_id' => $conversation, 'customer_id' => $customer, 'tokens_in' => 10, 'tokens_out' => 5, 'latency_ms' => 20, 'request_payload' => ['text' => $mark], 'response_payload' => ['text' => "Hi {$mark}"], 'outcome_meta' => ['name' => $mark]]);
    foreach ([['customer_id' => $customer, 'state' => 'delivered'], ['customer_id' => null, 'state' => 'queued']] as $sms) {
        $add('sms_messages', $sms + ['event' => 'ticket_created', 'language' => 'en', 'phone' => $phone, 'rendered_body' => "Hello {$mark}", 'guard_log' => '[]', 'attempts' => '[]', 'raw_dlrs' => [['msisdn' => $phone]], 'lane' => 'sms-transactional', 'cost_amount' => 0.02, 'cost_currency' => 'USD']);
    }
    $add('sms_optouts', ['phone' => $phone, 'source' => 'inbound_stop']);
    $survey = $add('surveys', ['ticket_id' => $ticket, 'customer_id' => $customer, 'conversation_id' => $conversation, 'resolution_event_id' => (string) Str::uuid7(), 'resolver_type' => 'human', 'token_hash' => Str::random(40), 'channel' => 'telegram', 'sent_at' => $now, 'expires_at' => '2026-06-13 08:00:00+00']);
    $add('survey_responses', ['survey_id' => $survey, 'score' => 4, 'comment' => "Thank you, {$mark}", 'responded_at' => $now]);
    $rule = $add('automation_rules', ['name' => 'Fixture rule '.Str::random(6), 'trigger' => 'ticket.created', 'position' => random_int(1, 1_000_000)]);
    $revision = $add('automation_rule_revisions', ['rule_id' => $rule, 'definition' => '{}', 'author_id' => $staff->identifier()]);
    $add('automation_rule_executions', ['rule_id' => $rule, 'revision_id' => $revision, 'event_id' => (string) Str::uuid7(), 'context_ref' => ['ticket_id' => $ticket], 'condition_results' => [['value' => $mark]], 'matched' => true]);
    $add('inbox_notifications', ['user_id' => $staff->identifier(), 'category' => 'notify.inbox.mention', 'ticket_id' => $ticket, 'conversation_id' => $conversation, 'payload' => ['excerpt' => "about {$mark}"]]);

    $add('notification_deliveries', ['user_id' => $staff->identifier(), 'category' => 'notify.inbox.mention', 'family' => 'mention', 'channel' => 'email', 'event_id' => $id(), 'state' => 'waiting', 'payload' => ['excerpt' => "about {$mark}", 'ticket_id' => $ticket]]);

    // What stands beside the messages: a file that staff chose and did not send, a message that waits for its channel, and one that was deleted before it arrived.
    $upload = $id();
    Storage::disk(config()->string('media.disk'))->put("t/{$t}/conversations/{$conversation}/{$upload}/0.pdf", "statement of {$mark}");
    $add('message_uploads', ['id' => $upload, 'conversation_id' => $conversation, 'user_id' => $staff->identifier(), 'client_key' => $id(), 'storage_key' => "t/{$t}/conversations/{$conversation}/{$upload}/0.pdf", 'kind' => 'document', 'mime' => 'application/pdf', 'bytes' => 20, 'file_name' => "statement {$mark}.pdf"]);
    $add('parked_module_work', ['feature_key' => 'channels.telegram', 'work_class' => App\Jobs\Telegram\RouteTelegramUpdate::class, 'event_id' => $id(), 'reference' => ['bot' => 'fixture_bot', 'update' => ['message' => ['chat' => ['id' => (int) $chat], 'text' => "{$mark} while it was off"]]]]);
    $add('early_message_deletions', ['channel' => 'telegram', 'channel_ref_id' => 'fixture_bot', 'external_chat_id' => $chat, 'external_message_id' => '41', 'connection_id' => 'fixture']);

    // A batch of staff whose reason names the person, by itself and for this ticket.
    $batch = $add('ticket_bulk_jobs', ['requested_by' => $staff->identifier(), 'action' => 'spam', 'params' => ['reason' => "{$mark} writes the same again"], 'total' => 1, 'status' => 'completed']);
    $add('ticket_bulk_job_items', ['bulk_job_id' => $batch, 'ticket_id' => $ticket, 'position' => 0, 'status' => 'ok']);

    // Every event that can carry words or an address, as it waits in the outbox and as it stands in the history.
    foreach ((require base_path('registries/personal-data.php'))['event_words'] as $name => $words) {
        $ids = ['tenant_id' => $t, 'customer_id' => $customer, 'conversation_id' => $conversation, 'ticket_id' => $ticket, 'survey_id' => $survey, 'external_chat_id' => $chat];
        $payload = [];
        foreach (EventCatalog::definition($name)['payload'] as $field) {
            $payload[$field] = $ids[$field] ?? ($field === $words ? "{$field} of {$mark}" : 'x');
        }
        $event = ['tenant_id' => $t, 'name' => $name, 'schema_version' => 1, 'payload' => json_encode($payload), 'occurred_at' => now()];
        $db->table('events')->insert($event + ['id' => $id()]);
        $db->table('outbox')->insert($event + ['id' => $id(), 'event_id' => $id()]);
    }

    // The last-seen mark of a suspended company, and a job that failed for good.
    $db->table('tenant_cold_summaries')->insert(['id' => $id(), 'tenant_id' => $t, 'channel' => 'fixture-'.Str::random(6), 'message_count' => 1, 'last_message_pointer' => "telegram:{$chat}:17", 'last_message_at' => $now]);
    $db->table('failed_jobs')->insert(['uuid' => $id(), 'connection' => 'redis', 'queue' => 'inbound', 'payload' => json_encode(['data' => ['command' => serialize(['tenantId' => $t, 'update' => ['chat' => ['id' => (int) $chat], 'text' => "{$mark} in the queue"]])]]), 'exception' => 'x', 'failed_at' => $now]);
    $db->table('tickets')->where('id', $ticket)->update(['tags' => '{refund,'.$mark.'-0911}']);
    $db->table('ticket_list_items')->where('ticket_id', $ticket)->update(['tags' => json_encode(['refund', $mark.'-0911'])]);

    return ['customer' => $customer, 'conversation' => $conversation, 'ticket' => $ticket, 'key' => $key];
}

/**
 * Where in the company's tables one of these words still stands, asked of the whole database.
 *
 * @param  list<string>  $marks
 * @return array<string, int> table => rows
 */
function tracesOf(Tenant $tenant, array $marks): array
{
    $db = DB::connection('pgsql_platform');
    $found = [];
    foreach ($db->select("SELECT c.relname FROM pg_class c JOIN pg_attribute a ON a.attrelid = c.oid AND a.attname = 'tenant_id' WHERE c.relnamespace = 'public'::regnamespace AND c.relkind IN ('r', 'p') AND NOT c.relispartition ORDER BY 1") as $table) {
        $count = $db->scalar("SELECT count(*) FROM {$table->relname} x WHERE x.tenant_id = ? AND x::text LIKE ANY(?::text[])", [$tenant->identifier(), '{'.implode(',', array_map(static fn (string $m): string => '"%'.$m.'%"', $marks)).'}']);
        if ($count > 0) {
            $found[$table->relname] = $count;
        }
    }

    return $found;
}

/** An active company with two people who may erase. @return array{0: Tenant, 1: User, 2: User} */
function erasureCompany(): array
{
    [$tenant, $asks] = auditReader(['customers.view', 'customers.delete', 'customers.export', 'audit.view', 'customers.rg_flag.view'], 'Hana Fixture');
    $decides = auditReader(['customers.view', 'customers.delete', 'customers.export', 'audit.view'], 'Dawit Fixture', $tenant)[1];

    return [$tenant, $asks, $decides];
}

/** Ask, approve, commit, and run to the end as the queue worker does. */
function eraseNow(Tenant $tenant, User $asks, User $decides, string $customer, array $input = []): object
{
    Queue::fake([RunErasure::class]);
    $created = app(ErasureRequests::class)->create($asks, $customer, $input + ['source' => 'customer_request', 'scope' => 'full', 'notes' => 'asked in writing']);
    app(ErasureRequests::class)->approve($decides, $created['id'], null, reviewDigest($created['id']));

    return runErasure($tenant, $created['id']);
}

/** The mark of the review as it stands now, which the approver's page sends along. */
function reviewDigest(string $request): string
{
    $row = app(ErasureRequests::class)->find($request);
    $planner = app(App\Domain\Privacy\Erasure\ErasurePlanner::class);

    return $planner->digest($row, $planner->plan($row));
}

function runErasure(Tenant $tenant, string $request, int $slices = 50): object
{
    commitFixtures();
    asPlatformWorker(static function () use ($tenant, $request, $slices): void {
        while ($slices-- > 0 && app(ErasureRunner::class)->advance($tenant->identifier(), $request, 20.0) !== null) {
            // the queue would call it again
        }
    });
    bindTenant($tenant);

    return DB::table('erasure_requests')->where('id', $request)->sole();
}
