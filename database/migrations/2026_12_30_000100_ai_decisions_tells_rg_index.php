<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The few rows of the decision log that tell of responsible gaming, found without reading the log (Doc 08 BR-03,
 * Doc 09 FR-20). DecisionLogScope::rgAbsent() begins with them. The condition is the text of DecisionLogScope::tells();
 * who changes one changes the other (DecisionLogScopeTest asks PostgreSQL whether it still takes this index).
 *
 * On the parent, so every partition has it, a future one too. PostgreSQL has no CONCURRENTLY for a partitioned table:
 * writes to the log wait while it is built, about a tenth of a second for 300,000 rows, and up to
 * two seconds when each of them holds a long payload (payloads are emptied after 30 days).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE INDEX ai_decisions_tells_rg_index ON ai_decisions (tenant_id, conversation_id, ticket_id)
             WHERE action = 'rg_override' OR intent = 'rg_risk'
                OR (task = 'classify_message' AND action = 'handoff')
                OR response_payload->>'policy' = 'rg_override'
                OR 'rg_risk' IN (response_payload->>'handoff_reason', response_payload->>'model_reason', response_payload->>'intent')
                OR (response_payload IS NULL AND rg_risk >= 0.8)
            SQL);
    }

    public function down(): void
    {
        DB::statement('DROP INDEX ai_decisions_tells_rg_index');
    }
};
