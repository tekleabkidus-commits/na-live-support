<?php

declare(strict_types=1);

namespace App\Domain\Audit\Reading;

use App\Domain\Audit\Registry\AuditMatrix;
use Illuminate\Support\Facades\DB;

/**
 * Which entries are simply not there for somebody without customers.rg_flag.view (Doc 17 FR-06;
 * Doc 08 BR-03: absence, not a lock), as SQL on `audit_log a`:
 *
 *  - every entry of a key that is about responsible gaming;
 *  - one entry of an ordinary key whose payload says it, such as a ticket that was held;
 *  - an entry of a ticket, conversation or customer that names the responsible-gaming queue.
 *
 * Every reader of the log asks here: the page, counts, traces, histories, exports, the preview of
 * a hold and a customer's own package.
 */
final class Absence
{
    /** @return array{0: string, 1: list<string>} */
    public static function sql(): array
    {
        $keys = AuditMatrix::absentKeys();
        $where = ['a.action_key NOT IN ('.implode(',', array_fill(0, count($keys), '?')).')'];
        $bindings = $keys;
        foreach (AuditMatrix::absentWhen() as $key => $fields) {
            $says = [];
            $bindings[] = $key;
            foreach ($fields as $field => $value) {
                $says[] = 'a.payload @> ?::jsonb';
                $bindings[] = json_encode([$field => $value], JSON_THROW_ON_ERROR);
            }
            $where[] = 'NOT (a.action_key = ? AND ('.implode(' OR ', $says).'))';
        }
        /** @var list<string> $queues */
        $queues = DB::table('queues')->where('is_rg', true)->pluck('id')->all();
        foreach ($queues as $queue) {
            $where[] = "NOT (a.entity IN ('ticket', 'conversation', 'customer') AND a.secondary_objects IS NOT NULL AND a.secondary_objects @> ?::jsonb)";
            $bindings[] = json_encode([['type' => 'queue', 'id' => $queue]], JSON_THROW_ON_ERROR);
        }

        return [implode(' AND ', $where), $bindings];
    }
}
