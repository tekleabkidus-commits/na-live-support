<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Doc 01 FS-03: the emergency read-only switch is a fact on the company's own row (ADR 0089).
 * NULL = off; a time = on since then.
 *
 * Only EmergencyReadOnly may move it, the same way only TenantLifecycle may move `state`: the
 * trigger wants a flag that is set for one transaction. The time is the database's (C-11).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE tenants ADD COLUMN read_only_since timestamptz NULL;

            CREATE OR REPLACE FUNCTION tenant_read_only_guard()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            BEGIN
                IF (OLD.read_only_since IS NULL) = (NEW.read_only_since IS NULL) THEN
                    NEW.read_only_since := OLD.read_only_since;
                    RETURN NEW;
                END IF;

                IF coalesce(current_setting('app.read_only_switch', true), '') <> 'on' THEN
                    RAISE EXCEPTION 'tenants.read_only_since may only be changed by the emergency switch (Doc 01 FS-03)'
                        USING ERRCODE = 'check_violation';
                END IF;

                IF NEW.read_only_since IS NOT NULL THEN
                    NEW.read_only_since := now();
                END IF;

                RETURN NEW;
            END;
            $$;

            CREATE TRIGGER tenants_read_only_guard
                BEFORE UPDATE ON tenants
                FOR EACH ROW
                EXECUTE FUNCTION tenant_read_only_guard();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS tenants_read_only_guard ON tenants;
            DROP FUNCTION IF EXISTS tenant_read_only_guard();
            ALTER TABLE tenants DROP COLUMN IF EXISTS read_only_since;
        SQL);
    }
};
