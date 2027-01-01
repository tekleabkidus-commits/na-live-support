<?php

declare(strict_types=1);

namespace App\Domain\Settings\Transfer\Areas;

use App\Domain\Modules\ModuleCatalog;
use App\Domain\Modules\ModuleSwitches;
use App\Domain\Modules\SwitchBoard;
use App\Domain\Modules\SwitchRefused;
use App\Domain\Settings\Transfer\Area;
use App\Domain\Settings\Transfer\RowRefused;
use App\Domain\Settings\Transfer\Say;
use App\Models\User;
use App\Support\Flags\FlagStoreUnavailable;
use App\Support\Values\Scalar;

/** The module switches. What a flip takes along that is not in the file itself is said before. */
final class FlagsArea implements Area
{
    use Say;

    public function __construct(private readonly ModuleCatalog $catalog, private readonly ModuleSwitches $switches, private readonly SwitchBoard $board) {}

    public function right(): string
    {
        return 'features.toggle';
    }

    public function items(array $content): array
    {
        // On from what is needed to what needs it, then off the other way round: nothing in the list takes along what stands further down.
        $on = array_filter($content['flags'], static fn (mixed $v): bool => $v === true);

        return $on + array_reverse(array_diff_key($content['flags'], $on), true);
    }

    public function look(string $key, mixed $now, mixed $incoming, array $file): array
    {
        $entry = $this->catalog->entry($key);
        if ($entry === null || ! is_bool($incoming)) {
            return self::blocked('unknown');
        }
        if (! $entry['tenant_toggleable'] || ($entry['kind'] ?? null) === 'stop') {
            return self::blocked('held');
        }
        $plan = $this->switches->plan($key, $incoming);
        $moves = array_values(array_filter($incoming ? $plan->needs : $plan->also, static fn (string $module): bool => ($file['flags'][$module] ?? null) !== $incoming));
        $names = implode(', ', array_map($this->board->name(...), $moves));
        if ($incoming) {
            return $moves === [] ? self::ready() : self::warn('flag_needs', ['modules' => $names, 'moves' => $moves]);
        }
        $channels = $this->catalog->customerChannels();
        if (in_array($key, $channels, true)) {
            $left = array_filter($channels, static fn (string $channel): bool => ($file['flags'][$channel] ?? false) === true);

            return $left === [] ? self::blocked('last_channel') : self::warn('flag_channel', ['moves' => $moves]);
        }

        return $moves === [] ? self::warn('flag_off') : self::warn('flag_takes', ['modules' => $names, 'moves' => $moves]);
    }

    public function apply(string $key, mixed $value, array $facts, User $by): void
    {
        $told = array_filter(is_array($facts['moves'] ?? null) ? $facts['moves'] : [], is_string(...));
        $plan = $this->switches->plan($key, $value === true);
        $moves = $value === true ? $plan->needs : $plan->also;
        if (array_diff($moves, $told) !== []) {
            throw new RowRefused((string) __('transfer.why.flag_moves', ['modules' => implode(', ', array_map($this->board->name(...), $moves))]));
        }
        try {
            $this->switches->flip($key, $value === true, $by->identifier(), (string) __('transfer.flag_reason'), $moves, alone: true);
        } catch (SwitchRefused $refused) {
            throw new RowRefused((string) __($refused->reason === 'confirm_last_channel' ? 'transfer.why.last_channel' : 'flags.refusal.'.$refused->reason), previous: $refused);
        } catch (FlagStoreUnavailable $away) {
            throw new RowRefused((string) __('flags.refusal.store'), previous: $away);
        }
    }

    public function group(string $key): string
    {
        return 'flags';
    }

    public function label(string $key): string
    {
        return $this->catalog->entry($key) === null ? $key : $this->board->name($key);
    }

    public function say(string $key, mixed $value): string
    {
        return is_bool($value) ? self::onOff($value) : Scalar::text($value);
    }
}
