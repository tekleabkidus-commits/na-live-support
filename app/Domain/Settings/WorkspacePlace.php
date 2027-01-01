<?php

declare(strict_types=1);

namespace App\Domain\Settings;

use App\Domain\Hours\CalendarWriter;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * What moves with the company's timezone and language (Doc 16 FR-08, Doc 12 EC-10).
 *
 * The setting is the truth. Three other places keep a copy because they are read inside SQL
 * (the monthly SMS count, quiet hours) or belong to an editor of their own (the business
 * calendar), and until Doc 16 nothing carried a change to them: SMS went on counting its
 * months, and staying quiet, in the old zone. Runs in the setting's own transaction.
 *
 * SLA clocks that already run are NOT touched: an armed clock is a promise with its calendar
 * inside (Doc 12 BR-03, FR-12), and rewriting it afterwards is prohibited.
 */
final class WorkspacePlace
{
    public function __construct(private readonly TenantContext $context, private readonly CalendarWriter $calendars) {}

    public function zoneMoved(string $old, string $new, ?string $actorId): void
    {
        DB::table('tenants')->where('id', $this->context->tenantId())->update(['timezone_name' => $new, 'updated_at' => DB::raw('clock_timestamp()')]);

        // Scheduled rules work out their next time in the new zone (EC-10).
        DB::table('automation_rules')->where('trigger', 'schedule')->update(['schedule_next_run_at' => null, 'updated_at' => DB::raw('clock_timestamp()')]);

        // The company's own opening hours follow, unless somebody gave them another zone on purpose.
        $calendar = DB::table('business_calendars')->where('is_tenant_default', true)->where('timezone', $old)->value('id');
        if (is_string($calendar) && $actorId !== null) {
            $this->calendars->update($calendar, ['timezone' => $new], $actorId);
        }
    }

    public function languageMoved(string $new): void
    {
        DB::table('tenants')->where('id', $this->context->tenantId())->update(['default_language_code' => $new, 'updated_at' => DB::raw('clock_timestamp()')]);
    }
}
