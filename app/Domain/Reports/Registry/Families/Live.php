<?php

declare(strict_types=1);

namespace App\Domain\Reports\Registry\Families;

use App\Domain\Reports\Registry\MetricBook;

/** FR-05/FR-10: the now-state. Approximate by contract, always labelled live, never in a report or an export (BR-03). */
final class Live
{
    public static function write(MetricBook $book): void
    {
        $book->live('live.waiting', 'team', 'count', ['department', 'queue']);
        $book->live('live.oldest_wait', 'team', 'seconds', ['department', 'queue']);
        $book->live('live.active_chats', 'team', 'count', ['department']);
        $book->live('live.agents_online', 'team', 'count', ['department', 'team']);
        $book->live('live.sla_at_risk', 'sla', 'count', ['department', 'queue']);
        $book->live('live.breaches_today', 'sla', 'count', ['department', 'queue']);
        $book->live('live.alerts', 'team', 'count', ['department']);
    }
}
