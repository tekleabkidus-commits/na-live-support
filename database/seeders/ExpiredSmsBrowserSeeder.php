<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Inbox\ReadModels\ListProjector;
use App\Models\Conversation;
use App\Models\Customer;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ExpiredSmsBrowserSeeder extends Seeder
{
    public const TENANT = 'Fixture Expired SMS';

    public const USERNAME = '@fixture_expired_sms';

    public const TICKET = 14901;

    public function run(): void
    {
        $agent = app(BrowserFixtureSeeder::class)->authorizedScenarioAgent(self::TENANT, 'expired-sms@fixture.example');

        $ticketId = DB::transaction(function () use ($agent): string {
            $customer = Customer::query()->firstOrCreate(
                ['username' => self::USERNAME],
                ['display_name' => 'Expired SMS Customer', 'is_shell' => true, 'created_source' => 'telegram'],
            );
            $conversation = Conversation::query()->firstOrCreate([
                'channel' => 'telegram', 'channel_ref_id' => 'fixture_expired_sms_bot',
                'external_chat_id' => 'fixture-expired-sms', 'customer_id' => $customer->identifier(),
            ], ['state' => 'active']);
            $identity = [
                'tenant_id' => $agent->tenantId(), 'number' => self::TICKET,
                'conversation_id' => $conversation->identifier(), 'customer_id' => $customer->identifier(),
            ];
            $ticketId = DB::table('tickets')->where($identity)->value('id');
            if (! is_string($ticketId)) {
                $ticketId = (string) Str::uuid7();
                DB::table('tickets')->insert($identity + [
                    'id' => $ticketId, 'status' => 'open', 'source' => 'agent',
                    'priority' => 'normal', 'assignee_id' => $agent->identifier(),
                ]);
            }
            DB::table('conversations')->where('id', $conversation->identifier())->update([
                'open_ticket_id' => $ticketId, 'reply_window_state' => 'expired',
                'reply_window_expires_at' => now()->subHour(),
            ]);

            return $ticketId;
        });
        app(ListProjector::class)->recomputeTicket($ticketId);
    }
}
