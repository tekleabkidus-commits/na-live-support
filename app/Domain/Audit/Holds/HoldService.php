<?php

declare(strict_types=1);

namespace App\Domain\Audit\Holds;

use App\Domain\Audit\Reading\EntryQuery;
use App\Domain\Audit\Reading\Reader;
use App\Models\User;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Legal holds (Doc 17 FR-10): what a hold covers is not deleted by retention and not erased
 * without a recorded decision. Creating and releasing one are high-visibility entries.
 *
 * @phpstan-type Scope array{scope: string, actor_id?: string|null, object_type?: string|null, object_id?: string|null, starts_on?: string|null, ends_on?: string|null}
 */
final class HoldService
{
    /** A new hold and a deletion of the same company never pass each other ('hold'). */
    public const LOCKS = 0x686F6C64;

    /** A count above this comes from the planner's estimate first (Doc 17 section 12: at most 2 s). */
    private const EXACT_UP_TO = 200_000;

    public function __construct(private readonly TenantContext $context, private readonly AuditLogger $audit, private readonly EntryQuery $entries) {}

    /** @param Scope $scope */
    public function create(User $by, array $scope, string $reason): string
    {
        $id = (string) Str::uuid7();

        return DB::transaction(function () use ($by, $scope, $reason, $id): string {
            DB::select('SELECT pg_advisory_xact_lock(?, hashtext(?))', [self::LOCKS, $this->context->tenantId()]);
            $label = ($scope['object_id'] ?? null) === null ? null : DB::scalar('SELECT object_label FROM audit_log WHERE entity = ? AND entity_id = ? AND object_label IS NOT NULL ORDER BY occurred_at DESC LIMIT 1', [$scope['object_type'] ?? null, $scope['object_id']]);
            DB::table('audit_holds')->insert([
                'id' => $id, 'tenant_id' => $this->context->tenantId(), 'scope' => $scope['scope'],
                'actor_id' => $scope['actor_id'] ?? null, 'object_type' => $scope['object_type'] ?? null, 'object_id' => $scope['object_id'] ?? null, 'object_label' => $label,
                'starts_on' => $scope['starts_on'] ?? null, 'ends_on' => $scope['ends_on'] ?? null,
                'reason' => $reason, 'created_by' => $by->identifier(), 'created_by_label' => $by->name,
            ]);
            $related = isset($scope['object_type'], $scope['object_id']) ? [['type' => $scope['object_type'], 'id' => $scope['object_id']]] : [];
            $this->audit->record('audit.hold.created', 'audit_hold', $id, AuditActor::Staff, ['scope' => $scope['scope'], 'reason' => $reason, 'new' => array_filter($scope, static fn (?string $v): bool => $v !== null)],
                actorId: $by->identifier(), secondary: $related);

            return $id;
        });
    }

    public function release(User $by, string $holdId, string $reason): void
    {
        DB::transaction(function () use ($by, $holdId, $reason): void {
            /** @var object{scope: string, object_type: string|null, object_id: string|null}|null $hold */
            $hold = DB::table('audit_holds')->where('id', $holdId)->whereNull('released_at')->lockForUpdate()->first(['scope', 'object_type', 'object_id']);
            if ($hold === null) {
                throw ValidationException::withMessages(['hold' => __('audit.holds.already_released')]);
            }
            DB::table('audit_holds')->where('id', $holdId)->update(['released_at' => DB::raw('now()'), 'released_by' => $by->identifier(), 'released_by_label' => $by->name, 'release_reason' => $reason]);
            $this->audit->record('audit.hold.released', 'audit_hold', $holdId, AuditActor::Staff, ['scope' => $hold->scope, 'reason' => $reason], actorId: $by->identifier(),
                secondary: $hold->object_type !== null && $hold->object_id !== null ? [['type' => $hold->object_type, 'id' => $hold->object_id]] : []);
        });
    }

    /**
     * How many entries a hold covers, of those that this person may know of: a number that counts
     * the others would give them away. A very wide one gets the planner's estimate, marked as one;
     * the exact number is counted when the hold is confirmed (`$exact`).
     *
     * @param  Scope  $scope
     * @return array{count: int, exact: bool}
     */
    public function preview(Reader $reader, array $scope, bool $exact = false): array
    {
        [$known, $bindings] = $this->entries->known($reader);
        [$where, $more] = $this->where($scope);
        $where = "{$known} AND {$where}";
        array_push($bindings, ...$more);
        if (! $exact) {
            $plan = DB::scalar("EXPLAIN (FORMAT JSON) SELECT 1 FROM audit_log a WHERE {$where}", $bindings);
            $rows = is_string($plan) ? data_get(json_decode($plan, true), '0.Plan.Plan Rows', 0) : 0;
            if (is_numeric($rows) && $rows > self::EXACT_UP_TO) {
                return ['count' => (int) $rows, 'exact' => false];
            }
        }
        $count = DB::scalar("SELECT count(*) FROM audit_log a WHERE {$where}", $bindings);

        return ['count' => is_numeric($count) ? (int) $count : 0, 'exact' => true];
    }

    /**
     * @param  Scope  $scope
     * @return array{0: string, 1: list<string>}
     */
    private function where(array $scope): array
    {
        $where = ['TRUE'];
        $bindings = [];
        if (is_string($scope['starts_on'] ?? null)) {
            $where[] = "a.occurred_at >= ?::date::timestamp AT TIME ZONE 'UTC'";
            $bindings[] = $scope['starts_on'];
        }
        if (is_string($scope['ends_on'] ?? null)) {
            $where[] = "a.occurred_at < (?::date + 1)::timestamp AT TIME ZONE 'UTC'";
            $bindings[] = $scope['ends_on'];
        }
        if ($scope['scope'] === 'actor') {
            $where[] = '(a.actor_id = ?::uuid OR a.on_behalf_of_id = ?::uuid)';
            array_push($bindings, (string) ($scope['actor_id'] ?? ''), (string) ($scope['actor_id'] ?? ''));
        }
        if ($scope['scope'] === 'object') {
            $type = (string) ($scope['object_type'] ?? '');
            $id = (string) ($scope['object_id'] ?? '');
            $where[] = '((a.entity = ? AND a.entity_id = ?::uuid) OR a.secondary_objects @> ?::jsonb)';
            array_push($bindings, $type, $id, json_encode([['type' => $type, 'id' => $id]], JSON_THROW_ON_ERROR));
        }

        return [implode(' AND ', $where), $bindings];
    }
}
