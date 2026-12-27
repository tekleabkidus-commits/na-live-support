<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Conversations\Adapters\InboundSender;
use App\Domain\Customers\Identity\IdentityResolution;
use App\Domain\Inbox\ReadModels\ListProjector;
use App\Models\Conversation;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Doc 08 FR-01 in the inbox: three Telegram customers nobody on staff has named,
 * minted by the REAL resolver — one with a first and last name, one with only a
 * username, one with neither. Its own workspace, so no other spec's rows move.
 */
final class CustomerNameBrowserSeeder extends Seeder
{
    public const TENANT = 'Fixture Customer Names';

    public const EMAIL = 'customer-names@fixture.example';

    public function run(IdentityResolution $resolver, ListProjector $projector): void
    {
        $agent = app(BrowserFixtureSeeder::class)->authorizedScenarioAgent(self::TENANT, self::EMAIL);

        $senders = [
            15001 => new InboundSender('fixture-name-1', 'Abel Tesfaye', 'fixture_abel'),
            15002 => new InboundSender('fixture-name-2', 'telegram:fixture-name-2', 'fixture_nameless'),
            15003 => new InboundSender('fixture-name-3', 'telegram:fixture-name-3', null),
        ];
        foreach ($senders as $number => $sender) {
            $customerId = $resolver->resolveInbound('telegram', $sender)->customerId;
            // A retried run starts from "staff typed nothing" again.
            DB::table('customers')->where('id', $customerId)->update(['display_name' => null]);
            $projector->recomputeTicket($this->ticket($agent, $customerId, $sender->externalUserId, $number));
        }
    }

    private function ticket(User $agent, string $customerId, string $chatId, int $number): string
    {
        $conversation = Conversation::query()->firstOrCreate([
            'channel' => 'telegram', 'channel_ref_id' => 'fixture_names_bot',
            'external_chat_id' => $chatId, 'customer_id' => $customerId,
        ], ['state' => 'active']);

        $existing = DB::table('tickets')->where('number', $number)->value('id');
        if (is_string($existing)) {
            return $existing;
        }

        $ticketId = (string) Str::uuid7();
        DB::table('tickets')->insert([
            'id' => $ticketId, 'tenant_id' => $agent->tenantId(), 'number' => $number,
            'conversation_id' => $conversation->identifier(), 'customer_id' => $customerId,
            'status' => 'open', 'source' => 'agent', 'priority' => 'normal',
            'assignee_id' => $agent->identifier(),
        ]);
        DB::table('conversations')->where('id', $conversation->identifier())->update(['open_ticket_id' => $ticketId]);

        return $ticketId;
    }
}
