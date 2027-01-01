<?php

declare(strict_types=1);

namespace App\Domain\Notifications;

use App\Domain\Sms\Support\PhoneMask;
use App\Models\User;
use App\Support\Rbac\CapabilityMapProvider;
use App\Support\Settings\LocalTime;
use App\Support\Values\Scalar;
use Illuminate\Support\Facades\DB;

/**
 * The two pages about notices (Doc 16 FR-09, §8, §13; B6-S12): what I get and why, and what a role
 * gets. Every cell is a word and not only a sign, and says which layer decided it.
 *
 * @phpstan-import-type Cell from Resolution
 * @phpstan-import-type RoleRow from Choices
 */
final class NoticePage
{
    public function __construct(
        private readonly Choices $choices,
        private readonly RoleDefaults $defaults,
        private readonly CapabilityMapProvider $maps,
        private readonly LocalTime $time,
    ) {}

    /** @return array<string, mixed> */
    public function mine(User $user): array
    {
        $id = $user->identifier();
        $profile = $this->choices->profile($id);
        $roleId = $user->getAttribute('role_id');
        $role = $this->choices->role(is_string($roleId) ? $roleId : null);
        $own = $this->choices->own($id);
        $open = $this->choices->open($profile);
        $rows = [];
        foreach (Families::reaching($this->maps->mapFor($user)) as $key => $family) {
            $cells = Resolution::of($family['on'], $role[$key] ?? [], $own[$key] ?? [], $open);
            $row = ['family' => $key, 'label' => (string) __($family['label']), 'cells' => [], 'lock' => null];
            foreach ($cells as $channel => $cell) {
                $said = $role[$key][$channel] ?? null;
                $row['cells'][$channel] = [
                    'on' => $cell['on'], 'by' => $cell['by'], 'open' => $cell['open'], 'said' => $this->say($cell),
                    'own' => $own[$key][$channel] ?? null, 'mandated' => $said['mandated'] ?? false,
                    'why' => [
                        ['of' => (string) __('notifications.why.platform'), 'is' => $this->onOff(in_array($channel, $family['on'], true))],
                        ['of' => (string) __('notifications.why.role'), 'is' => ($said['on'] ?? null) === null ? (string) __('notifications.why.not_set') : $this->onOff($said['on'])],
                        ['of' => (string) __('notifications.why.own'), 'is' => isset($own[$key][$channel]) ? $this->onOff($own[$key][$channel]) : (string) __('notifications.why.follows')],
                    ],
                    'result' => $this->result($channel, $cell, $said['mandated'] ?? false),
                ];
                if ($said !== null && $said['mandated']) {
                    $row['lock'] = [
                        'channel' => $channel, 'by' => (string) __('notifications.lock.by', ['person' => $said['by'] ?? (string) __('notifications.lock.somebody'), 'time' => $said['at'] === null ? '' : $this->time->stamp($said['at'])]),
                        'reason' => (string) $said['reason'],
                        'instead' => $cell['open'] ? null : $this->instead($cells),
                    ];
                }
            }
            $rows[] = $row;
        }
        $until = $profile['muted_until'];

        return [
            'rows' => $rows,
            'hidden' => count(Families::all()) - count($rows),
            'sms' => $this->choices->smsProblem($profile),
            'phone' => $profile['phone'] === null ? null : PhoneMask::display($profile['phone']),
            'consent' => $profile['consent'],
            'zone' => $this->choices->zone($id), 'own_zone' => $profile['zone'],
            'zones' => DB::table('ref_timezones')->whereNull('deprecated_at')->orderBy('code')->pluck('code')->all(),
            'muted' => $until !== null && $until->isFuture() ? $until->setTimezone($this->choices->zone($id))->format('H:i') : null,
            'keep' => count(array_filter($rows, static fn (array $r): bool => $r['lock'] !== null)),
        ];
    }

    /** @return array<string, mixed>|null null when there is no such role */
    public function role(string $roleId): ?array
    {
        $role = null;
        foreach ($this->defaults->roles() as $one) {
            $role = $one['id'] === $roleId ? $one : $role;
        }
        if ($role === null) {
            return null;
        }
        $said = $this->choices->role($roleId);
        $chose = $this->defaults->chose($roleId);
        $rows = [];
        foreach (Families::all() as $key => $family) {
            $row = ['family' => $key, 'label' => (string) __($family['label']), 'cells' => []];
            foreach (Families::CHANNELS as $channel) {
                $set = $said[$key][$channel] ?? null;
                $row['cells'][$channel] = [
                    'platform' => in_array($channel, $family['on'], true), 'role' => $set['on'] ?? null, 'mandated' => $set['mandated'] ?? false, 'reason' => $set['reason'] ?? null,
                    'by' => ($set['mandated'] ?? false) ? (string) __('notifications.lock.by', ['person' => $set['by'] ?? (string) __('notifications.lock.somebody'), 'time' => ($set['at'] ?? null) === null ? '' : $this->time->stamp($set['at'])]) : null,
                    'chose' => $chose[$key][$channel] ?? 0,
                ];
            }
            $rows[] = $row;
        }

        return ['role' => $role, 'rows' => $rows];
    }

    /** @param Cell $cell */
    private function say(array $cell): string
    {
        return (string) __('notifications.cell.'.match (true) {
            $cell['by'] === 'instead' => 'instead',
            $cell['by'] === 'mandate' => $cell['open'] ? 'locked' : 'locked_closed',
            ! $cell['open'] => 'closed',
            default => $cell['by'].($cell['on'] ? '_on' : '_off'),
        });
    }

    private function onOff(bool $on): string
    {
        return (string) __('notifications.why.'.($on ? 'on' : 'off'));
    }

    /** @param Cell $cell */
    private function result(string $channel, array $cell, bool $mandated): string
    {
        $name = (string) __('notifications.channel.'.$channel);

        return (string) __('notifications.result.'.match (true) {
            $cell['by'] === 'instead' => 'instead',
            $mandated && ! $cell['open'] => 'mandate_closed',
            $mandated => 'mandate',
            ! $cell['open'] => 'closed',
            $cell['by'] === 'own' => $cell['on'] ? 'own_on' : 'own_off',
            default => $cell['on'] ? 'default_on' : 'default_off',
        }, ['channel' => $name]);
    }

    /** @param array<string, Cell> $cells */
    private function instead(array $cells): ?string
    {
        foreach ($cells as $channel => $cell) {
            if ($cell['on']) {
                return Scalar::text(__('notifications.channel.'.$channel));
            }
        }

        return null;
    }
}
