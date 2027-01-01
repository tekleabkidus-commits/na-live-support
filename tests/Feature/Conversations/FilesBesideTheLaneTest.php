<?php

declare(strict_types=1);

use App\Domain\Conversations\Adapters\AdapterRegistry;
use App\Domain\Conversations\Adapters\Capabilities;
use App\Domain\Conversations\Adapters\ReplyWindow;
use App\Domain\Conversations\Outbound\ComposeOutbound;
use App\Domain\Conversations\Outbound\FileSends;
use App\Domain\Conversations\Outbound\LaneWorker;
use App\Domain\Conversations\Outbound\OutboundLanes;
use App\Domain\Conversations\Outbound\SendingReconciler;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\Adapters\FakeChannelAdapter;

/*
|--------------------------------------------------------------------------
| Doc 04 NFR-02 / FR-15, ADR 0083 — a file on its way holds up its own chat, and no other
|--------------------------------------------------------------------------
*/

/** One more chat of the same bot. */
function besideChat(Conversation $like, string $chat): Conversation
{
    $customer = (string) Str::uuid7();
    DB::table('customers')->insert(['id' => $customer, 'tenant_id' => $like->getAttribute('tenant_id'), 'created_source' => 'telegram', 'language' => 'en']);

    return Conversation::query()->create(['customer_id' => $customer, 'channel' => 'telegram', 'channel_ref_id' => $like->channel_ref_id, 'external_chat_id' => $chat]);
}

/** A reply with a file that stands in the store and was scanned, as the send door leaves it. */
function besideFile(Conversation $chat, string $caption): Message
{
    $key = 't/'.$chat->getAttribute('tenant_id').'/fixture-'.Str::random(8).'.pdf';
    Storage::disk('media')->put($key, '[FIXTURE] a file');

    $message = app(ComposeOutbound::class)->compose($chat, 'system', null, 'text', $caption);
    DB::table('messages')->where('id', $message->identifier())->update(['kind' => 'document', 'media' => json_encode([
        ['storage_key' => $key, 'mime' => 'application/pdf', 'bytes' => 16, 'scan_status' => 'clean', 'name' => 'receipt.pdf'],
    ])]);

    return $message->refresh();
}

/** Takes every file and sends none: the test does the second half itself. */
/** @return FileSends&object{taken: list<array{string, ?string}>} */
function besideNobody(int $room): FileSends
{
    return new class($room) implements FileSends
    {
        /** @var list<array{string, ?string}> */
        public array $taken = [];

        public function __construct(private readonly int $room) {}

        public function free(): bool
        {
            return count($this->taken) < $this->room;
        }

        public function start(Message $message, CarbonImmutable $now, ?CarbonImmutable $before): bool
        {
            $this->taken[] = [$message->identifier(), $before?->toIso8601String()];

            return true;
        }
    };
}

it('the real programs: while a large file goes up to one customer, another one has the answer at once, and the same chat keeps its order', function (): void {
    [$tenant] = laneTenant(8144039021, '8144039021:FAKECREDuuuuuuuuuuuuuuuuuuuuuuuuuuuu');
    DB::connection('pgsql')->beginTransaction();
    bindTenant($tenant);
    $slow = Conversation::query()->sole();
    besideFile($slow, 'the large file');
    app(ComposeOutbound::class)->compose($slow, 'system', null, 'text', 'behind the file');
    $other = app(ComposeOutbound::class)->compose(besideChat($slow, '8144039022'), 'system', null, 'text', 'to another customer')->identifier();
    commitFixtures();

    $calls = (string) tempnam(sys_get_temp_dir(), 'calls');
    $telegram = new Process(['php', '-S', '127.0.0.1:18443', base_path('tests/Support/Telegram/slow-files.php')], env: ['PHP_CLI_SERVER_WORKERS' => '4', 'UPLOAD_SECONDS' => '5', 'CALLS' => $calls], timeout: 60);
    $telegram->start();
    $telegram->waitUntil(static fn (string $type, string $words): bool => str_contains($words, 'started'));
    $worker = startLaneProcess(['lanes:work', '--tenant='.$tenant->identifier()], ['TELEGRAM_API_BASE' => 'http://127.0.0.1:18443', 'TELEGRAM_EGRESS_PROXY' => '']);
    $said = static fn (): array => array_map(static fn (string $line): array => (array) json_decode($line, true), file($calls, FILE_IGNORE_NEW_LINES) ?: []);

    try {
        eventually(static fn (): bool => in_array('behind the file', array_column($said(), 'says'), true), 'all four replies are out', $worker);
        $order = array_column($said(), 'at', 'says');
        expect(array_keys($order))->toBe(['reply from bot 8144039021', 'to another customer', 'the large file', 'behind the file'])
            ->and($order['to another customer'] - $order['reply from bot 8144039021'])->toBeLessThan(2.0, 'NFR-02: two seconds')
            ->and(laneDeliveryState($tenant, $other))->toBe('sent');

        // Told to stop while a file goes up: it waits for it, and the answer is written down.
        DB::connection('pgsql')->beginTransaction();
        bindTenant($tenant);
        $last = besideFile($slow->refresh(), 'the last file')->identifier();
        commitFixtures();
        eventually(static fn (): bool => laneDeliveryState($tenant, $last) === 'sending', 'the last file is on its way', $worker);
        $worker->signal(SIGTERM);
        expect($worker->wait())->toBe(0)
            ->and(laneDeliveryState($tenant, $last))->toBe('sent');
    } finally {
        $worker->stop(10);
        $telegram->stop(1);
        @unlink($calls);
        forgetLaneTenants([$tenant]);
    }
});

it('a file is handed over in its turn: its chat waits behind it, the others go on; without room it waits its turn', function (): void {
    [$tenant, $chats] = besideScene(3);
    $files = [besideFile($chats[0], 'one'), besideFile($chats[1], 'two')];
    $behind = app(ComposeOutbound::class)->compose($chats[0], 'system', null, 'text', 'behind one');
    $text = app(ComposeOutbound::class)->compose($chats[2], 'system', null, 'text', 'a text');
    bindTenant($tenant);
    $state = static fn (Message $message): string => (string) $message->refresh()->delivery_state;
    $worker = app(LaneWorker::class);
    $beside = besideNobody(room: 1);

    $worker->processOnce(CarbonImmutable::now('UTC'), files: $beside);
    $worker->processOnce(CarbonImmutable::now('UTC'), files: $beside);
    $first = $beside->taken[0][0];
    [$mine, $waits] = $first === $files[0]->identifier() ? $files : array_reverse($files);
    expect($beside->taken)->toBe([[$first, null]])
        ->and($state($mine))->toBe('sending')
        ->and($state($waits))->toBe('queued', 'there was no room for a second one')
        ->and($state($behind))->toBe('queued')
        ->and($state($text))->toBe('sent');

    expect($worker->finishSend($first, CarbonImmutable::now('UTC'), null))->toBeTrue()
        ->and($state($mine))->toBe('sent')
        ->and(app(OutboundLanes::class)->entries((string) $mine->conversation_id))->not->toContain($first)
        ->and($worker->finishSend($first, CarbonImmutable::now('UTC'), null))->toBeFalse('a second process sent it again');
});

it('a file counts as left behind later than a text, and its process does not begin a send that is old by then', function (): void {
    [$tenant, $chats] = besideScene(2);
    $file = besideFile($chats[0], 'one');
    $text = app(ComposeOutbound::class)->compose($chats[1], 'system', null, 'text', 'a text');
    bindTenant($tenant);
    $age = static fn (int $seconds) => DB::table('messages')->whereIn('id', [$file->identifier(), $text->identifier()])
        ->update(['delivery_state' => 'sending', 'updated_at' => DB::raw("clock_timestamp() - interval '{$seconds} seconds'")]);

    $age(61);
    app(SendingReconciler::class)->reconcile(CarbonImmutable::now('UTC'));
    expect($text->refresh()->delivery_state)->not->toBe('sending')
        ->and($file->refresh()->delivery_state)->toBe('sending', 'its upload may still be running')
        ->and(app(LaneWorker::class)->finishSend($file->identifier(), CarbonImmutable::now('UTC'), null))->toBeFalse();

    $age(121);
    app(SendingReconciler::class)->reconcile(CarbonImmutable::now('UTC'));
    expect($file->refresh()->delivery_state)->not->toBe('sending');
});

/** @return array{0: Tenant, 1: list<Conversation>} a company with so many chats on a channel that takes everything */
function besideScene(int $chats): array
{
    $tenant = createTenant();
    bindTenant($tenant);
    app(AdapterRegistry::class)->register('besidechan', new FakeChannelAdapter(new Capabilities(4096, ['document'], false, false, false, false, ReplyWindow::none())), 'webchat-in', 'webchat-out');
    $made = [];
    foreach (range(1, $chats) as $n) {
        $customer = (string) Str::uuid7();
        DB::table('customers')->insert(['id' => $customer, 'tenant_id' => $tenant->identifier(), 'created_source' => 'staff', 'language' => 'en']);
        $made[] = Conversation::query()->create(['customer_id' => $customer, 'channel' => 'besidechan', 'channel_ref_id' => 'beside', 'external_chat_id' => 'beside-'.$n.Str::random(6)]);
    }

    return [$tenant, $made];
}
