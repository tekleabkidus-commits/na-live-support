<?php

declare(strict_types=1);

namespace App\Console\Commands\Sms;

use App\Support\Settings\SettingsRepository;
use App\Support\Tenancy\RunsWithinTenant;
use Database\Seeders\ExpiredSmsBrowserSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Configure the isolated workspace seeded by ExpiredSmsBrowserSeeder. */
final class FixtureExpiredCard extends Command
{
    use RunsWithinTenant;

    protected $signature = 'sms:fixture-expired-card {--gateway} {--phone} {--duplicate}';

    protected $description = 'Seed the expired-window SMS re-engagement browser scenario in its dedicated workspace';

    public function handle(): int
    {
        if (! app()->environment(['local', 'testing', 'ci'])) {
            throw new \RuntimeException('Expired SMS fixtures require local/testing/ci.');
        }

        $p = DB::connection('pgsql_platform');
        $tenantId = $p->table('tenants')->where('slug', Str::slug(ExpiredSmsBrowserSeeder::TENANT))->soleValue('id');
        $customerId = $p->table('customers')->where('tenant_id', $tenantId)
            ->where('username', ExpiredSmsBrowserSeeder::USERNAME)->soleValue('id');
        /** @var object{id: string, tenant_id: string, conversation_id: string, customer_id: string} $t */
        $t = $p->table('tickets')->where('tenant_id', $tenantId)->where('customer_id', $customerId)
            ->where('number', ExpiredSmsBrowserSeeder::TICKET)->sole(['id', 'tenant_id', 'conversation_id', 'customer_id']);

        // a non-covering quiet window in the tenant's timezone, so the reengagement queues
        $this->withinTenant($t->tenant_id, function (): void {
            $nowAddis = now()->setTimezone('Africa/Addis_Ababa');
            app(SettingsRepository::class)->set('sms.quiet_hours', ['start' => $nowAddis->copy()->addHours(3)->format('H:i'), 'end' => $nowAddis->copy()->addHours(4)->format('H:i')]);
        });

        $p->transaction(function () use ($p, $t): void {
            // Reset only this scenario's rows before applying the case flags.
            $p->table('customer_identities')->where('tenant_id', $t->tenant_id)->where('customer_id', $t->customer_id)->where('type', 'phone')->delete();
            if ($this->option('phone')) {
                $p->table('customer_identities')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $t->tenant_id, 'customer_id' => $t->customer_id, 'channel' => 'sms', 'external_user_id' => 'exp-'.Str::random(6), 'type' => 'phone', 'value' => '+251900004820', 'source' => 'staff', 'metadata' => '{}']);
            }

            // an active gateway with a credential ref (GatewayAvailability::exists)
            $p->table('sms_messages')->where('tenant_id', $t->tenant_id)->where('ticket_id', $t->id)->where('event', 'window_reengagement')->delete();
            $p->table('sms_gateways')->where('tenant_id', $t->tenant_id)->where('name', 'Expired card fixture')->delete();
            if ($this->option('gateway')) {
                $p->table('sms_gateways')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $t->tenant_id, 'name' => 'Expired card fixture', 'driver' => 'http_generic', 'config' => '{}', 'credential_ref' => 'vault://sms/fixture/token/v1', 'active' => true, 'health' => 'healthy', 'circuit_state' => 'closed', 'is_fixture' => true]);
            }

            // a re-engagement already sent inside the 10-min window (EC-10)
            if ($this->option('duplicate')) {
                $p->table('sms_messages')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $t->tenant_id, 'customer_id' => $t->customer_id, 'ticket_id' => $t->id, 'conversation_id' => $t->conversation_id, 'event' => 'window_reengagement', 'language' => 'en', 'phone' => '+251900004820', 'rendered_body' => 'come back', 'state' => 'sent', 'lane' => 'sms-reengagement', 'segments' => 1]);
            }
        });

        $this->info('expired-card fixture ready in the expired SMS workspace');

        return self::SUCCESS;
    }
}
