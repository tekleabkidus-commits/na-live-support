<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Doc 05 FR-25 `/language`: the customer chooses. Doc 08 FR-01 knows two sources of a language
 * (detected, staff); neither says the truth about this one. Constraint only, and wider than before:
 * every existing row satisfies it.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->allow("'detected', 'staff', 'customer'");
    }

    public function down(): void
    {
        // The rows of every company. The owner of the table sees them only while row security is not forced on it; both
        // changes are in one transaction, and nobody else sees the table without the force.
        DB::statement('ALTER TABLE customers NO FORCE ROW LEVEL SECURITY');
        DB::statement("UPDATE customers SET language_source = 'detected' WHERE language_source = 'customer'");
        DB::statement('ALTER TABLE customers FORCE ROW LEVEL SECURITY');
        $this->allow("'detected', 'staff'");
    }

    private function allow(string $sources): void
    {
        DB::statement('ALTER TABLE customers DROP CONSTRAINT customers_language_source_check');
        DB::statement("ALTER TABLE customers ADD CONSTRAINT customers_language_source_check CHECK (language_source IN ({$sources})) NOT VALID");
        DB::statement('ALTER TABLE customers VALIDATE CONSTRAINT customers_language_source_check');
    }
};
