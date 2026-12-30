<?php

declare(strict_types=1);

/*
 * One act on a customer in a process and a database session of its own, for the tests of the merge (Doc 08).
 *
 *   php act-on-a-customer.php <act> <tenant> <json arguments>
 *
 * It prints one line of JSON. It can stand still at a named moment: it prints "standing" and stays there, or
 * goes on by itself when another session waits for this one ("until"); "waited" says whether one did.
 */

use App\Domain\Conversations\Adapters\InboundSender;
use App\Domain\Conversations\Adapters\NormalizedInbound;
use App\Domain\Conversations\Inbound\InboundPersister;
use App\Domain\Conversations\Messages\MessageKind;
use App\Domain\Customers\Identity\IdentityResolution;
use App\Domain\Customers\Identity\UnlinkIdentity;
use App\Domain\Customers\Merge\CustomerMerge;
use App\Domain\Customers\Rg\RgFlagService;
use App\Domain\Routing\Pipeline\RoutingPipeline;
use App\Domain\Tickets\Creation\CreateTicket;
use App\Domain\Tickets\Creation\NewTicket;
use App\Domain\Tickets\Creation\TicketSource;
use App\Domain\Tickets\Split\SplitTicket;
use App\Jobs\Conversations\NormalizeInbound;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Tenancy\ResolutionSource;
use App\Support\Tenancy\RlsSession;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

require __DIR__.'/../bootstrap.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $act, $tenantId, $json] = $argv;
/** @var array<string, string> $in */
$in = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
app(TenantContext::class)->bind($tenantId, ResolutionSource::Console);
app(RlsSession::class)->set($tenantId);

$waited = null;
$stand = static function () use ($in, &$waited): void {
    $session = DB::scalar('SELECT pg_backend_pid()');
    echo "standing\n";
    if (! isset($in['until'])) {
        sleep(60);
    }
    for ($i = 0, $waited = false; $i < 150 && ! $waited; $i++) {
        usleep(10_000);
        $waited = (bool) DB::connection('pgsql_platform')->scalar('SELECT EXISTS (SELECT 1 FROM pg_stat_activity WHERE ? = ANY (pg_blocking_pids(pid)))', [$session]);
    }
};
if (isset($in['stand_after_sql'])) {
    DB::listen(static function ($query) use ($in, $stand): void {
        static $stood = false;
        if (! $stood && str_contains($query->sql, $in['stand_after_sql'])) {
            $stood = true;
            $stand();
        }
    });
}

if (($in['stand_at'] ?? '') === 'committed') {
    // Before Laravel runs anything that waits for the COMMIT; its own event comes after that.
    Event::listen(static function (TransactionCommitting $event) use ($stand): void {
        $event->connection->getPdo()->commit();
        $stand();
    });
}

try {
    $result = match ($act) {
        'ticket' => ['id' => app(CreateTicket::class)->create(new NewTicket(Conversation::query()->findOrFail($in['chat']), TicketSource::Api))->identifier()],
        'split' => ['id' => app(SplitTicket::class)->split(Ticket::query()->findOrFail($in['ticket']), [$in['message']], User::query()->findOrFail($in['actor']))->identifier()],
        'route' => ['id' => app(RoutingPipeline::class)->route(Ticket::query()->findOrFail($in['ticket']), 'created')['record_id']],
        'ticket then chat' => DB::transaction(static function () use ($in): array {
            DB::table('tickets')->where('id', $in['ticket'])->update(['updated_at' => now()]);

            return ['id' => (string) DB::table('conversations')->where('id', $in['chat'])->update(['updated_at' => now()])];
        }),
        'profile then chat' => DB::transaction(static function () use ($in): array {
            DB::table('customers')->where('id', $in['customer'])->update(['updated_at' => now()]);

            return ['id' => (string) DB::table('conversations')->where('id', $in['chat'])->update(['updated_at' => now()])];
        }),
        'flag' => ['id' => app(RgFlagService::class)->set($in['customer'], 'fixture: asked for a limit', 'staff', $in['actor'])],
        'merge' => ['id' => app(CustomerMerge::class)->execute($in['survivor'], $in['merged'], [], 'fixture: second process', $in['actor'],
            static fn (string $chunk) => $chunk === ($in['stand_at'] ?? '') ? $stand() : null)],
        'unlink' => ['id' => app(UnlinkIdentity::class)->unlink($in['identity'], 'fixture: second process', $in['actor'])['new_customer_id']],
        'update' => (static function () use ($in): array {
            Queue::fake();
            app()->call([new NormalizeInbound('telegram', $in['bot'], $in['raw']), 'handle']);

            return ['id' => Message::query()->orderByDesc('id')->value('id')];
        })(),
        'message' => (static function () use ($in): array {
            $sender = new InboundSender(externalUserId: $in['user'], display: $in['name'] ?? 'Fixture', username: null);
            $inbound = new NormalizedInbound($in['user'], 'ext-'.uniqid(), $sender, MessageKind::Text, 'fixture', [], null, [], CarbonImmutable::now('UTC'), uniqid());
            $customerId = app(IdentityResolution::class)->resolveInbound('telegram', $sender)->customerId;
            $message = app(InboundPersister::class)->persist('telegram', $in['bot'], $inbound, $customerId);

            return ['id' => $message->identifier(), 'chat' => $message->conversation_id];
        })(),
    };
} catch (Throwable $e) {
    $result = ['error' => $e::class.': '.$e->getMessage()];
}

echo json_encode($result + ['waited' => $waited], JSON_THROW_ON_ERROR)."\n";
