<?php

declare(strict_types=1);

namespace Tests\Support\Telegram;

use App\Domain\Conversations\Adapters\AdapterRegistry;
use App\Domain\Conversations\Outbound\LaneWorker;
use App\Domain\Telegram\Bots\BotProvisioner;
use App\Domain\Telegram\Direct\MenuDesigner;
use App\Domain\Tickets\Transitions\TicketStatus;
use App\Domain\Tickets\Transitions\TicketTransitionService;
use App\Domain\Tickets\Transitions\TransitionContext;
use App\Jobs\Ai\ClassifyInboundMessage;
use App\Jobs\Automation\AutomationEventConsumer;
use App\Jobs\Conversations\ConfirmBatchTail;
use App\Jobs\Conversations\FetchInboundMedia;
use App\Jobs\Csat\CsatArmConsumer;
use App\Jobs\Inbox\ListProjectorConsumer;
use App\Jobs\OutboxConsumer;
use App\Jobs\Sla\SlaLifecycleConsumer;
use App\Jobs\Telegram\BotTurnConsumer;
use App\Jobs\Telegram\HandoffRequestedConsumer;
use App\Jobs\Telegram\WindowReopenConsumer;
use App\Jobs\Tickets\TicketReopenConsumer;
use App\Models\Conversation;
use App\Models\TelegramBot;
use App\Models\Ticket;
use App\Models\User;
use App\Providers\TelegramServiceProvider;
use App\Support\Events\ConsumerRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/**
 * One bot, one customer, and everything between them that production has: the webhook door, the
 * router, the save, the outbox events with the consumers ConsumerRegistry names for them, the lane,
 * the adapter. Only Telegram itself is mock-telegram.
 */
final class BotScene
{
    private const API = 'http://mock-telegram:8081';

    public const TOKEN = '8144038606:FAKECREDssssssssssssssssssssssssss';

    public const CHAT = 900000888;

    public const ACCOUNT = 'fixture-conn-scene';

    /** The consumers this story is about; the others index, count or push and answer nobody. */
    private const CONSUMERS = [
        TicketReopenConsumer::class, WindowReopenConsumer::class, ListProjectorConsumer::class, ClassifyInboundMessage::class,
        AutomationEventConsumer::class, SlaLifecycleConsumer::class, BotTurnConsumer::class, HandoffRequestedConsumer::class, CsatArmConsumer::class,
    ];

    private int $updates = 950_000_000;

    private int $texts = 71_000;

    private int $presses = 0;

    /** @var array<string, true> events that already ran */
    private array $ran = [];

    private function __construct(
        public readonly TelegramBot $bot,
        private readonly string $key,
        private readonly string $secret,
        private readonly HearingApi $telegram,
    ) {}

    public static function open(string $mode): self
    {
        config(['telegram.api_base' => self::API, 'telegram.webhook_base' => 'https://dev.fixture.example']);
        foreach ([\App\Domain\Telegram\Api\TelegramBotApi::class, \App\Domain\Telegram\Api\TelegramApi::class, AdapterRegistry::class,
            \App\Domain\Conversations\Inbound\InboundAuthorResolvers::class, \App\Domain\Conversations\Media\SourceUrlResolvers::class] as $singleton) {
            app()->forgetInstance($singleton);
        }
        $telegram = new HearingApi(app(\App\Domain\Telegram\Api\TelegramBotApi::class));
        app()->instance(\App\Domain\Telegram\Api\TelegramApi::class, $telegram);
        (new TelegramServiceProvider(app()))->boot();
        Cache::flush();
        Queue::fake([ConfirmBatchTail::class, FetchInboundMedia::class]);
        // No provider to ask: the AI is off, as in the live system. Every classification says so.
        config(['ai.default_routing.fast' => [], 'ai.default_routing.strong' => []]);

        bindTenant(activateTenant(createTenant()));
        $result = app(BotProvisioner::class)->register(self::TOKEN, $mode);
        $hook = collect($telegram->calls)->firstWhere('method', 'setWebhook');

        $scene = new self($result['bot'], Str::afterLast($result['webhook_url'], '/'), $hook['params']['secret_token'], $telegram);
        DB::table('telegram_business_connections')->insert([
            'id' => (string) Str::uuid7(), 'tenant_id' => $scene->bot->tenant_id, 'bot_id' => $scene->bot->id,
            'connection_id' => self::ACCOUNT, 'account_user_id' => 900000100, 'account_name' => 'Fixture Account',
            'user_chat_id' => 900000100, 'state' => 'active', 'can_reply' => true, 'confirmed_at' => DB::raw('clock_timestamp()'),
        ]);

        return $scene;
    }

    /** @param array<string, string> $texts template key → text */
    public function templates(array $texts, string $language = 'en'): self
    {
        foreach ($texts as $key => $body) {
            DB::table('telegram_templates')->insert([
                'id' => (string) Str::uuid7(), 'tenant_id' => $this->bot->tenant_id, 'bot_id' => $this->bot->id,
                'language' => $language, 'template_key' => $key, 'body' => $body,
            ]);
        }

        return $this;
    }

    /** @param list<array{row: int, buttons: list<array<string, string>>}> $definition */
    public function menu(array $definition, string $language = 'en'): string
    {
        $id = DB::table('telegram_menus')->where('bot_id', $this->bot->id)->where('language', $language)->value('id');
        if (! is_string($id)) {
            $id = (string) Str::uuid7();
            DB::table('telegram_menus')->insert(['id' => $id, 'tenant_id' => $this->bot->tenant_id, 'bot_id' => $this->bot->id, 'language' => $language]);
        }
        app(MenuDesigner::class)->publish($id, (string) User::factory()->create()->getKey(), $definition);

        return $id;
    }

    public function target(string $key, string $type, ?string $ref = null): self
    {
        app(MenuDesigner::class)->bindTarget($this->bot->id, $key, $type, $ref);

        return $this;
    }

    /**
     * The customer writes. Business line when the bot has a support account in play.
     *
     * @param  array<string, mixed>  $more  Telegram fields: photo, reply_to_message…
     * @return array<string, mixed> the update, to deliver it again
     */
    public function says(string $text, bool $business = false, array $more = [], int $chat = self::CHAT): array
    {
        $update = $this->written($text, $business, $more, $chat);
        $this->deliver($update);

        return $update;
    }

    /** The message is stored, and the queue lost its jobs. The relay did run. */
    public function loses(string $text): void
    {
        $this->receive($this->written($text, false, [], self::CHAT));
        foreach (DB::table('outbox')->where('name', 'message.received')->get(['event_id', 'tenant_id', 'name', 'schema_version', 'payload', 'causation_id']) as $row) {
            $this->ran[$row->event_id] = true;
            $this->publish($row);
        }
    }

    /** Several messages arrive before the first job runs. */
    public function saysAtOnce(string ...$texts): void
    {
        foreach ($texts as $text) {
            $this->receive($this->written($text, false, [], self::CHAT));
        }
        $this->settle();
    }

    /**
     * @param  array<string, mixed>  $more
     * @return array<string, mixed>
     */
    private function written(string $text, bool $business, array $more, int $chat): array
    {
        $message = ($text === '' ? [] : ['text' => $text]) + $more + [
            'message_id' => ++$this->texts, 'date' => 1754700000,
            'from' => ['id' => $chat, 'is_bot' => false, 'first_name' => 'Fixture', 'last_name' => 'Player'],
            'chat' => ['id' => $chat, 'type' => 'private', 'first_name' => 'Fixture', 'last_name' => 'Player'],
        ];

        return ['update_id' => ++$this->updates] + ($business
            ? ['business_message' => $message + ['business_connection_id' => self::ACCOUNT]]
            : ['message' => $message]);
    }

    /**
     * The customer presses the button with this text on the newest message that has buttons.
     *
     * @return array<string, mixed> the update
     */
    public function presses(string $label): array
    {
        foreach (array_reverse($this->sent()) as $send) {
            foreach ($send['reply_markup']['inline_keyboard'] ?? [] as $row) {
                foreach ($row as $button) {
                    if ($button['text'] === $label) {
                        return $this->pressesData($button['callback_data'], (int) $send['_id']);
                    }
                }
            }
        }

        throw new \RuntimeException("no button '{$label}' was sent");
    }

    /** @return array<string, mixed> the update */
    public function pressesData(string $data, int $messageId, int $chat = self::CHAT): array
    {
        $update = ['update_id' => ++$this->updates, 'callback_query' => [
            'id' => 'press-'.(++$this->presses),
            'from' => ['id' => $chat, 'is_bot' => false, 'first_name' => 'Fixture'],
            'message' => ['message_id' => $messageId, 'chat' => ['id' => $chat, 'type' => 'private']],
            'data' => $data,
        ]];
        $this->deliver($update);

        return $update;
    }

    /** @param array<string, mixed> $update */
    public function deliver(array $update): void
    {
        $this->receive($update);
        $this->settle();
    }

    /** @param array<string, mixed> $update */
    private function receive(array $update): void
    {
        test()->postJson('/api/webhooks/telegram/'.$this->key, $update, ['X-Telegram-Bot-Api-Secret-Token' => $this->secret])->assertStatus(202);
        bindTenant($this->bot->tenant_id);
    }

    /** Every published event through its consumers, then the lane until it is empty. */
    public function settle(): void
    {
        do {
            $rows = DB::table('outbox')->whereNotIn('event_id', array_keys($this->ran))->orderBy('id')->get(['event_id', 'tenant_id', 'name', 'schema_version', 'payload', 'causation_id']);
            foreach ($rows as $row) {
                $this->ran[$row->event_id] = true;
                $this->publish($row);
                $this->consume($row->event_id, $row->name);
            }
        } while ($rows->isNotEmpty());

        for ($i = 0; $i < 20 && app(LaneWorker::class)->processOnce(CarbonImmutable::now('UTC')) > 0; $i++) {
            DB::table('outbox')->whereIn('name', ['message.sent'])->pluck('event_id')->each(fn (string $id): bool => $this->ran[$id] = true);
            $this->freshSendBudget();
        }
        bindTenant($this->bot->tenant_id);
    }

    /** A person ends the ticket, and what follows from that runs (the survey too). */
    public function resolve(Ticket $ticket): void
    {
        $agent = grantPermissions(User::factory()->create(), ['tickets.status.change'], 'Fixture Resolver '.$ticket->number.Str::random(4));
        $service = app(TicketTransitionService::class);
        foreach (['open', 'resolved'] as $state) {
            $service->transition($ticket->refresh(), TicketStatus::from($state), TransitionContext::staff($agent));
        }
        $this->settle();
    }

    /** The lane sends one message a second to a chat (FR-20); a story does not wait for that. */
    private function freshSendBudget(): void
    {
        $tenant = $this->bot->tenant_id;
        foreach (Conversation::query()->where('channel_ref_id', $this->bot->id)->pluck('external_chat_id') as $chat) {
            app('redis')->connection('volatile')->command('del', ["t:{$tenant}:tg-rate:bot:{$this->bot->id}", "t:{$tenant}:tg-rate:chat:{$this->bot->id}:{$chat}"]);
        }
    }

    /** The queue delivers an event a second time (C-09). */
    public function redeliver(string $name): void
    {
        foreach (DB::table('events')->where('name', $name)->orderBy('occurred_at')->pluck('id') as $eventId) {
            $this->consume($eventId, $name);
        }
        $this->settle();
    }

    /** @return list<array<string, mixed>> what Telegram was asked to show, in order; `_id` is the number it got */
    public function sent(): array
    {
        $sends = array_filter($this->telegram->calls, static fn (array $call): bool => $call['method'] === 'sendMessage');

        return array_values(array_map(static fn (array $call): array => $call['params'] + ['_id' => $call['result']['message_id']], $sends));
    }

    /** @return list<string> */
    public function sentTexts(): array
    {
        return array_column($this->sent(), 'text');
    }

    /** @return list<string> every method Telegram was asked, in order */
    public function asked(): array
    {
        return array_column($this->telegram->calls, 'method');
    }

    /** @return list<array<string, mixed>> */
    public function calls(string $method): array
    {
        return array_values(array_column(array_filter($this->telegram->calls, static fn (array $call): bool => $call['method'] === $method), 'params'));
    }

    public function conversation(int $chat = self::CHAT): Conversation
    {
        return Conversation::query()->where('channel_ref_id', $this->bot->id)->where('external_chat_id', (string) $chat)->sole();
    }

    public function mark(string $text): ?array
    {
        $meta = DB::table('messages')->where('direction', 'in')->where('body', $text)->orderByDesc('created_at')->value('channel_meta');

        return json_decode((string) $meta, true)['self_service'] ?? null;
    }

    private function publish(object $row): void
    {
        DB::table('events')->insertOrIgnore([
            'id' => $row->event_id, 'tenant_id' => $row->tenant_id, 'name' => $row->name,
            'schema_version' => $row->schema_version, 'payload' => $row->payload, 'causation_id' => $row->causation_id,
        ]);
    }

    private function consume(string $eventId, string $name): void
    {
        foreach (ConsumerRegistry::consumersFor($name) as $class) {
            if (in_array($class, self::CONSUMERS, true)) {
                /** @var OutboxConsumer $job */
                $job = new $class($eventId);
                app()->call([$job, 'handle']);
                bindTenant($this->bot->tenant_id);
            }
        }
    }
}
