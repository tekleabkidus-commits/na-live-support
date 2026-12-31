<?php

declare(strict_types=1);

namespace App\Domain\Settings;

use App\Support\Values\Scalar;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;

/**
 * A value in words: "30 minutes", "On", "Afternoon calendar". One place, so the row, the
 * confirmation, the second person and the import list all read the same.
 *
 * @phpstan-import-type Row from SettingsCatalog
 */
final class SettingValue
{
    /** @param Row $row */
    public function say(array $row, mixed $value): string
    {
        $none = (string) __('settings.screen.empty');
        if ($row['type'] === 'encrypted-string') {
            return (string) __($value === null || $value === '' ? 'settings.screen.secret_unset' : 'settings.screen.secret_set');
        }
        if (is_bool($value)) {
            return (string) __($value ? 'settings.screen.on' : 'settings.screen.off');
        }
        if (is_int($value) || is_float($value)) {
            return number_format($value).($row['unit'] === null ? '' : ($row['unit'] === 'percent' || $row['unit'] === 'permille' ? '' : ' ').__('settings.unit.'.$row['unit']));
        }
        if (is_array($value)) {
            return $value === [] ? (string) __('settings.screen.none') : $this->structure($row, $value);
        }
        if (! is_string($value) || $value === '') {
            return $none;
        }

        return match (true) {
            in_array($value, $row['options'], true) => $this->option($row['key'], $value),
            str_starts_with($row['control'], 'reference:') => $this->reference(substr($row['control'], 10), $value),
            $row['control'] === 'calendar' => $this->named('business_calendars', $value),
            $row['control'] === 'gateway' => $this->named('sms_gateways', $value),
            default => $value,
        };
    }

    public function option(string $key, string $value): string
    {
        $line = "settings.option.{$key}.{$value}";

        return Lang::has($line) ? (string) __($line) : $value;
    }

    public function reference(string $table, string $code): string
    {
        $line = DB::table($table)->where('code', $code)->value('name_i18n_key');
        $name = is_string($line) && Lang::has($line) ? (string) __($line) : $code;

        return $table === 'ref_timezones' && $name !== $code ? $name.' ('.$code.')' : $name;
    }

    /**
     * Why a value was refused, with the limit it broke and which limit that is (B6-S11 J18).
     *
     * @param  Row  $row
     */
    public function refusal(array $row, mixed $value): string
    {
        $said = is_scalar($value) ? (string) $value : '';
        $limit = static fn (float $n): string => number_format($n);
        if (is_numeric($value) && $row['type'] === 'int') {
            if ($row['min'] !== null && $value < $row['min']) {
                return $row['floor'] === 'min'
                    ? __('settings.screen.below_floor', ['value' => $said, 'limit' => $limit($row['min'])]).'. '.__('settings.screen.at_least', ['limit' => $limit($row['min'])])
                    : (string) __('settings.screen.at_least', ['limit' => $limit($row['min'])]);
            }
            if ($row['max'] !== null && $value > $row['max']) {
                return $row['floor'] === 'max'
                    ? __('settings.screen.above_floor', ['value' => $said, 'limit' => $limit($row['max'])]).'. '.__('settings.screen.at_most', ['limit' => $limit($row['max'])])
                    : (string) __('settings.screen.at_most', ['limit' => $limit($row['max'])]);
            }
        }
        if ($row['type'] === 'int' && $row['min'] !== null && $row['max'] !== null) {
            return (string) __('settings.screen.between', ['min' => $limit($row['min']), 'max' => $limit($row['max'])]);
        }

        return (string) __('settings.shell.check_input');
    }

    /**
     * @param  Row  $row
     * @param  array<array-key, mixed>  $value
     */
    private function structure(array $row, array $value): string
    {
        if ($row['control'] === 'time_range') {
            return implode(' – ', array_filter([$value['start'] ?? null, $value['end'] ?? null], 'is_string'));
        }
        if ($row['control'] === 'money') {
            return implode(' ', array_map(static fn (mixed $v): string => is_scalar($v) ? (string) $v : '', [$value['amount'] ?? '', $value['currency'] ?? '']));
        }
        if ($row['control'] === 'criteria') {
            return implode(' · ', array_map(static fn (mixed $c): string => is_array($c) ? Scalar::text($c['label'] ?? '').' ('.Scalar::text($c['weight'] ?? '').')' : '', $value));
        }
        if (array_is_list($value) && array_filter($value, 'is_scalar') === $value) {
            return implode(', ', array_map(strval(...), $value));
        }

        return implode(' · ', array_map(
            static fn (int|string $name, mixed $part): string => (str_ends_with($row['control'], '_per_language') ? __('ref.language.'.$name) : $name).': '.(is_array($part) ? implode(', ', array_filter($part, 'is_scalar')) : (is_scalar($part) ? (string) $part : '')),
            array_keys($value), $value,
        ));
    }

    private function named(string $table, string $id): string
    {
        $name = preg_match('/^[0-9a-f-]{36}$/i', $id) === 1 ? DB::table($table)->where('id', $id)->value('name') : null;

        return is_string($name) ? $name : $id;
    }
}
