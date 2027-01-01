<?php

declare(strict_types=1);

namespace App\Jobs\Audit;

use App\Jobs\OutboxConsumer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The security feed (Doc 17 FR-05; Doc 18 FR-20 reads it): one log line per high-visibility entry,
 * with ids and the action, never with what the entry says.
 *
 * Idempotent on the event: a line written twice has the same audit_id, and the feed's reader
 * counts by it.
 */
final class SecurityFeed extends OutboxConsumer
{
    protected function queueFamily(): string
    {
        return 'audit';
    }

    public function handle(): void
    {
        $payload = DB::table('events')->where('id', $this->eventId)->where('name', 'audit.high_visibility_recorded')->value('payload');
        $auditId = is_string($payload) ? data_get(json_decode($payload, true), 'audit_id') : null;
        /** @var object{id: string, action_key: string, module: string|null, actor_type: string, actor_id: string|null, on_behalf_of_id: string|null, entity: string, entity_id: string|null, occurred_at: string, schema_violation: bool}|null $entry */
        $entry = is_string($auditId)
            ? DB::table('audit_log')->where('id', $auditId)->first(['id', 'action_key', 'module', 'actor_type', 'actor_id', 'on_behalf_of_id', 'entity', 'entity_id', 'occurred_at', 'schema_violation'])
            : null;
        if ($entry !== null) {
            Log::notice('security feed', ['metric' => 'security.audit_high', 'audit_id' => $entry->id] + (array) $entry);
        }
    }
}
