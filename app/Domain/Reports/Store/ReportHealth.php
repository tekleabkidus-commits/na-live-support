<?php

declare(strict_types=1);

namespace App\Domain\Reports\Store;

use App\Domain\Reports\Sources\EventTime;
use App\Domain\Reports\Support\Cast;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * How far the numbers can be trusted right now, for the badge and the banner on every report (NFR-06, FS-01, FS-02).
 *
 * state: verified · drift (the last check found differences: which families) · renewing (being built again, how far) ·
 * unchecked (no check yet, or none since the numbers were built again, or the last one is too old)
 */
final class ReportHealth
{
    /** Twice the budget of NFR-03: beyond this the numbers are called behind, on the pages and in the log. */
    public const LAG_SECONDS = 120;

    /** The check runs every night; after a day and a half without one the badge goes. */
    private const CHECK_IS_OLD = 129_600;

    public function __construct(private readonly TenantContext $context, private readonly ReportState $state, private readonly Touches $touches, private readonly ReportClock $clock) {}

    /** @return array{state: string, checked_at_us: ?int, clean_at_us: ?int, families: list<string>, lag_seconds: int, lagging: bool, renewing: ?array{since_us: int, percent: int}, as_of_us: ?int} */
    public function now(): array
    {
        $tenantId = $this->context->tenantId();
        $now = $this->clock->nowUs();
        /** @var object{us: int|string, drifted: int|string, families: string}|null $last */
        $last = DB::selectOne('SELECT '.EventTime::us('ran_at').' AS us, drifted, families FROM report_checks WHERE tenant_id = ? ORDER BY ran_at DESC, id DESC LIMIT 1', [$tenantId]);
        /** @var object{us: int|string}|null $clean */
        $clean = DB::selectOne('SELECT '.EventTime::us('ran_at').' AS us FROM report_checks WHERE tenant_id = ? AND drifted = 0 ORDER BY ran_at DESC, id DESC LIMIT 1', [$tenantId]);
        $renewing = $this->renewing();
        $settled = Cast::int($this->state->get('settled')['at_us'] ?? 0);
        $lag = $this->touches->lagSeconds();
        $projected = Cast::int($this->state->get('projected')['at_us'] ?? 0);

        return [
            'state' => match (true) {
                $renewing !== null => 'renewing',
                $last === null || (int) $last->us < $settled || $now - (int) $last->us > self::CHECK_IS_OLD * 1_000_000 => 'unchecked',
                (int) $last->drifted > 0 => 'drift',
                default => 'verified',
            },
            'checked_at_us' => $last === null ? null : (int) $last->us,
            'clean_at_us' => $clean === null ? null : (int) $clean->us,
            'families' => $last === null ? [] : Cast::pgArray($last->families),
            'lag_seconds' => $lag,
            'lagging' => $renewing === null && $lag > self::LAG_SECONDS,
            'renewing' => $renewing,
            'as_of_us' => $projected === 0 ? null : $projected,
        ];
    }

    /**
     * A first filling or a rebuild that is under way.
     *
     * @return array{since_us: int, percent: int}|null
     */
    private function renewing(): ?array
    {
        $run = $this->state->get('rebuilding');
        if ($run === []) {
            $move = $this->state->get('renewing');

            return $move === [] ? null : ['since_us' => Cast::int($move['since_us'] ?? 0), 'percent' => 0];
        }
        $objects = max(1, Cast::int($run['objects'] ?? 1));

        return ['since_us' => Cast::int($run['since_us'] ?? 0), 'percent' => max(0, min(99, 100 - (int) ceil($this->touches->waiting() / $objects * 100)))];
    }
}
