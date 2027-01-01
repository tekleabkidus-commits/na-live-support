<?php

declare(strict_types=1);

namespace App\Domain\Reports\Sources;

use App\Domain\Reports\Store\Fact;
use App\Domain\Reports\Store\ReportClock;
use Illuminate\Support\Facades\DB;

/** Doc 02 R-03's quarterly question: which API keys has nobody used for 90 days? +1 when a key falls asleep, −1 when it ends. */
final class TokenFacts implements FactSource
{
    public const TYPE = 'token';

    private const ASLEEP_US = 90 * 86_400_000_000;

    public function __construct(private readonly ReportClock $clock) {}

    public function type(): string
    {
        return self::TYPE;
    }

    public function allIdsSql(): string
    {
        return 'SELECT id::text FROM personal_access_tokens WHERE tenant_id = ?';
    }

    public function within(): string
    {
        return ' AND created_at < ?::timestamptz AND coalesce(revoked_at, expires_at, clock_timestamp()) >= ?::timestamptz';
    }

    public function facts(string $sourceId): array
    {
        /** @var object{used_us: int|string, ended_us: int|string|null}|null $row */
        $row = DB::selectOne('SELECT '.EventTime::us('coalesce(last_used_at, created_at)').' AS used_us, '.EventTime::us('least(revoked_at, expires_at)').' AS ended_us FROM personal_access_tokens WHERE id = ? AND created_at IS NOT NULL', [$sourceId]);
        if ($row === null) {
            return [];
        }
        $asleep = (int) $row->used_us + self::ASLEEP_US;
        $ended = $row->ended_us === null ? null : (int) $row->ended_us;
        $now = $this->clock->nowUs();
        if ($asleep > $now || ($ended !== null && $ended <= $asleep)) {
            return [];
        }
        $facts = [new Fact('token.asleep', $asleep, 1.0, refType: 'token', refId: $sourceId)];
        if ($ended !== null && $ended <= $now) {
            $facts[] = new Fact('token.asleep', $ended, -1.0, refType: 'token', refId: $sourceId);
        }

        return $facts;
    }
}
