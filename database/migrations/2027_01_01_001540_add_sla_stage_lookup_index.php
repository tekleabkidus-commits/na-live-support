<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Doc 15 NFR-03: the projection reads the stages of one ticket for every event on it. The indexes of Doc 12 know only the
 * stages that still run, so each look read the whole table, which grows with every ticket there ever was.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS sla_instance_stages_instance'); // what a run that was cut left behind
        DB::statement('CREATE INDEX CONCURRENTLY sla_instance_stages_instance ON sla_instance_stages (tenant_id, instance_id)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS sla_instance_stages_instance');
    }
};
