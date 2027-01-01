<?php

declare(strict_types=1);

namespace App\Domain\Automation\Webhooks;

use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Doc 12 SEC-02 — the per-tenant, ADMIN-MANAGED destination allowlist (RIDER
 * 5 table A). A webhook_out action names a destination BY ID; a URL typed
 * into a rule is not a thing that exists. Birth runs the SSRF rules; the url
 * and host are then immutable by grant. Removing is a mark (NO DELETE), so the
 * deliveries keep what they name; EC-13's auto-disable is its OWN stamp so the
 * alert can say which switch flipped. Every write audits
 * `automation.webhook_destination.changed`, never with a secret or its
 * reference.
 */
final class WebhookDestinations
{
    public const MAX_NAME = 120;

    public const MAX_URL = 2048;

    public function __construct(
        private readonly TenantContext $context,
        private readonly AuditLogger $audit,
        private readonly WebhookSecrets $secrets,
    ) {}

    /**
     * @return array{id: string, secret: string} the secret is in no other answer after this one
     *
     * @throws WebhookDestinationRefused
     */
    public function create(string $name, string $url, string $actorId): array
    {
        $name = self::name($name);
        $url = trim($url);
        if (strlen($url) > self::MAX_URL) {
            throw new WebhookDestinationRefused('the address of a webhook destination is too long', 'too_long');
        }
        SsrfRules::assertAllowed($url);
        $id = (string) Str::uuid7();

        return DB::transaction(function () use ($id, $name, $url, $actorId): array {
            $made = $this->secrets->mint($id);
            // The unique index decides, also between two people who add the same address at once.
            $added = DB::table('automation_webhook_destinations')->insertOrIgnore([
                'id' => $id, 'tenant_id' => $this->context->tenantId(),
                'name' => $name, 'url' => $url, 'host' => SsrfRules::hostOf($url), 'created_by' => $actorId, 'secret_ref' => $made['ref'],
            ]);
            if ($added === 0) {
                throw new WebhookDestinationRefused('this address is on the list already', 'already_listed');
            }
            $this->announce($id, 'created', AuditActor::Staff, $actorId);

            return ['id' => $id, 'secret' => $made['secret']];
        });
    }

    /**
     * @param  array{name?: string, active?: bool}  $changes
     * @return bool false when everything stands like that already: nothing is written then
     */
    public function update(string $id, array $changes, string $actorId): bool
    {
        $update = array_intersect_key($changes, array_flip(['name', 'active']));
        if (isset($update['name'])) {
            $update['name'] = self::name($update['name']);
        }

        return DB::transaction(function () use ($id, $update, $actorId): bool {
            /** @var object{name: string, active: bool, auto_disabled_at: ?string}|null $row */
            $row = $this->living($id)->lockForUpdate()->first(['name', 'active', 'auto_disabled_at']);
            if ($row === null) {
                throw new InvalidArgumentException('unknown destination');
            }
            if (($update['name'] ?? $row->name) === $row->name) {
                unset($update['name']);
            }
            if (isset($update['active']) && $update['active'] === $row->active && $row->auto_disabled_at === null) {
                unset($update['active']);
            }
            if ($update === []) {
                return false;
            }
            if (($update['active'] ?? null) === true) {
                // An admin re-enabling a destination also clears EC-13's auto-disable and its streak.
                $update['auto_disabled_at'] = null;
                $update['failure_streak'] = 0;
            }
            $this->living($id)->update($update + ['updated_at' => DB::raw('clock_timestamp()')]);
            $this->announce($id, isset($update['active']) ? ($update['active'] ? 'activated' : 'deactivated') : 'updated', AuditActor::Staff, $actorId);

            return true;
        });
    }

    /** @return string the new secret, shown in the answer to this request only */
    public function rotateSecret(string $id, string $actorId): string
    {
        return DB::transaction(function () use ($id, $actorId): string {
            $secret = $this->secrets->rotate($id);
            $this->announce($id, 'secret_rotated', AuditActor::Staff, $actorId);

            return $secret;
        });
    }

    /** What still waits for it is given up at its next try; the rules that name it skip that one step (EC-13). */
    public function remove(string $id, string $actorId): void
    {
        DB::transaction(function () use ($id, $actorId): void {
            /** @var object{secret_ref: ?string, previous_secret_ref: ?string}|null $row */
            $row = $this->living($id)->lockForUpdate()->first(['secret_ref', 'previous_secret_ref']);
            if ($row === null) {
                throw new InvalidArgumentException('unknown destination');
            }
            $this->living($id)->update(['active' => false, 'deleted_at' => DB::raw('clock_timestamp()'), 'updated_at' => DB::raw('clock_timestamp()')]);
            $this->secrets->retire($row->secret_ref, $row->previous_secret_ref);
            $this->announce($id, 'removed', AuditActor::Staff, $actorId);
        });
    }

    public function auditTest(string $id, string $actorId): void
    {
        $this->announce($id, 'tested', AuditActor::Staff, $actorId);
    }

    /**
     * EC-13: retry ×8 exhausted — the destination auto-disables, audited as
     * system; the alert event rides WebhookDeliveries' own transaction.
     */
    public function autoDisable(string $id, string $error): void
    {
        DB::table('automation_webhook_destinations')->where('id', $id)->update([
            'auto_disabled_at' => DB::raw('clock_timestamp()'), 'last_error' => mb_substr($error, 0, 500),
            'last_failed_at' => DB::raw('clock_timestamp()'), 'updated_at' => DB::raw('clock_timestamp()'),
        ]);
        $this->announce($id, 'auto_disabled', AuditActor::System, null);
    }

    /**
     * The destination a delivery may target now: active, not auto-disabled, not removed.
     *
     * @return object{id: string, url: string, host: string, active: bool, auto_disabled_at: ?string, failure_streak: int}|null
     */
    public function live(string $id): ?object
    {
        /** @var object{id: string, url: string, host: string, active: bool, auto_disabled_at: ?string, failure_streak: int}|null $row */
        $row = $this->living($id)->where('active', true)->whereNull('auto_disabled_at')->first(['id', 'url', 'host', 'active', 'auto_disabled_at', 'failure_streak']);

        return $row;
    }

    /**
     * The destination a test may go to: a paused one too, so that it can be tried before it is switched on again.
     *
     * @return object{id: string, url: string, host: string, active: bool, auto_disabled_at: ?string, failure_streak: int}|null
     */
    public function forTest(string $id): ?object
    {
        /** @var object{id: string, url: string, host: string, active: bool, auto_disabled_at: ?string, failure_streak: int}|null $row */
        $row = $this->living($id)->first(['id', 'url', 'host', 'active', 'auto_disabled_at', 'failure_streak']);

        return $row;
    }

    private function living(string $id): Builder
    {
        return DB::table('automation_webhook_destinations')->where('id', $id)->whereNull('deleted_at');
    }

    private static function name(string $name): string
    {
        $name = trim($name);
        if ($name === '') {
            throw new WebhookDestinationRefused('a destination needs a name', 'missing', 'name');
        }
        if (mb_strlen($name) > self::MAX_NAME) {
            throw new WebhookDestinationRefused('the name of a destination is too long', 'too_long', 'name');
        }

        return $name;
    }

    private function announce(string $id, string $kind, AuditActor $actor, ?string $actorId): void
    {
        $this->audit->record('automation.webhook_destination.changed', 'automation_webhook_destination', $id, $actor, ['destination_id' => $id, 'kind' => $kind], actorId: $actorId);
    }
}
