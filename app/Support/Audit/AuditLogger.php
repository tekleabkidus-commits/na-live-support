<?php

declare(strict_types=1);

namespace App\Support\Audit;

use App\Domain\Audit\Masking\PayloadMasker;
use App\Domain\Audit\Registry\AuditMatrix;
use App\Domain\Audit\Registry\ObjectLabels;
use App\Domain\Audit\Registry\PayloadDiff;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The one door into the audit log (Doc 01 FR-06, FR-07; Doc 17 FR-01, FR-02; invariant N-13).
 *
 * THE ENTRY IS PART OF THE ACTION'S OWN TRANSACTION (ADR 0071): it commits with the action or not
 * at all, so there is no moment in which a committed action has no entry. Everything that may be
 * slow or may fail (the hash chain, the security feed, the alerts) happens after the commit and
 * reads from a queue table that a trigger fills in the same transaction.
 *
 * WHAT THIS CLASS ADDS to what the caller gives: the class of the action (audit-matrix.php), the
 * names of the actor and the object as they are now, the related objects, old and new as two maps,
 * the reason, IP and browser of a staff request, and for a queued job the person it works for.
 * Phone numbers, e-mail addresses and message texts in the payload are masked (FR-04).
 *
 * REGISTRY-ENFORCED. An action key that registries/audit-coverage.php does not know, a missing
 * payload field or a wrong actor type is an exception in development and in tests. In production
 * the entry is written with `schema_violation` and an alert, because an imperfect entry beats a
 * missing one (EC-09).
 */
final class AuditLogger
{
    /** @var array<string, array<string, mixed>>|null */
    private static ?array $registry = null;

    /**
     * How many entries this process has written, per action key.
     *
     * Read by the DeclareAuditAction middleware to verify that a route which DECLARED an
     * audit action actually wrote it. Static because the logger is resolved fresh per
     * caller and the middleware needs a view across the whole request.
     *
     * Reset at Octane request boundaries by the same listener that scrubs tenancy state —
     * a counter that accumulated across requests would let one request's audit satisfy the
     * next request's declaration.
     *
     * @var array<string, int>
     */
    private static array $recorded = [];

    /** The entry written last in this process: how a list of changes names the entry of each one (Doc 16 BR-07). */
    private static ?string $last = null;

    /** @var (Closure(string): void)|null told of every key that is written; the test suite's ledger (FR-03a) */
    private static ?Closure $observer = null;

    public function __construct(private readonly TenantContext $context) {}

    public static function last(): ?string
    {
        return self::$last;
    }

    /**
     * Append one audit entry.
     *
     * @param  array<string, mixed>  $payload
     * @param  bool  $high  raise this one entry to high visibility (BR-06: up, never down)
     * @param  list<array{type: string, id: string}>  $secondary  related objects the payload does not name
     * @return string the entry's id
     */
    public function record(
        string $actionKey,
        string $entity,
        ?string $entityId,
        AuditActor $actorType,
        array $payload,
        ?string $actorId = null,
        ?string $actorLabel = null,
        ?string $tenantId = null,
        bool $high = false,
        ?string $objectLabel = null,
        array $secondary = [],
        ?string $corrects = null,
    ): string {
        $problem = $this->problem($actionKey, $actorType, $payload);
        if ($problem !== null && app()->environment(['local', 'testing'])) {
            throw new InvalidArgumentException($problem);
        }

        $id = (string) Str::uuid7();
        $tenant = $tenantId ?? $this->context->tenantId();
        $payload = PayloadMasker::payload($payload, AuditMatrix::identityFields($actionKey));
        $diff = PayloadDiff::of($payload);
        $related = array_values(array_unique([...AuditMatrix::secondaryObjects($payload, $entity, $entityId), ...$secondary], SORT_REGULAR));
        $reason = $payload['reason'] ?? null;
        $objectLabel ??= $entity === 'tenant_setting' && is_string($payload['key'] ?? null) ? $payload['key'] : null; // its name is its key

        // A queued job is the system working for somebody (BR-05): both are named.
        $inJob = $actorType === AuditActor::Staff && AuditOrigin::inJob();
        $behalf = AuditOrigin::onBehalfOf() ?? ($inJob ? ['type' => AuditActor::Staff->value, 'id' => $actorId, 'label' => $actorLabel] : null);
        if ($inJob) {
            [$actorType, $actorId, $actorLabel] = [AuditActor::System, null, null];
        }
        [$ip, $agent] = $actorType === AuditActor::Customer ? [null, null] : AuditOrigin::client();

        [$labelSql, $labelBindings] = ObjectLabels::sql($entity, $entityId, $objectLabel);
        $user = '(SELECT name FROM users WHERE id = ?::uuid)';

        DB::insert(<<<SQL
            insert into "audit_log" (
                id, tenant_id, action_key, module, visibility, entity, entity_id, object_label, secondary_objects,
                actor_type, actor_id, actor_label, on_behalf_of_type, on_behalf_of_id, on_behalf_of_label,
                payload, old, new, reason, ip, user_agent, correlation_id, corrects, schema_violation)
            VALUES (?, ?, ?, ?, ?, ?, ?, {$labelSql}, ?,
                CASE WHEN ? = 'staff' AND EXISTS (SELECT 1 FROM users WHERE id = ?::uuid AND service_account_at IS NOT NULL) THEN 'api_key' ELSE ? END,
                ?, COALESCE(?, {$user}), ?, ?, COALESCE(?, {$user}),
                ?, ?, ?, ?, ?, ?, ?, ?, ?)
            SQL, [
            $id, $tenant, $actionKey, AuditMatrix::module($actionKey),
            $high || $problem !== null ? AuditMatrix::HIGH : AuditMatrix::visibility($actionKey, $payload),
            $entity, $entityId, ...$labelBindings, $related === [] ? null : json_encode($related, JSON_THROW_ON_ERROR),
            $actorType->value, $actorId, $actorType->value,
            $actorId, $actorLabel, $actorId, $behalf['type'] ?? null, $behalf['id'] ?? null, $behalf['label'] ?? null, $behalf['id'] ?? null,
            json_encode($payload, JSON_THROW_ON_ERROR), self::json($diff['old']), self::json($diff['new']),
            is_string($reason) && $reason !== '' ? $reason : null, $ip, $agent, $this->context->correlationId(), $corrects, $problem !== null,
            // occurred_at and created_at are now() IN THE DATABASE (EC-08), and the
            // application role holds no right to name them.
        ]);

        self::$last = $id;
        self::$recorded[$actionKey] = (self::$recorded[$actionKey] ?? 0) + 1;
        if (self::$observer !== null) {
            (self::$observer)($actionKey);
        }
        if ($problem !== null) {
            Log::critical('audit entry written with a schema violation', ['metric' => 'audit.schema_violation', 'audit_id' => $id, 'action_key' => $actionKey, 'problem' => $problem]);
        }

        return $id;
    }

    /**
     * BR-01: the only correction there is. The wrong entry stays; this one points to it.
     *
     * @param  array<string, mixed>  $right  what the entry should have said
     */
    public function correct(string $entryId, string $reason, array $right, AuditActor $actorType, ?string $actorId = null): string
    {
        // As closed as the entry it is about, and as absent for whoever may not know of that one.
        /** @var object{action_key: string, visibility: string}|null $wrong */
        $wrong = DB::table('audit_log')->where('id', $entryId)->first(['action_key', 'visibility']);
        if ($wrong === null) {
            throw new InvalidArgumentException('There is no such audit entry to correct.');
        }
        if (in_array($wrong->action_key, AuditMatrix::absentKeys(), true)) {
            throw new InvalidArgumentException('An entry about responsible gaming is corrected by a new entry of its own kind.');
        }

        return $this->record('audit.corrected', 'audit_entry', $entryId, $actorType, ['corrects' => $entryId, 'reason' => $reason, 'new' => $right], actorId: $actorId, high: $wrong->visibility === AuditMatrix::HIGH, corrects: $entryId);
    }

    /** @param array<string, mixed>|null $value */
    private static function json(?array $value): ?string
    {
        return $value === null ? null : json_encode($value, JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed> $payload */
    private function problem(string $actionKey, AuditActor $actorType, array $payload): ?string
    {
        try {
            $entry = $this->registryEntry($actionKey);
            $this->assertRequiredFields($actionKey, $entry, $payload);
            $this->assertActorAllowed($actionKey, $entry, $actorType);
        } catch (InvalidArgumentException $e) {
            return $e->getMessage();
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function registryEntry(string $actionKey): array
    {
        self::$registry ??= $this->loadRegistry();

        if (! array_key_exists($actionKey, self::$registry)) {
            throw new InvalidArgumentException(sprintf(
                'Audit action "%s" is not registered in registries/audit-coverage.php (CLAUDE.md §2). '
                .'Register it — with its entity, actor types and required payload fields — before '
                .'emitting it; an unregistered mutation is a build failure at the audit-coverage gate.',
                $actionKey,
            ));
        }

        return self::$registry[$actionKey];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function loadRegistry(): array
    {
        /** @var list<array<string, mixed>> $entries */
        $entries = require base_path('registries/audit-coverage.php');

        $byKey = [];
        foreach ($entries as $entry) {
            /** @var string $key */
            $key = $entry['action_key'];
            $byKey[$key] = $entry;
        }

        return $byKey;
    }

    /**
     * @param  array<string, mixed>  $entry
     * @param  array<string, mixed>  $payload
     */
    private function assertRequiredFields(string $actionKey, array $entry, array $payload): void
    {
        /** @var list<string> $required */
        $required = $entry['required_fields'] ?? [];

        $missing = array_values(array_diff($required, array_keys($payload)));

        if ($missing !== []) {
            throw new InvalidArgumentException(sprintf(
                'Audit entry "%s" is missing required payload field(s): %s. The registry declares them '
                .'because a reader — an auditor, an incident responder, Doc 17\'s export — needs them to '
                .'reconstruct what changed.',
                $actionKey,
                implode(', ', $missing),
            ));
        }
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function assertActorAllowed(string $actionKey, array $entry, AuditActor $actor): void
    {
        /** @var list<string> $allowed */
        $allowed = $entry['actor_types'] ?? [];

        if (! in_array($actor->value, $allowed, true)) {
            throw new InvalidArgumentException(sprintf(
                'Audit entry "%s" was recorded with actor type "%s", which the registry does not allow '
                .'(permitted: %s). Either the caller is wrong about who it is, or the registry is out of '
                .'date — both are worth stopping for.',
                $actionKey,
                $actor->value,
                implode(', ', $allowed),
            ));
        }
    }

    /**
     * @internal Test seam: the registry is cached per process.
     */
    public static function forgetRegistry(): void
    {
        self::$registry = null;
    }

    /**
     * @internal Test seam: which actions the suite really writes.
     *
     * @param  (Closure(string): void)|null  $observer
     */
    public static function observe(?Closure $observer): void
    {
        self::$observer = $observer;
    }

    /**
     * How many entries with this action key this process has written.
     */
    public static function recordedCount(string $actionKey): int
    {
        return self::$recorded[$actionKey] ?? 0;
    }

    /**
     * Clear the per-request counters (Octane request boundary).
     */
    public static function resetRecordedCounts(): void
    {
        self::$recorded = [];
    }
}
