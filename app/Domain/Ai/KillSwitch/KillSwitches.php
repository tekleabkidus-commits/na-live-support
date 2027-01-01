<?php

declare(strict_types=1);

namespace App\Domain\Ai\KillSwitch;

use App\Domain\Foundation\Tenancy\OutboundGate;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Events\EventPublisher;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Symfony\Component\Uid\UuidV7;

/**
 * FR-18/US-07/AC-08/SEC-05: the kill switches — per surface × channel ×
 * endpoint, EXACT blast radii. isOff() reads the table DIRECTLY (no cache:
 * "≤10 s" is "now"); a scope is off when ITS row, its channel-wide row
 * (endpoint NULL) or the all-row (channel NULL, endpoint NULL) says so —
 * and never because a NEIGHBOR does (AC-08's both-directions proof;
 * sabotage #9 leaks a neighbor). That rule is written ONCE, in covers().
 *
 * Who asks: AiOrchestrator, for every model call that names its SwitchScope,
 * before the call and again when the answer is there; and each task at its
 * start, through stops() / demand().
 *
 * flip() is high-visibility (SEC-05): audit with actor + old/new, the
 * ai.killswitch.changed event, and flipped_at as a PINNED-PROVENANCE
 * BYTE-COPY of the flip's own audit-entry DB stamp (sabotage #16's
 * control: a wall-clock write here must turn the byte-equality test red).
 * The scope-grid UNIQUE NULLS NOT DISTINCT is the upsert arbiter.
 */
final class KillSwitches
{
    public const SURFACES = ['chatbot', 'copilot', 'supervisor'];

    public function __construct(
        private readonly TenantContext $context,
        private readonly AuditLogger $audit,
        private readonly EventPublisher $events,
        private readonly OutboundGate $outbound,
    ) {}

    public function isOff(string $surface, ?string $channel, ?string $endpointRef): bool
    {
        // Doc 01 FR-05: for a suspended company every AI surface is off. The reading of each message
        // for responsible-gambling signs is not a surface and goes on (N-11).
        if (! $this->outbound->isOpen()) {
            return true;
        }

        return DB::table('ai_kill_switches as k')
            ->whereRaw(self::covers('?::text', '?::text', '?::text'), [$surface, $channel, $endpointRef])
            ->exists();
    }

    public function stops(SwitchScope $scope): bool
    {
        return $this->isOff($scope->surface, $scope->channel, $scope->endpointRef);
    }

    /** @throws SurfaceSwitchedOff */
    public function demand(SwitchScope $scope): void
    {
        if ($this->stops($scope)) {
            throw new SurfaceSwitchedOff(sprintf('the %s is switched off here (FR-18)', $scope->surface));
        }
    }

    /** @return list<string> the OFF rows of one surface — work that read many conversations asks if they are still the same */
    public function offRows(string $surface): array
    {
        return array_column(array_filter($this->bannerState(), static fn (array $row): bool => $row['surface'] === $surface), 'id');
    }

    /**
     * The same rule for work over MANY conversations: a condition that is true for the rows whose
     * conversation is NOT under a switch of this surface.
     *
     * @param  literal-string  $surface
     * @param  literal-string  $conversationId  the column that holds the conversation id
     * @return literal-string
     */
    public static function notStopped(string $surface, string $conversationId): string
    {
        return "NOT EXISTS (SELECT 1 FROM ai_kill_switches k, conversations sw WHERE sw.id = {$conversationId} AND "
            .self::covers("'{$surface}'", 'sw.channel', 'sw.channel_ref_id').')';
    }

    /**
     * Row `k` is OFF and covers this place: the all-row, the channel's row, or the row of this very endpoint.
     *
     * @param  literal-string  $surface
     * @param  literal-string  $channel
     * @param  literal-string  $endpointRef
     * @return literal-string
     */
    private static function covers(string $surface, string $channel, string $endpointRef): string
    {
        return "k.is_off AND k.surface = {$surface} AND (k.channel IS NULL OR (k.channel = {$channel} AND (k.endpoint_ref IS NULL OR k.endpoint_ref = {$endpointRef})))";
    }

    /**
     * FR-18's grid + AC-08's banner (S09 step 12): every switch row, off or
     * on, with the "OFF since {time} by {actor}" facts read from the row
     * (flipped_at is the audit stamp's byte-copy). Read-only.
     *
     * @return list<array{id: string, surface: string, channel: ?string, endpoint_ref: ?string, is_off: bool, reason: ?string, flipped_at: ?string, flipped_by: ?string, flipped_by_name: ?string}>
     */
    public function grid(): array
    {
        $rows = DB::table('ai_kill_switches as k')
            ->leftJoin('users as u', 'u.id', '=', 'k.flipped_by')
            ->orderBy('k.surface')->orderBy('k.channel')->orderBy('k.endpoint_ref')
            ->get(['k.id', 'k.surface', 'k.channel', 'k.endpoint_ref', 'k.is_off', 'k.reason', DB::raw('k.flipped_at::text AS flipped_at'), 'k.flipped_by', 'u.name AS flipped_by_name']);

        $grid = [];
        foreach ($rows as $row) {
            if (! is_string($row->id) || ! is_string($row->surface)) {
                continue;
            }
            $grid[] = [
                'id' => $row->id, 'surface' => $row->surface,
                'channel' => is_string($row->channel) ? $row->channel : null,
                'endpoint_ref' => is_string($row->endpoint_ref) ? $row->endpoint_ref : null,
                'is_off' => (bool) $row->is_off, 'reason' => is_string($row->reason) ? $row->reason : null,
                'flipped_at' => is_string($row->flipped_at) ? $row->flipped_at : null,
                'flipped_by' => is_string($row->flipped_by) ? $row->flipped_by : null,
                'flipped_by_name' => is_string($row->flipped_by_name) ? $row->flipped_by_name : null,
            ];
        }

        return $grid;
    }

    /**
     * AC-08 "bannered": the OFF rows only — what the workspace strip shows.
     *
     * @return list<array{id: string, surface: string, channel: ?string, endpoint_ref: ?string, is_off: bool, reason: ?string, flipped_at: ?string, flipped_by: ?string, flipped_by_name: ?string}>
     */
    public function bannerState(): array
    {
        return array_values(array_filter($this->grid(), static fn (array $row): bool => $row['is_off']));
    }

    /**
     * Returns the switch row id. A flip to the state its row already has changes nothing: "OFF since,
     * by, reason" are the facts of the FIRST flip, and nothing changed that could be an event.
     */
    public function flip(string $surface, ?string $channel, ?string $endpointRef, bool $off, ?string $reason, string $actorId): string
    {
        if (! in_array($surface, self::SURFACES, true)) {
            throw new InvalidArgumentException(sprintf('unknown AI surface "%s" (FR-18)', $surface));
        }
        if ($channel === null && $endpointRef !== null) {
            throw new InvalidArgumentException('an endpoint scope needs its channel (FR-18 scope grid)');
        }

        return DB::transaction(function () use ($surface, $channel, $endpointRef, $off, $reason, $actorId): string {
            $tenantId = $this->context->tenantId();

            $existing = DB::table('ai_kill_switches')
                ->where('surface', $surface)
                ->where('channel', $channel)
                ->where('endpoint_ref', $endpointRef)
                ->lockForUpdate()
                ->first();

            $switchId = is_object($existing) && is_string($existing->id) ? $existing->id : (string) new UuidV7;
            $wasOff = is_object($existing) && (bool) $existing->is_off;
            if (is_object($existing) && $wasOff === $off) {
                return $switchId;
            }

            // SEC-05: audit FIRST — its DB stamp is the provenance source.
            $this->audit->record(
                'ai.killswitch.changed',
                'ai_kill_switch',
                $switchId,
                AuditActor::Staff,
                [
                    'surface' => $surface, 'channel' => $channel, 'endpoint_ref' => $endpointRef,
                    'old' => ['is_off' => $wasOff], 'new' => ['is_off' => $off], 'reason' => $reason,
                ],
                actorId: $actorId,
            );

            /** @var object{created_at: string}|null $stamp */
            $stamp = DB::table('audit_log')
                ->where('action_key', 'ai.killswitch.changed')
                ->where('entity_id', $switchId)
                ->orderByDesc('created_at')
                ->first(['created_at']);
            if ($stamp === null) {
                throw new \RuntimeException('the kill-switch audit entry did not land — no provenance stamp to copy');
            }

            // The byte-copy discipline (S08 blocked_at idiom): flipped_at IS
            // the audit entry's own DB stamp.
            $columns = [
                'is_off' => $off,
                'reason' => $reason,
                'flipped_by' => $actorId,
                'flipped_at' => $stamp->created_at,
                'updated_at' => DB::raw('clock_timestamp()'),
            ];

            if (is_object($existing)) {
                DB::table('ai_kill_switches')->where('id', $switchId)->update($columns);
            } else {
                DB::table('ai_kill_switches')->insert($columns + [
                    'id' => $switchId, 'tenant_id' => $tenantId,
                    'surface' => $surface, 'channel' => $channel, 'endpoint_ref' => $endpointRef,
                ]);
            }

            $this->events->publish('ai.killswitch.changed', [
                'tenant_id' => $tenantId,
                'surface' => $surface,
                'channel' => $channel ?? 'all',
                'endpoint_ref' => $endpointRef ?? 'all',
                'is_off' => $off,
                'actor_id' => $actorId,
            ]);

            return $switchId;
        });
    }
}
