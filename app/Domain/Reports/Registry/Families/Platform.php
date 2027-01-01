<?php

declare(strict_types=1);

namespace App\Domain\Reports\Registry\Families;

use App\Domain\Reports\Registry\Measure;
use App\Domain\Reports\Registry\MetricBook;

/** What Documents 02, 03, 04 and 17 hand over: numbers about the platform itself, for people with the scope All. */
final class Platform
{
    public static function write(MetricBook $book): void
    {
        $all = ['company_wide'];
        $book->rate('signin.failure_rate', 'platform', new Measure('signin.failed'), new Measure('signin.succeeded'), [], 'down', notes: $all, kind: 'share');
        $book->count('signin.failures', 'platform', 'signin.failed', ['reason'], better: 'down', splits: 'reason', notes: $all);
        $book->count('rights.high_risk', 'platform', 'rights.high_risk', ['permission'], splits: 'permission', notes: $all);
        $book->count('rights.denied', 'platform', 'rights.denied', [], better: 'down', notes: $all, op: 'sum');
        $book->count('tokens.unused', 'platform', 'token.asleep', [], better: 'down', notes: $all, op: 'running');
        $book->count('audit.volume', 'platform', 'audit.written', [], notes: $all, op: 'sum');
        $book->count('automation.guarded', 'platform', 'automation.guarded', ['rule'], better: 'down', notes: $all);
        $book->count('exports.transcripts', 'platform', 'export.transcript', [], notes: $all);
        $book->count('retention.runs', 'platform', 'retention.ran', [], notes: $all);
        $book->count('sms.gateway_changes', 'platform', 'sms.gateway_change', ['gateway', 'status'], splits: 'status', notes: $all);
    }
}
