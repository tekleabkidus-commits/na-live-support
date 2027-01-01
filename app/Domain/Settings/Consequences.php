<?php

declare(strict_types=1);

namespace App\Domain\Settings;

use App\Domain\Routing\Hours\HoursContract;
use App\Support\Settings\SettingsRepository;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;

/**
 * What a change will do, counted from live rows before anybody saves it (Doc 16 FR-08, FR-10;
 * B6-S11 J08, J09). A key names one of these methods in its `ui.consequence`.
 *
 * Each method answers with a title and lines; `tone` is ok, warn or plain. Nothing here guesses:
 * a number is counted when the panel opens, and the panel says so.
 *
 * @phpstan-type Panel array{title: string, lines: list<array{tone: string, text: string}>}
 */
final class Consequences
{
    public function __construct(private readonly SettingsRepository $settings, private readonly HoursContract $hours) {}

    /** @return Panel|null */
    public function of(string $method, mixed $old, mixed $new): ?array
    {
        $name = lcfirst(str_replace('_', '', ucwords($method, '_')));

        /** @var Panel|null */
        return $name !== 'of' && method_exists($this, $name) ? $this->{$name}($old, $new) : null;
    }

    /** @return Panel|null */
    public function timezone(mixed $old, mixed $new): ?array
    {
        if (! is_string($old) || ! is_string($new) || ! in_array($new, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            return null;
        }
        $now = $this->hours->now();
        $before = new DateTimeZone($old);
        $after = new DateTimeZone($new);
        $minutes = intdiv($after->getOffset($now) - $before->getOffset($now), 60);
        $lines = [self::plain('timezone_zones', ['old' => self::city($old), 'old_offset' => $now->setTimezone($before)->format('P'), 'new' => self::city($new), 'new_offset' => $now->setTimezone($after)->format('P')])];

        $calendar = DB::table('business_calendars')->where('is_tenant_default', true)->value('timezone');
        if ($calendar === null || $calendar === $old) {
            $open = $this->hours->windowFor(null)['open'];
            $there = (new DateTimeImmutable($now->setTimezone($after)->format('Y-m-d').' '.$open, $after))->setTimezone($before)->format('H:i');
            $lines[] = self::line($minutes === 0 ? 'plain' : 'warn', 'timezone_hours', ['open' => $open, 'there' => $there, 'old' => self::city($old)]);
        } else {
            $lines[] = self::plain('timezone_hours_own', ['zone' => is_string($calendar) ? self::city($calendar) : '']);
        }
        $running = DB::table('sla_instance_stages')->whereNull('cleared_at')->where('breached', false)->count();
        $lines[] = self::counted('ok', 'timezone_sla', $running);
        $rules = DB::table('automation_rules')->where('trigger', 'schedule')->where('active', true)->count();
        if ($rules > 0) {
            $lines[] = self::counted('plain', 'timezone_rules', $rules);
        }
        $lines[] = self::plain('timezone_sms');

        return [
            'title' => $minutes === 0 ? self::text('timezone_same') : self::text('timezone_title', ['shift' => self::shift($minutes)]),
            'lines' => $lines,
        ];
    }

    /** @return Panel|null */
    public function defaultLanguage(mixed $old, mixed $new): ?array
    {
        if (! is_string($new)) {
            return null;
        }
        $missing = app(\App\Domain\Translations\ShippedTexts::class)->missingIn($new);
        $name = (string) __('ref.language.'.$new);

        return ['title' => self::text('language_title'), 'lines' => [
            self::counted($missing === 0 ? 'ok' : 'warn', 'language_missing', $missing, ['language' => $name]),
            self::plain('language_people'),
        ]];
    }

    /** @return Panel */
    public function passwordRule(mixed $old, mixed $new): array
    {
        return ['title' => self::text('password_title'), 'lines' => [self::line('ok', 'password_rule')]];
    }

    /** @return Panel */
    public function passwordAge(mixed $old, mixed $new): array
    {
        $days = is_numeric($new) ? (int) $new : 0;
        $asked = $days === 0 ? 0 : $this->people()->whereRaw('coalesce(password_changed_at, password_set_at, created_at) < clock_timestamp() - make_interval(days => ?)', [$days])->count();

        return ['title' => self::text('password_title'), 'lines' => [self::counted($asked === 0 ? 'ok' : 'warn', 'password_age', $asked)]];
    }

    /** @return Panel */
    public function twoFactor(mixed $old, mixed $new): array
    {
        $roles = array_values(array_filter(is_array($new) ? $new : [], 'is_string'));
        $in = fn () => $this->people()->whereIn('role_id', DB::table('roles')->whereIn('name', $roles)->whereNull('deleted_at')->select('id'));
        $all = $in()->count();
        $have = $in()->whereNotNull('two_factor_confirmed_at')->count();
        $missing = $in()->whereNull('two_factor_confirmed_at')->pluck('id');
        $working = DB::table('agent_statuses')->whereIn('user_id', $missing)->where('status', 'online')->count();
        $days = $this->settings->get('auth.2fa.grace_days');
        $lines = [self::plain('two_factor_body'), self::counted('ok', 'two_factor_ok', $have), self::counted($missing->isEmpty() ? 'ok' : 'warn', 'two_factor_ask', $missing->count(), ['days' => (string) (is_numeric($days) ? $days : 0)])];
        if ($working > 0) {
            $lines[] = self::counted('warn', 'two_factor_shift', $working);
        }

        return ['title' => self::text('two_factor_title', ['count' => number_format($all)]), 'lines' => $lines];
    }

    /** @return Panel */
    public function sessions(mixed $old, mixed $new): array
    {
        $in = DB::table('sessions')->whereNotNull('user_id')->whereIn('user_id', $this->people()->select('id'))->distinct()->count('user_id');

        return ['title' => self::text('sessions_title'), 'lines' => [self::counted('plain', 'sessions', $in)]];
    }

    /** @return Panel */
    public function smsHold(mixed $old, mixed $new): array
    {
        $on = $new === true;
        $count = DB::table('sms_messages')->where('state', $on ? 'queued' : 'held')->count();

        return ['title' => self::text('sms_hold_title'), 'lines' => [self::counted($on ? 'warn' : 'plain', $on ? 'sms_hold_on' : 'sms_hold_off', $count)]];
    }

    private function people(): \Illuminate\Database\Query\Builder
    {
        return DB::table('users')->whereNull('disabled_at')->whereNull('service_account_at');
    }

    public static function city(string $zone): string
    {
        $key = 'ref.timezone.'.str_replace('/', '_', $zone);
        $named = \Illuminate\Support\Facades\Lang::has($key) ? (string) __($key) : '';

        return $named !== '' ? $named : str_replace('_', ' ', substr((string) strrchr('/'.$zone, '/'), 1));
    }

    private static function shift(int $minutes): string
    {
        $hours = abs($minutes) / 60;

        return trans_choice('settings.consequence.'.($minutes > 0 ? 'later' : 'earlier'), $hours === 1.0 || $hours === 1 ? 1 : 2, ['count' => rtrim(rtrim(number_format($hours, 2), '0'), '.')]);
    }

    /** @param array<string, string> $replace */
    private static function text(string $key, array $replace = []): string
    {
        return (string) __('settings.consequence.'.$key, $replace);
    }

    /**
     * @param  array<string, string>  $replace
     * @return array{tone: string, text: string}
     */
    private static function line(string $tone, string $key, array $replace = []): array
    {
        return ['tone' => $tone, 'text' => self::text($key, $replace)];
    }

    /**
     * @param  array<string, string>  $replace
     * @return array{tone: string, text: string}
     */
    private static function plain(string $key, array $replace = []): array
    {
        return self::line('plain', $key, $replace);
    }

    /**
     * @param  array<string, string>  $replace
     * @return array{tone: string, text: string}
     */
    private static function counted(string $tone, string $key, int $count, array $replace = []): array
    {
        return ['tone' => $tone, 'text' => trans_choice('settings.consequence.'.$key, $count, ['count' => number_format($count)] + $replace)];
    }
}
