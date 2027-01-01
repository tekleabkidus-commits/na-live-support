<?php

declare(strict_types=1);

namespace App\Domain\Settings;

use App\Domain\Notifications\NotificationGate;
use App\Models\User;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Rbac\CapabilityMapProvider;
use App\Support\Settings\LocalTime;
use App\Support\Settings\SettingsRepository;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Four eyes for configuration (Doc 16 SEC-01, Doc 03 T-06). With `rbac.four_eyes` on, a change
 * of the high-risk class is written down instead of made, and takes effect when somebody else,
 * who holds the same right, agrees. Until then it does nothing at all.
 *
 * Switches and stops are not in this list on purpose: B6-S16 is for somebody who is alone at
 * two in the morning, and a stop that waits for a second person is not a stop (B7-X02 R-04).
 *
 * A request says what it was based on ("from 5 to 8"). If that is no longer so when somebody agrees,
 * it is not made: two people agreed to another sentence than the one that would come true.
 *
 * The same rule stands in the table (`pending_changes_needs_a_second_person`), so no code path
 * can let a person agree with themselves.
 */
final class PendingChanges
{
    /** What can wait => the right that both people need. */
    public const ACTIONS = [
        'setting.change' => 'settings.edit',
        'branding.publish' => 'branding.edit',
        'branding.rollback' => 'branding.edit',
        'notification.mandate' => 'settings.edit',
        'config.import' => 'settings.edit',
        'role.places' => 'admin.roles.manage',
    ];

    /** Where a waiting change stands to be read. */
    private const PAGES = [
        'setting.change' => '/admin/settings', 'branding.publish' => '/admin/settings/branding', 'branding.rollback' => '/admin/settings/branding',
        'notification.mandate' => '/admin/settings/notifications/roles', 'config.import' => '/admin/settings/transfer', 'role.places' => '/admin/settings/security',
    ];

    /** @var array<string, callable(array<string, mixed>, User): array<string, mixed>> */
    private static array $appliers = [];

    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly CapabilityMapProvider $maps,
        private readonly AuditLogger $audit,
        private readonly TenantContext $context,
        private readonly LocalTime $time,
        private readonly NotificationGate $notices,
    ) {}

    /** The owner of an action says how it is made once somebody agreed. @param callable(array<string, mixed>, User): array<string, mixed> $apply */
    public static function applyWith(string $action, callable $apply): void
    {
        self::$appliers[$action] = $apply;
    }

    public function needed(): bool
    {
        return $this->settings->get('rbac.four_eyes') === true;
    }

    /**
     * @param  array<string, mixed>  $payload  what is needed to make the change; never a secret (C-13)
     * @param  array<string, string>  $summary  what the second person reads
     *
     * @throws ChangeRefused when nobody else could agree
     */
    public function ask(string $action, array $payload, array $summary, User $by): string
    {
        if (! $this->somebodyElseMay(self::ACTIONS[$action], $by)) {
            throw new ChangeRefused('no_second');
        }
        $id = (string) Str::uuid7();
        DB::transaction(function () use ($id, $action, $payload, $summary, $by): void {
            DB::table('pending_changes')->insert([
                'id' => $id, 'tenant_id' => $this->context->tenantId(), 'action' => $action,
                'summary' => json_encode((object) $summary, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'payload' => json_encode((object) $payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'requested_by' => $by->identifier(),
            ]);
            $this->audit->record('change.requested', 'pending_change', $id, AuditActor::Staff, ['action' => $action, 'summary' => $summary], actorId: $by->identifier());
        });

        $this->notices->tellHolders(self::ACTIONS[$action], 'notify.workspace.approval', $id, ['person_id' => $by->identifier(), 'href' => self::PAGES[$action]], [$by->identifier()]);

        return $id;
    }

    /**
     * Every change that waits, with what this person may do about it.
     *
     * @param  list<string>|null  $actions
     * @return list<array{id: string, action: string, text: string, by: string, own: bool, may: bool}>
     */
    public function waiting(User $viewer, ?array $actions = null): array
    {
        $map = $this->maps->mapFor($viewer);
        $out = [];
        /** @var object{id: string, action: string, summary: string, requested_by: string, at: string, name: ?string} $row */
        foreach (DB::table('pending_changes as p')->leftJoin('users as u', 'u.id', '=', 'p.requested_by')->where('p.state', 'waiting')
            ->when($actions !== null, static fn ($q) => $q->whereIn('p.action', $actions ?? []))
            ->orderBy('p.id')->limit(100)->get(['p.id', 'p.action', 'p.summary', 'p.requested_by', DB::raw('p.requested_at::text AS at'), 'u.name']) as $row) {
            /** @var array<string, string> $summary */
            $summary = json_decode($row->summary, true, 8, JSON_THROW_ON_ERROR);
            $own = $row->requested_by === $viewer->identifier();
            $out[] = [
                'id' => $row->id, 'action' => $row->action,
                'text' => (string) __('settings.pending.action.'.str_replace('.', '_', $row->action), $summary),
                'by' => (string) __('settings.pending.by', ['person' => $row->name ?? '…', 'time' => $this->time->stamp($row->at)]),
                'own' => $own,
                'may' => ! $own && $map->allows(self::ACTIONS[$row->action] ?? ''),
            ];
        }

        return $out;
    }

    /**
     * @param  'approved'|'rejected'|'withdrawn'  $decision
     * @return array<string, mixed> what the change's owner reports
     *
     * @throws ChangeRefused
     */
    public function decide(string $id, string $decision, User $by): array
    {
        /** @var object{action: string, payload: string, requested_by: string, state: string}|null $row */
        $row = DB::table('pending_changes')->where('id', $id)->first();
        if ($row === null || $row->state !== 'waiting') {
            throw new ChangeRefused('gone');
        }
        $own = $row->requested_by === $by->identifier();
        if ($decision === 'withdrawn' ? ! $own : $own) {
            throw new ChangeRefused($decision === 'withdrawn' ? 'no_right' : 'self');
        }
        if ($decision !== 'withdrawn' && ! $this->maps->mapFor($by)->allows(self::ACTIONS[$row->action] ?? '')) {
            throw new ChangeRefused('no_right');
        }

        $claimed = DB::transaction(function () use ($id, $decision, $by, $row): bool {
            $claimed = DB::table('pending_changes')->where('id', $id)->where('state', 'waiting')
                ->update(['state' => $decision, 'decided_by' => $by->identifier(), 'decided_at' => DB::raw('clock_timestamp()')]) === 1;
            if ($claimed) {
                $this->audit->record('change.decided', 'pending_change', $id, AuditActor::Staff, ['action' => $row->action, 'decision' => $decision], actorId: $by->identifier());
            }

            return $claimed;
        });
        if (! $claimed) {
            throw new ChangeRefused('gone'); // two people pressed at the same moment
        }
        if ($decision !== 'approved') {
            return [];
        }

        try {
            /** @var array<string, mixed> $payload */
            $payload = json_decode($row->payload, true, 64, JSON_THROW_ON_ERROR);
            // Made in the name of the person who asked; `change.decided` names the one who agreed.
            $outcome = (self::$appliers[$row->action])($payload, User::query()->findOrFail($row->requested_by));
        } catch (Throwable $e) {
            $reason = $e instanceof ChangeRefused ? $e->sentence() : $e->getMessage();
            DB::table('pending_changes')->where('id', $id)->update(['outcome' => json_encode(['failed' => mb_substr($reason, 0, 300)], JSON_THROW_ON_ERROR)]);
            throw new ChangeRefused('failed', $reason, $e);
        }
        DB::table('pending_changes')->where('id', $id)->update(['outcome' => json_encode((object) $outcome, JSON_THROW_ON_ERROR)]);

        return $outcome;
    }

    private function somebodyElseMay(string $right, User $by): bool
    {
        foreach (User::query()->whereNotNull('role_id')->whereNull('disabled_at')->whereKeyNot($by->getKey())->cursor() as $user) {
            if ($this->maps->mapFor($user)->allows($right)) {
                return true;
            }
        }

        return false;
    }
}
