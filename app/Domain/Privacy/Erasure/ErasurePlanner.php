<?php

declare(strict_types=1);

namespace App\Domain\Privacy\Erasure;

use App\Domain\Audit\Holds\HoldMatcher;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDOException;
use Throwable;

/**
 * What one request would erase, what stays, and what stands in its way (Doc 17 FR-15, FR-16).
 * It reads only, as the bound company.
 *
 * @phpstan-import-type Plan from ErasureScope
 *
 * @phpstan-type Request object{id: string, customer_id: string, scope: string, conversation_ids: string|null, merged_scope: string|null, hold_decision: string|null, retained: string|null, status: string}
 * @phpstan-type Hold array{id: string, whole: bool, scope: string, object: string|null, reason: string|null, conversations: int}
 * @phpstan-type Family array{customer: string, survivor: string, members: list<string>}
 */
final class ErasurePlanner
{
    public const OPEN = ['new', 'open', 'pending_customer', 'pending_internal', 'escalated'];

    /** Everything that stays, with a reason in writing (BR-03). `legal` = kept because a law or a duty asks for it. */
    public const KEPT = ['held_records' => 'legal', 'held_addresses' => 'legal', 'other_profiles' => 'record', 'opt_outs' => 'legal', 'audit_entries' => 'legal', 'ticket_shells' => 'record', 'reports' => 'record'];

    public function __construct(private readonly TenantContext $context, private readonly ErasureHooks $hooks) {}

    /**
     * The customer with every profile that was merged into the same person (EC-04).
     *
     * @return Family
     */
    public function family(string $customerId): array
    {
        /** @var list<object{id: string, survivor: string}> $rows */
        $rows = DB::select('
            WITH RECURSIVE up AS (
                SELECT id, merged_into_id, 0 AS hop FROM customers WHERE id = ?
                UNION ALL SELECT c.id, c.merged_into_id, up.hop + 1 FROM up JOIN customers c ON c.id = up.merged_into_id WHERE up.hop < 20
            ), top AS (SELECT id FROM up ORDER BY hop DESC LIMIT 1), down AS (
                SELECT id, 0 AS hop FROM top
                UNION ALL SELECT c.id, down.hop + 1 FROM down JOIN customers c ON c.merged_into_id = down.id WHERE down.hop < 20
            )
            SELECT DISTINCT down.id, (SELECT id FROM top) AS survivor FROM down ORDER BY down.id', [$customerId]);

        return ['customer' => $customerId, 'survivor' => $rows[0]->survivor ?? $customerId, 'members' => array_column($rows, 'id')];
    }

    /**
     * @param  Request  $request
     * @return Plan
     */
    public function plan(object $request): array
    {
        $family = $this->family($request->customer_id);
        $full = $request->scope === 'full';
        // Only a profile that was merged away can stand alone; the one it went into is the whole person.
        $alone = $full && $request->merged_scope === 'record_only' && $family['survivor'] !== $request->customer_id;
        $customers = $alone ? [$request->customer_id] : $family['members'];
        /** @var list<string> $chosen */
        $chosen = $full ? [] : json_decode((string) $request->conversation_ids, true);
        /** @var list<object{id: string, held: bool, channel: string, ref: string, chat: string}> $rows */
        $rows = DB::select('SELECT c.id, '.HoldMatcher::conversation('c').' AS held, c.channel, c.channel_ref_id AS ref, c.external_chat_id AS chat FROM conversations c
            WHERE c.customer_id = ANY(?::uuid[]) AND (? OR c.id = ANY(?::uuid[])) ORDER BY c.id', ['{'.implode(',', $customers).'}', $full, '{'.implode(',', $chosen).'}']);
        // A chat that was kept for a hold gave its address away then; the earlier request has it.
        $earlier = $full ? $this->addressesKept($customers) : [];
        $chats = [];
        foreach ($full ? $rows : [] as $c) {
            $address = str_starts_with($c->chat, 'erased:') ? $earlier[$c->id] ?? null : $c->chat;
            if ($address !== null) {
                $chats[] = ['channel' => $c->channel, 'ref' => $c->ref, 'chat' => $address, 'held' => $c->held];
            }
        }
        /** @var list<string> $phones */
        $phones = ! $full ? [] : DB::table('customer_identities')->whereIn('customer_id', $customers)->where('type', 'phone')->pluck('value')
            ->merge(DB::table('customers')->whereIn('id', $customers)->whereNotNull('phone')->pluck('phone'))->unique()->values()->all();
        $before = DB::scalar('SELECT clock_timestamp()::text');

        return [
            'customers' => $customers,
            'conversations' => array_column(array_filter($rows, static fn (object $c): bool => ! $c->held), 'id'),
            'held' => array_column(array_filter($rows, static fn (object $c): bool => $c->held), 'id'),
            'full' => $full,
            'before' => $full || ! is_string($before) ? null : $before,
            'label' => $this->label(),
            'phones' => $phones,
            'chats' => $chats,
        ];
    }

    /**
     * The plan of a request that is being carried out, with what has come since: a chat that began
     * after the approval, a number that was added, a hold. What the plan knew already stays in it,
     * because the rows that said it may be gone.
     *
     * @param  Request  $request
     * @param  Plan  $plan
     * @return Plan
     */
    public function refresh(object $request, array $plan): array
    {
        $now = $this->plan($request);
        $held = array_values(array_unique([...$plan['held'], ...$now['held']]));
        $chats = [];
        foreach ([...$plan['chats'] ?? [], ...$now['chats'] ?? []] as $chat) {
            $key = $chat['channel'].'|'.$chat['ref'].'|'.$chat['chat'];
            $chats[$key] = ['held' => $chat['held'] || ($chats[$key]['held'] ?? false)] + $chat;
        }

        return [
            'customers' => array_values(array_unique([...$plan['customers'], ...$now['customers']])),
            'conversations' => array_values(array_diff(array_unique([...$plan['conversations'], ...$now['conversations']]), $held)),
            'held' => $held,
            'phones' => array_values(array_unique([...$plan['phones'] ?? [], ...$now['phones'] ?? []])),
            'chats' => array_values($chats),
        ] + $plan;
    }

    /**
     * What a person who looks at the review agrees to. When it changes, they have to look again:
     * one person must not widen what the other one has approved (FR-15, SEC-04).
     *
     * @param  Request  $request
     * @param  Plan  $plan
     */
    public function digest(object $request, array $plan): string
    {
        $sorted = static function (array $ids): array {
            sort($ids);

            return $ids;
        };
        $decision = $request->hold_decision === null ? null : array_diff_key((array) json_decode($request->hold_decision, true), ['addresses' => 1]);

        return hash('sha256', json_encode([$request->scope, $sorted($plan['customers']), $sorted($plan['conversations']), $sorted($plan['held']), $request->retained, $decision], JSON_THROW_ON_ERROR));
    }

    /**
     * @param  list<string>  $customers
     * @return array<string, string> conversation => the address it had
     */
    private function addressesKept(array $customers): array
    {
        /** @var list<object{id: string, chat: string}> $rows */
        $rows = DB::select("SELECT a->>'id' AS id, a->>'external_chat_id' AS chat FROM erasure_requests r CROSS JOIN LATERAL jsonb_array_elements(r.hold_decision->'addresses') a
            WHERE r.customer_id = ANY(?::uuid[]) AND jsonb_typeof(r.hold_decision->'addresses') = 'array'", ['{'.implode(',', $customers).'}']);

        return array_column($rows, 'chat', 'id');
    }

    /** @param Plan $plan */
    public function scope(array $plan): ErasureScope
    {
        return new ErasureScope($this->context->tenantId(), $plan, DB::connection());
    }

    /**
     * @param  Plan  $plan
     * @return array<string, int|null> class => how much would go; null when the service that knows it does not answer
     */
    public function counts(array $plan): array
    {
        $scope = $this->scope($plan);
        $counts = [];
        foreach ($this->hooks->all() as $hook) {
            foreach ($this->count($hook, $scope) as $class => $count) {
                $counts[$class] = $count === null ? null : ($counts[$class] ?? 0) + $count;
            }
        }

        return $counts;
    }

    /** @return array<string, int|null> */
    private function count(ErasureHook $hook, ErasureScope $scope): array
    {
        try {
            return $hook->count($scope);
        } catch (Throwable $e) {
            if (! $hook instanceof CountsOutside || $e instanceof PDOException) {
                throw $e;
            }
            Log::warning('an erasure review could not count everything', ['metric' => 'privacy.erasure_count_unknown', 'stage' => $hook->stage(), 'exception' => $e::class]);

            return array_fill_keys($hook->outside(), null) + $hook->countInside($scope);
        }
    }

    /**
     * @param  Plan  $plan
     * @return list<array{id: string, number: int, status: string}> they must be finished first (FR-16)
     */
    public function openTickets(array $plan): array
    {
        /** @var list<array{id: string, number: int, status: string}> */
        return DB::table('tickets')->whereIn('status', self::OPEN)
            ->when($plan['before'] !== null, static fn (Builder $q): Builder => $q->where('created_at', '<=', $plan['before']))
            ->where(static fn (Builder $q): Builder => $q->whereIn('conversation_id', [...$plan['conversations'], ...$plan['held']])->when($plan['full'], static fn (Builder $w): Builder => $w->orWhereIn('customer_id', $plan['customers'])))
            ->orderBy('number')->limit(100)->get(['id', 'number', 'status'])->map(static fn (object $t): array => (array) $t)->all();
    }

    /**
     * The legal holds that forbid a part of it (EC-05). A hold on the whole customer or company
     * leaves nothing to erase; one on a ticket or a conversation leaves the rest.
     *
     * @param  Plan  $plan
     * @return list<Hold>
     */
    public function holds(array $plan): array
    {
        $customers = '{'.implode(',', $plan['customers']).'}';
        $conversations = '{'.implode(',', [...$plan['conversations'], ...$plan['held']]).'}';
        /** @var list<object{id: string, scope: string, object_type: string|null, object_label: string|null, reason: string, conversations: int}> $rows */
        $rows = DB::select('
            SELECT h.id, h.scope, h.object_type, h.object_label, h.reason,
                   (SELECT count(*) FROM conversations c WHERE c.id = ANY(?::uuid[]) AND '.HoldMatcher::conversationCovered('c').") AS conversations
            FROM audit_holds h
            WHERE h.released_at IS NULL AND (h.scope = 'tenant' OR (h.scope = 'object' AND (
                (h.object_type = 'customer' AND h.object_id = ANY(?::uuid[]))
                OR (h.object_type = 'conversation' AND h.object_id = ANY(?::uuid[]))
                OR (h.object_type = 'ticket' AND EXISTS (SELECT 1 FROM tickets t WHERE t.id = h.object_id AND t.conversation_id = ANY(?::uuid[]))))))
            ORDER BY h.id", [$conversations, $customers, $conversations, $conversations]);
        $holds = array_map(static fn (object $h): array => [
            'id' => $h->id, 'whole' => $h->scope === 'tenant' || $h->object_type === 'customer', 'scope' => $h->object_type ?? $h->scope, 'object' => $h->object_label, 'reason' => $h->reason, 'conversations' => $h->conversations,
        ], $rows);
        // A conversation can carry the mark itself (Doc 04 EC-09), without a hold in the list.
        $marked = DB::table('conversations')->whereIn('id', [...$plan['conversations'], ...$plan['held']])->where('legal_hold', true)->count();
        if ($marked > 0) {
            $holds[] = ['id' => 'mark', 'whole' => false, 'scope' => 'conversation', 'object' => null, 'reason' => null, 'conversations' => $marked];
        }

        return $holds;
    }

    /**
     * Holds that nobody has decided about.
     *
     * @param  list<Hold>  $holds
     * @return list<Hold>
     */
    public static function undecided(array $holds, ?string $decision): array
    {
        $decided = $decision === null ? null : json_decode($decision, true);
        $known = is_array($decided) && ($decided['decision'] ?? null) === 'keep_held' && is_array($decided['holds'] ?? null) ? array_column($decided['holds'], 'id') : [];

        return array_values(array_filter($holds, static fn (array $h): bool => $h['whole'] || ! in_array($h['id'], $known, true)));
    }

    /**
     * What stays, and why.
     *
     * @param  Plan  $plan
     * @return list<array{key: string, kind: string, count: int|null, text: string}>
     */
    public function kept(array $plan, ?string $retained): array
    {
        /** @var array<string, string> $edited */
        $edited = $retained === null ? [] : json_decode($retained, true);
        $scope = $this->scope($plan);
        $counts = [
            'held_records' => count($plan['held']),
            'held_addresses' => $plan['full'] ? count(array_filter($plan['chats'] ?? [], static fn (array $c): bool => $c['held'])) : 0,
            'other_profiles' => $plan['full'] ? count(array_diff($this->family($plan['customers'][0])['members'], $plan['customers'])) : 0,
            'opt_outs' => $plan['phones'] ?? [] ? DB::table('sms_optouts')->whereIn('phone', $plan['phones'])->count() : 0,
            'audit_entries' => DB::table('audit_log')->where('entity', 'customer')->whereIn('entity_id', $plan['customers'])->count(),
            'ticket_shells' => self::number(DB::scalar("SELECT count(*) FROM tickets t WHERE {$scope->tickets('t.id')}")),
            'reports' => null,
        ];
        $kept = [];
        foreach (self::KEPT as $key => $kind) {
            if ($counts[$key] !== 0 && ($plan['full'] || ! in_array($key, ['opt_outs'], true))) {
                $kept[] = ['key' => $key, 'kind' => $kind, 'count' => $counts[$key], 'text' => $edited[$key] ?? (string) __('privacy.kept.'.$key.'.reason')];
            }
        }

        return $kept;
    }

    private static function number(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    /** "Erased customer" in the company's own language: it is written into the rows that keep a name. */
    private function label(): string
    {
        $language = DB::table('tenants')->where('id', $this->context->tenantId())->value('default_language_code');

        return (string) __('audit.erased_customer', [], is_string($language) ? $language : 'en');
    }
}
