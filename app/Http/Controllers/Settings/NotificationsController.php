<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Domain\Notifications\Choices;
use App\Domain\Notifications\Families;
use App\Domain\Notifications\NoticePage;
use App\Domain\Notifications\RoleDefaults;
use App\Domain\Settings\ChangeRefused;
use App\Domain\Settings\PendingChanges;
use App\Models\Role;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Doc 16 FR-09 (B6-S12): my own notices, open to everybody who can sign in because it changes
 * nothing for anybody else, and the defaults and mandates of a role.
 */
final class NotificationsController extends SettingsScreens
{
    public function __construct(private readonly Choices $choices, private readonly NoticePage $page) {}

    public function mine(Request $request): InertiaResponse
    {
        return Inertia::render('Admin/Settings/Notifications', $this->base($request, 'Admin/Settings/Notifications', 'notifications') + [
            'person' => self::text($this->person($request)->getAttribute('name')) ?? '',
            'mine' => fn (): array => $this->page->mine($this->person($request)),
        ]);
    }

    public function roles(Request $request, RoleDefaults $defaults, PendingChanges $pending, ?string $role = null): InertiaResponse
    {
        $roles = $defaults->roles();
        $chosen = $role ?? ($roles[0]['id'] ?? '');
        $shown = $this->page->role($chosen);
        abort_if($role !== null && $shown === null, 404);

        return Inertia::render('Admin/Settings/NotificationRoles', $this->base($request, 'Admin/Settings/NotificationRoles', 'notifications') + [
            'words' => __('settings'),
            'roles' => $roles, 'shown' => $shown,
            'pending' => $pending->waiting($this->person($request), ['notification.mandate']),
        ]);
    }

    public function choose(Request $request): JsonResponse
    {
        $input = $this->read($request, $this->cell() + ['on' => ['present', 'nullable', 'boolean']]);
        if ($input instanceof JsonResponse) {
            return $input;
        }
        $user = $this->person($request);
        [$family, $channel] = [(string) self::text($input['family']), (string) self::text($input['channel'])];
        $on = $input['on'] === null ? null : (bool) $input['on'];
        $roleId = $user->getAttribute('role_id');
        $locked = $this->choices->role(is_string($roleId) ? $roleId : null)[$family][$channel]['mandated'] ?? false;
        if ($locked && $on === false) {
            return $this->refused('mandated', (string) __('notifications.refused.mandated'));
        }
        if ($channel === 'sms' && $on === true && ! $this->choices->open($this->choices->profile($user->identifier()))['sms']) {
            return $this->refused('closed', (string) __('notifications.refused.closed'));
        }
        $this->choices->choose($user->identifier(), $family, $channel, $on);

        return new JsonResponse(['mine' => $this->page->mine($user)]);
    }

    public function phone(Request $request, AuditLogger $audit): JsonResponse
    {
        $input = $this->read($request, ['phone' => ['present', 'nullable', 'string', 'max:32'], 'consent' => ['required', 'boolean']]);
        if ($input instanceof JsonResponse) {
            return $input;
        }
        $user = $this->person($request);
        $phone = self::text($input['phone']);
        $plain = $phone === null ? null : (string) preg_replace('/[\s().-]/', '', $phone);
        if ($plain !== null && preg_match('/^\+[1-9]\d{6,14}$/', $plain) !== 1) {
            return $this->refused('phone', (string) __('notifications.refused.phone'), status: 422);
        }
        if ($plain !== null && ! (bool) $input['consent']) {
            return $this->refused('consent', (string) __('notifications.refused.consent'), status: 422);
        }
        DB::transaction(function () use ($user, $plain, $audit): void {
            $this->choices->savePhone($user->identifier(), $plain, $plain !== null);
            $audit->record('notification.sms_consent_changed', 'user', $user->identifier(), AuditActor::Staff, ['consent' => $plain !== null, 'number_ends_with' => $plain === null ? '' : substr($plain, -2)], actorId: $user->identifier());
        });

        return new JsonResponse(['mine' => $this->page->mine($user)]);
    }

    public function zone(Request $request): JsonResponse
    {
        $input = $this->read($request, ['zone' => ['present', 'nullable', 'string', Rule::exists('ref_timezones', 'code')->whereNull('deprecated_at')]]);
        if ($input instanceof JsonResponse) {
            return $input;
        }
        $this->choices->saveZone($this->person($request)->identifier(), self::text($input['zone']));

        return new JsonResponse(['mine' => $this->page->mine($this->person($request))]);
    }

    /** The quick mute, from the page and from the bell (Doc 07 FR-26, K09). */
    public function mute(Request $request): JsonResponse
    {
        $input = $this->read($request, ['for' => ['present', 'nullable', 'string', 'in:1h,2h,today']]);
        if ($input instanceof JsonResponse) {
            return $input;
        }
        /** @var '1h'|'2h'|'today'|null $for */
        $for = $input['for'];
        $until = $this->choices->mute($this->person($request)->identifier(), $for);

        return new JsonResponse(['until' => $until?->utc()->toIso8601ZuluString(), 'said' => $until?->format('H:i'), 'zone' => $this->choices->zone($this->person($request)->identifier())]);
    }

    public function setDefault(Request $request, RoleDefaults $defaults, string $role): JsonResponse
    {
        abort_unless(Role::query()->whereNull('deleted_at')->whereKey($role)->exists(), 404);
        $input = $this->read($request, $this->cell() + ['on' => ['present', 'nullable', 'boolean']]);
        if ($input instanceof JsonResponse) {
            return $input;
        }
        if (! $defaults->set($role, (string) self::text($input['family']), (string) self::text($input['channel']), $input['on'] === null ? null : (bool) $input['on'], $this->person($request))) {
            $this->nothingChanged($request);
        }

        return new JsonResponse(['shown' => $this->page->role($role)]);
    }

    public function mandate(Request $request, RoleDefaults $defaults, PendingChanges $pending, string $role): JsonResponse
    {
        $name = Role::query()->whereNull('deleted_at')->whereKey($role)->value('name');
        abort_if($name === null, 404);
        $input = $this->read($request, $this->cell() + ['mandated' => ['required', 'boolean'], 'reason' => ['present', 'nullable', 'string', 'max:300']]);
        if ($input instanceof JsonResponse) {
            return $input;
        }
        [$family, $channel, $on, $reason] = [(string) self::text($input['family']), (string) self::text($input['channel']), (bool) $input['mandated'], (string) self::text($input['reason'])];
        if ($on && $reason === '') {
            return $this->refused('reason', (string) __('notifications.refused.reason'), status: 422);
        }
        if ($pending->needed()) {
            try {
                $pending->ask('notification.mandate', ['role' => $role, 'family' => $family, 'channel' => $channel, 'mandated' => $on, 'reason' => $reason, 'was' => $this->choices->role($role)[$family][$channel]['mandated'] ?? false], [
                    'family' => (string) __(Families::all()[$family]['label']), 'role' => is_string($name) ? $name : '', 'state' => (string) __('notifications.roles.'.($on ? 'pending_on' : 'pending_off'), ['channel' => __('notifications.channel.'.$channel)]),
                ], $this->person($request));
            } catch (ChangeRefused $refused) {
                return $this->refused($refused->reason, (string) __('settings.pending.'.$refused->reason));
            }
            $this->nothingChanged($request);

            return new JsonResponse(['waits' => true, 'shown' => $this->page->role($role)], 202);
        }
        if (! $defaults->mandate($role, $family, $channel, $on, $reason, $this->person($request))) {
            $this->nothingChanged($request);
        }

        return new JsonResponse(['shown' => $this->page->role($role)]);
    }

    /** @return array<string, list<mixed>> */
    private function cell(): array
    {
        return ['family' => ['required', 'string', Rule::in(array_keys(Families::all()))], 'channel' => ['required', 'string', Rule::in(Families::CHANNELS)]];
    }
}
