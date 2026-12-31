<?php

declare(strict_types=1);

namespace App\Domain\Reports\Store;

use App\Support\Settings\SettingsRepository;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Throwable;

/** The company's time zone and the database's "now" — the only two clocks of this module (C-11, P15-4). */
final class ReportClock
{
    public function __construct(private readonly SettingsRepository $settings) {}

    public function timezone(): string
    {
        $zone = $this->settings->get('tenant.display_timezone');

        try {
            return is_string($zone) && $zone !== '' ? (new DateTimeZone($zone))->getName() : 'UTC';
        } catch (Throwable) {
            return 'UTC';
        }
    }

    public function nowUs(): int
    {
        /** @var object{us: int|string} $row */
        $row = DB::selectOne('SELECT (extract(epoch from clock_timestamp()) * 1000000)::bigint AS us');

        return (int) $row->us;
    }
}
