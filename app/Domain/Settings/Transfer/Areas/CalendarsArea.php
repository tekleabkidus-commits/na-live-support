<?php

declare(strict_types=1);

namespace App\Domain\Settings\Transfer\Areas;

use App\Domain\Hours\CalendarWriter;
use App\Domain\Settings\Transfer\Area;
use App\Domain\Settings\Transfer\RowRefused;
use App\Domain\Settings\Transfer\Say;
use App\Domain\Sla\Clock\CalendarSnapshot;
use App\Models\User;
use App\Support\Values\Scalar;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Business hours and holidays. A calendar is met by its name, and the one used by default by being
 * that one, whatever it is called. A holiday that is only here stays: an import takes nothing away.
 */
final class CalendarsArea implements Area
{
    use Say;

    private const DEFAULT = '@default';

    public function __construct(private readonly CalendarWriter $calendars) {}

    public function right(): string
    {
        return 'sla.policies.edit';
    }

    public function items(array $content): array
    {
        $items = [];
        foreach ($content['calendars'] as $calendar) {
            $name = ($calendar['default'] ?? false) === true ? self::DEFAULT : Scalar::text($calendar['name'] ?? '');
            $items['hours|'.$name] = array_diff_key($calendar, ['holidays' => true]);
            foreach (is_array($calendar['holidays'] ?? null) ? $calendar['holidays'] : [] as $day) {
                if (is_array($day)) {
                    $items['day|'.$name.'|'.Scalar::text($day['date'] ?? '').'|'.Scalar::text($day['name'] ?? '')] = ['yearly' => ($day['yearly'] ?? false) === true];
                }
            }
        }

        return $items;
    }

    public function look(string $key, mixed $now, mixed $incoming, array $file): array
    {
        $value = is_array($incoming) ? $incoming : [];
        if (str_starts_with($key, 'day|')) {
            return $now === null ? self::ready() : self::blocked('day_differs'); // the door knows a holiday as it is or not at all
        }
        try {
            /** @var array<int|string, list<array{open: string, close: string}>> $weekdays what is not of this shape is refused by the clock itself */
            $weekdays = is_array($value['weekdays'] ?? null) ? $value['weekdays'] : [];
            CalendarSnapshot::fromArray(['timezone' => Scalar::text($value['timezone'] ?? ''), 'weekdays' => $weekdays, 'holidays' => []]);
        } catch (Throwable) {
            return self::blocked('invalid', ['sentence' => (string) __('settings.shell.check_input')]);
        }
        $department = $value['department'] ?? null;

        return is_string($department) && $this->department($department) === null ? self::warn('no_department', ['name' => $department]) : self::ready();
    }

    public function apply(string $key, mixed $value, array $facts, User $by): void
    {
        $parts = explode('|', $key);
        $id = $this->idOf($parts[1] ?? '');
        $value = is_array($value) ? $value : [];
        if ($parts[0] === 'day') {
            if ($id === null) {
                throw new RowRefused((string) __('transfer.why.no_calendar'));
            }
            $this->calendars->addHoliday($id, $parts[2] ?? '', implode('|', array_slice($parts, 3)), ($value['yearly'] ?? false) === true, $by->identifier());

            return;
        }
        /** @var array<int|string, list<array{open: string, close: string}>> $weekdays CalendarWriter checks the shape */
        $weekdays = is_array($value['weekdays'] ?? null) ? $value['weekdays'] : [];
        $department = is_string($value['department'] ?? null) ? $this->department($value['department']) : null;
        [$name, $zone] = [Scalar::text($value['name'] ?? ''), Scalar::text($value['timezone'] ?? '')];
        if ($id === null) {
            $this->calendars->create($name, $zone, $weekdays, $by->identifier(), ($value['default'] ?? false) === true, $department);
        } else {
            $this->calendars->update($id, ['name' => $name, 'timezone' => $zone, 'weekdays' => $weekdays] + ($department === null ? [] : ['department_id' => $department]), $by->identifier());
        }
    }

    public function group(string $key): string
    {
        return 'hours';
    }

    public function label(string $key): string
    {
        $parts = explode('|', $key);
        $name = ($parts[1] ?? '') === self::DEFAULT ? (string) __('transfer.calendar.default') : ($parts[1] ?? '');

        return $parts[0] === 'day' ? implode('|', array_slice($parts, 3)).' · '.($parts[2] ?? '').' · '.$name : (string) __('transfer.calendar.hours', ['name' => $name]);
    }

    public function say(string $key, mixed $value): string
    {
        if (! is_array($value)) {
            return self::short('');
        }
        if (str_starts_with($key, 'day|')) {
            return (string) __(($value['yearly'] ?? false) === true ? 'transfer.calendar.yearly' : 'transfer.calendar.once');
        }
        $days = [];
        foreach (is_array($value['weekdays'] ?? null) ? $value['weekdays'] : [] as $day => $spans) {
            $times = [];
            foreach (is_array($spans) ? $spans : [] as $span) {
                $times[] = is_array($span) ? Scalar::text($span['open'] ?? '').'–'.Scalar::text($span['close'] ?? '') : '';
            }
            $days[] = __('transfer.calendar.day.'.$day).' '.($times === [] ? __('transfer.calendar.closed') : implode(', ', $times));
        }

        return Scalar::text($value['name'] ?? '').' · '.Scalar::text($value['timezone'] ?? '').($days === [] ? '' : ' · '.implode('; ', $days));
    }

    private function idOf(string $name): ?string
    {
        $id = DB::table('business_calendars')->where('active', true)->where($name === self::DEFAULT ? ['is_tenant_default' => true] : ['name' => $name])->orderBy('id')->value('id');

        return is_string($id) ? $id : null;
    }

    private function department(string $name): ?string
    {
        $id = DB::table('departments')->where('name', $name)->whereNull('deleted_at')->value('id');

        return is_string($id) ? $id : null;
    }
}
