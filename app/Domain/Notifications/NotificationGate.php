<?php

declare(strict_types=1);

namespace App\Domain\Notifications;

use App\Jobs\Notifications\AskAgain;
use App\Jobs\Notifications\SendNotice;
use App\Models\User;
use App\Support\Rbac\CapabilityMapProvider;
use App\Support\Tenancy\TenantContext;
use App\Support\Values\Scalar;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * The one gate every notice to a colleague passes (Doc 16 T-05, AC-06, REC-05): who decided what,
 * which channel is open, what is muted and what is mandated. Whoever has something to say names a
 * registered category, a person and the event it comes from; nobody else writes a bell row or
 * sends a mail or an SMS about work.
 *
 * Once per event, person and channel, whatever is delivered twice (C-09): the tables refuse the
 * second one. When the choices cannot be read the notice still lands in the app (fail-open): a
 * missed escalation costs more than an unwanted row.
 */
final class NotificationGate
{
    /** A bad hour of a system must not become five hundred mails: the rest waits in the bell. */
    private const EMAILS_AN_HOUR = 20;

    /** Kept out of the bell when it is off, and still stored: the view "mentions" is made of these rows (Doc 07 A-32). */
    private const ALWAYS_STORED = ['notify.inbox.mention'];

    public function __construct(
        private readonly Choices $choices,
        private readonly CapabilityMapProvider $maps,
        private readonly TenantContext $context,
    ) {}

    /** @param array<string, mixed> $facts ids and numbers, never what a customer wrote */
    public function tell(string $category, string $userId, string $eventId, array $facts = [], ?string $ticketId = null, ?string $conversationId = null): void
    {
        $family = Families::of($category);
        $plan = $this->plan($userId, $family);
        if ($plan['unknown'] ?? false) {
            AskAgain::dispatch($category, $userId, $eventId, $facts, $ticketId, $conversationId)->delay(60)->afterCommit();
        }

        if ($plan['in_app'] || in_array($category, self::ALWAYS_STORED, true)) {
            DB::table('inbox_notifications')->insertOrIgnore([
                'id' => (string) Str::uuid7(), 'tenant_id' => $this->context->tenantId(), 'user_id' => $userId, 'category' => $category,
                'ticket_id' => $ticketId, 'conversation_id' => $conversationId,
                'payload' => json_encode(['event_id' => $eventId] + ($plan['in_app'] ? [] : ['quiet' => true]) + $facts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ]);
        }
        foreach (['email', 'sms'] as $channel) {
            if (! $plan[$channel]) {
                continue;
            }
            $id = (string) Str::uuid7();
            $much = $channel === 'email' && $this->sentThisHour($userId) >= self::EMAILS_AN_HOUR;
            $new = DB::table('notification_deliveries')->insertOrIgnore([
                'id' => $id, 'tenant_id' => $this->context->tenantId(), 'user_id' => $userId, 'category' => $category, 'family' => $family, 'channel' => $channel, 'event_id' => $eventId,
                'state' => $much ? 'skipped' : 'waiting', 'reason' => $much ? 'too_many' : null,
                'payload' => json_encode((object) ($facts + array_filter(['ticket_id' => $ticketId, 'conversation_id' => $conversationId])), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ]);
            if ($new === 1 && ! $much) {
                SendNotice::dispatch($id)->afterCommit();
            }
        }
    }

    /**
     * Everybody who holds a right, but the people who already know.
     *
     * @param  array<string, mixed>  $facts
     * @param  list<string>  $except
     */
    public function tellHolders(string $permission, string $category, string $eventId, array $facts = [], array $except = []): void
    {
        foreach ($this->holders($permission, $except) as $user) {
            $this->tell($category, $user->identifier(), $eventId, $facts);
        }
    }

    /**
     * News that a machine sees again and again while it lasts: once a day for each thing it is about.
     *
     * @param  array<string, mixed>  $facts
     */
    public function tellHoldersOnceADay(string $permission, string $category, string $about, array $facts): void
    {
        $day = DB::scalar("SELECT to_char(clock_timestamp() AT TIME ZONE 'UTC', 'YYYY-MM-DD')");
        $event = Uuid::uuid5(Uuid::NAMESPACE_OID, implode('|', [$category, $about, Scalar::text($day)]))->toString();
        if (! DB::table('inbox_notifications')->where('category', $category)->whereRaw("payload->>'event_id' = ?", [$event])->exists()) {
            $this->tellHolders($permission, $category, $event, $facts);
        }
    }

    /**
     * Asked when it happens, through the one verdict: no kept list goes stale when a role changes.
     *
     * @param  list<string>  $except
     * @return list<User>
     */
    public function holders(string $permission, array $except = []): array
    {
        $holders = [];
        foreach (User::query()->whereNull('disabled_at')->whereNull('service_account_at')->get() as $user) {
            if (! in_array($user->identifier(), $except, true) && $this->maps->verdictFor($user, $permission)->allowed) {
                $holders[] = $user;
            }
        }

        return $holders;
    }

    /** @return array{in_app: bool, email: bool, sms: bool, unknown?: true} */
    private function plan(string $userId, string $family): array
    {
        try {
            // Inside a transaction a failed read would take the notice with it; its own savepoint does not.
            $cells = DB::transactionLevel() > 0 ? DB::transaction(fn (): array => $this->choices->now($userId, $family)) : $this->choices->now($userId, $family);
        } catch (Throwable $e) {
            Log::error('the choices about notices cannot be read: this one lands in the app', ['metric' => 'notifications.fail_open', 'family' => $family, 'exception' => $e::class]);

            return ['in_app' => true, 'email' => false, 'sms' => false, 'unknown' => true];
        }
        $goes = static fn (string $channel): bool => $cells[$channel]['on'] && ! $cells[$channel]['quiet'];

        return ['in_app' => $goes('in_app'), 'email' => $goes('email'), 'sms' => $goes('sms')];
    }

    private function sentThisHour(string $userId): int
    {
        return DB::table('notification_deliveries')->where('user_id', $userId)->where('channel', 'email')->where('state', '<>', 'skipped')
            ->whereRaw("created_at > clock_timestamp() - interval '1 hour'")->count();
    }
}
