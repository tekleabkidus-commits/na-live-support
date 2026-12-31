<?php

declare(strict_types=1);

namespace App\Domain\Settings\Transfer\Areas;

use App\Domain\Notifications\Choices;
use App\Domain\Notifications\Families;
use App\Domain\Notifications\RoleDefaults;
use App\Domain\Settings\Transfer\Area;
use App\Domain\Settings\Transfer\RowRefused;
use App\Domain\Settings\Transfer\Say;
use App\Models\User;
use App\Support\Values\Scalar;
use Illuminate\Support\Facades\DB;

/** What a role hears about by default, and what nobody of it can mute. A role is met by its name. */
final class NotificationsArea implements Area
{
    use Say;

    public function __construct(private readonly RoleDefaults $defaults, private readonly Choices $choices) {}

    public function right(): string
    {
        return 'settings.edit';
    }

    public function items(array $content): array
    {
        $items = [];
        foreach ($content['notifications'] as $role => $families) {
            foreach (is_array($families) ? $families : [] as $family => $ways) {
                foreach (is_array($ways) ? $ways : [] as $way => $value) {
                    $items[$family.'|'.$way.'|'.$role] = $value;
                }
            }
        }

        return $items;
    }

    public function look(string $key, mixed $now, mixed $incoming, array $file): array
    {
        [$family, $way, $role] = self::parts($key);
        if (! Families::has($family) || ! in_array($way, Families::CHANNELS, true) || ! is_array($incoming)) {
            return self::blocked('unknown');
        }

        return $this->role($role) === null ? self::blocked('no_role', ['name' => $role]) : self::ready();
    }

    public function apply(string $key, mixed $value, array $facts, User $by): void
    {
        [$family, $way, $role] = self::parts($key);
        $id = $this->role($role) ?? throw new RowRefused((string) __('transfer.why.no_role', ['name' => $role]));
        $value = is_array($value) ? $value : [];
        DB::transaction(function () use ($id, $family, $way, $value, $by): void {
            $this->defaults->set($id, $family, $way, is_bool($value['on'] ?? null) ? $value['on'] : null, $by);
            $locked = ($value['locked'] ?? false) === true;
            if ($locked || ($this->choices->role($id)[$family][$way]['mandated'] ?? false)) {
                $this->defaults->mandate($id, $family, $way, $locked, Scalar::text($value['reason'] ?? ''), $by);
            }
        });
    }

    public function group(string $key): string
    {
        return 'notifications';
    }

    public function label(string $key): string
    {
        [$family, $way, $role] = self::parts($key);

        return $role.' · '.(Families::has($family) ? __(Families::all()[$family]['label']) : $family).' · '.__('notifications.channel.'.$way);
    }

    public function say(string $key, mixed $value): string
    {
        $value = is_array($value) ? $value : [];

        return ($value['locked'] ?? false) === true
            ? (string) __('notifications.roles.locked')
            : (is_bool($value['on'] ?? null) ? self::onOff($value['on']) : (string) __('transfer.standard'));
    }

    /** @return array{0: string, 1: string, 2: string} */
    private static function parts(string $key): array
    {
        $parts = explode('|', $key, 3);

        return [$parts[0], $parts[1] ?? '', $parts[2] ?? ''];
    }

    private function role(string $name): ?string
    {
        $id = DB::table('roles')->where('name', $name)->whereNull('deleted_at')->value('id');

        return is_string($id) ? $id : null;
    }
}
