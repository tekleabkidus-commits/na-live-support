<?php

declare(strict_types=1);

namespace App\Domain\Macros;

use App\Domain\Tickets\Storage\TicketScope;
use App\Models\User;
use App\Support\Events\EventPublisher;
use App\Support\Rbac\CapabilityMapProvider;
use App\Support\Rbac\Scopes\MembershipSource;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Doc 12 FR-16 / B12-S03 (THE BINDING SEAM) — the palette CONTRACT's data:
 *
 *   - `/` search across scopes, PERSONAL FIRST (the drawn law), fuzzy
 *     (letters match anywhere in the name), one list with the kind tag;
 *   - preview = LIVE resolution against THIS ticket through the ONE resolver
 *     (per-variable ✓/missing states — the warning treatment's data);
 *   - INSERT NEVER SENDS: this reader holds no send capability of any kind —
 *     insertion hands text to the composer, and the unresolved-pill guard
 *     (MacroGuard) is what the send API refuses on;
 *   - usage counts recorded per macro (ranking here; Doc 15 reads macro.used).
 */
final class PaletteReader
{
    /** No ticket has this id: the resolver then leaves every ticket value unresolved. */
    private const NO_TICKET = '00000000-0000-0000-0000-000000000000';

    /** Nobody reads further than this; the search finds the rest. */
    private const OFFER_MAX = 50;

    /** Longer than any retry of one press. */
    private const INSERTION_TTL_SECONDS = 86_400;

    public function __construct(
        private readonly VariableResolver $resolver,
        private readonly EventPublisher $events,
        private readonly TicketScope $tickets,
        private readonly CapabilityMapProvider $capabilities,
        private readonly MembershipSource $membership,
        private readonly BundledActions $bundled,
    ) {}

    /** The macros this person may read: the shared ones and their own (Doc 12 FR-14). */
    public function readable(User $agent): Builder
    {
        return DB::table('macros')->where(static function (Builder $q) use ($agent): void {
            $q->where('scope', '<>', 'personal')->orWhere('owner_id', $agent->identifier());
        });
    }

    /**
     * @return list<array{id: string, name: string, kind: string, scope: string, usage_count: int, bundled: bool}>
     */
    public function search(User $agent, string $query = ''): array
    {
        /** @var list<object{id: string, name: string, kind: string, scope: string, usage_count: int|string, bundled_actions: ?string, owner_id: ?string}> $rows */
        $rows = DB::select(
            "SELECT id, name, kind, scope, usage_count, bundled_actions, owner_id FROM macros
             WHERE active AND (scope <> 'personal' OR owner_id = ?)
             ORDER BY (scope = 'personal') DESC, usage_count DESC, name",
            [$agent->identifier()],
        );
        $needle = mb_strtolower(trim($query));
        $out = [];
        foreach ($rows as $row) {
            if ($needle !== '' && ! $this->fuzzyMatches($needle, mb_strtolower($row->name))) {
                continue;
            }
            $out[] = [
                'id' => $row->id, 'name' => $row->name, 'kind' => $row->kind,
                'scope' => $row->scope, 'usage_count' => (int) $row->usage_count,
                'bundled' => is_string($row->bundled_actions),
            ];
        }

        return $out;
    }

    /**
     * The macros the reply box offers a person: their own, the ones of the whole company, and the
     * ones of a team they are in (Doc 12 FR-14's three scopes).
     */
    private function usable(User $agent): Builder
    {
        $teams = $this->membership->teamIdsFor($agent);

        return DB::table('macros')->where('active', true)->where(static function (Builder $q) use ($agent, $teams): void {
            $q->where('scope', 'tenant')
                ->orWhere(static fn (Builder $own): Builder => $own->where('scope', 'personal')->where('owner_id', $agent->identifier()))
                ->orWhere(static fn (Builder $team): Builder => $team->where('scope', 'team')->whereIn('team_id', $teams));
        });
    }

    /**
     * The list in the reply box: personal first, then the most used. `matched` counts all that fit the
     * search, `total` all there are ("2 of 7"); the rows stop at a length a person can read.
     *
     * @return array{total: int, matched: int, macros: list<array{id: string, name: string, kind: string, scope: string, team: string|null, actions: list<array{type: string, label: string, allowed: bool}>}>}
     */
    public function offer(User $agent, string $query = ''): array
    {
        /** @var list<object{id: string, name: string, kind: string, scope: string, team_id: ?string, bundled_actions: ?string}> $rows */
        $rows = $this->usable($agent)->orderByRaw("(scope = 'personal') DESC")->orderByDesc('usage_count')->orderBy('name')
            ->get(['id', 'name', 'kind', 'scope', 'team_id', 'bundled_actions'])->all();
        $needle = mb_strtolower(trim($query));
        $matched = $needle === '' ? $rows : array_values(array_filter($rows, fn (object $row): bool => $this->fuzzyMatches($needle, mb_strtolower($row->name))));
        $shown = array_slice($matched, 0, self::OFFER_MAX);
        /** @var array<string, string> $teams */
        $teams = DB::table('teams')->whereIn('id', array_filter(array_column($shown, 'team_id')))->pluck('name', 'id')->all();

        return ['total' => count($rows), 'matched' => count($matched), 'macros' => array_map(fn (object $row): array => [
            'id' => $row->id, 'name' => $row->name, 'kind' => $row->kind, 'scope' => $row->scope,
            'team' => $row->team_id === null ? null : ($teams[$row->team_id] ?? null),
            'actions' => $this->bundled->describe($row->bundled_actions, $agent),
        ], $shown)];
    }

    /**
     * One macro for the reply box: its words for THIS ticket, and what it does beside them. Null when
     * this person has no such macro (C-10).
     *
     * @return array{id: string, name: string, scope: string, usage_count: int, updated_at: string|null, body: string, text: string, variables: array<string, ?string>, unresolved: list<string>, actions: list<array{type: string, label: string, allowed: bool}>}|null
     */
    public function card(User $agent, string $macroId, ?string $ticketId): ?array
    {
        /** @var object{id: string, name: string, scope: string, usage_count: int|string, updated_at: ?string, body: string, bundled_actions: ?string}|null $macro */
        $macro = Str::isUuid($macroId) ? $this->usable($agent)->where('id', $macroId)->first() : null;
        if ($macro === null) {
            return null;
        }

        return [
            'id' => $macro->id, 'name' => $macro->name, 'scope' => $macro->scope,
            'usage_count' => (int) $macro->usage_count, 'updated_at' => $macro->updated_at,
            'body' => $macro->body,
            ...$this->resolver->resolve($macro->body, $ticketId ?? self::NO_TICKET, $agent->identifier()),
            'actions' => $this->bundled->describe($macro->bundled_actions, $agent),
        ];
    }

    /**
     * What these macros do beside their words, in the order they were put in. An id this person cannot
     * use adds nothing.
     *
     * @param  list<string>  $macroIds
     * @return list<array{type: string, value: mixed}>
     */
    public function actionsOf(User $agent, array $macroIds): array
    {
        $byId = $this->usable($agent)->whereIn('id', $macroIds)->pluck('bundled_actions', 'id')->all();
        $out = [];
        foreach ($macroIds as $id) {
            $json = $byId[$id] ?? null;
            array_push($out, ...BundledActions::decode(is_string($json) ? $json : null));
        }

        return $out;
    }

    /**
     * The preview pane: live resolution against the ticket (B12-S03's per-variable states).
     * A ticket outside the person's scope resolves like one that does not exist (C-10).
     *
     * @return array{text: string, variables: array<string, ?string>, unresolved: list<string>}
     */
    public function preview(string $macroId, string $ticketId, User $agent): array
    {
        $body = Str::isUuid($macroId) ? $this->readable($agent)->where('id', $macroId)->value('body') : null;
        if (! is_string($body)) {
            throw new \InvalidArgumentException('unknown macro');
        }
        $visible = Str::isUuid($ticketId)
            && $this->capabilities->mapFor($agent)->allows('tickets.view')
            && $this->tickets->visible($agent, $ticketId);

        return $this->resolver->resolve($body, $visible ? $ticketId : self::NO_TICKET, $agent->identifier());
    }

    /**
     * FR-16: an insertion records usage (ranking + Doc 15's macro.used). One insertion is one use: the
     * page names it, and a second press of the same one counts nothing.
     */
    public function recordUse(string $macroId, ?string $ticketId, ?string $insertionId = null): void
    {
        $tenantId = DB::table('macros')->where('id', $macroId)->value('tenant_id');
        if (! is_string($tenantId)) {
            throw new \InvalidArgumentException('unknown macro');
        }
        if ($insertionId !== null && ! Cache::add("t:{$tenantId}:macro-insertion:{$insertionId}", 1, self::INSERTION_TTL_SECONDS)) {
            return;
        }
        DB::transaction(function () use ($macroId, $ticketId, $tenantId): void {
            DB::table('macros')->where('id', $macroId)->increment('usage_count');
            $this->events->publish('macro.used', [
                'tenant_id' => $tenantId,
                'macro_id' => $macroId, 'ticket_id' => $ticketId,
            ]);
        });
    }

    /** B12-S03: "Letters match anywhere in the name" — subsequence, not substring. */
    private function fuzzyMatches(string $needle, string $haystack): bool
    {
        $pos = 0;
        $length = mb_strlen($needle);
        for ($i = 0; $i < $length; $i++) {
            $char = mb_substr($needle, $i, 1);
            $found = mb_strpos($haystack, $char, $pos);
            if ($found === false) {
                return false;
            }
            $pos = $found + 1;
        }

        return true;
    }
}
