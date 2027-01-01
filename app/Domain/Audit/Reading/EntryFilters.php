<?php

declare(strict_types=1);

namespace App\Domain\Audit\Reading;

use App\Domain\Audit\Registry\AuditMatrix;
use App\Support\Audit\AuditActor;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * The questions the viewer can ask (Doc 17 FR-08), in one shape for the page, a saved
 * investigation and an export. Days are UTC days, like the seals.
 *
 * @phpstan-type Filters array{from?: string, to?: string, actor?: string, actor_type?: string, module?: string, actions?: list<string>, object_type?: string, object?: string, visibility?: string, ip?: string, has_reason?: bool, trace?: string}
 */
final class EntryFilters
{
    /**
     * @param  array<array-key, mixed>  $input
     * @return Filters
     */
    public static function from(array $input): array
    {
        $clean = array_filter($input, static fn (mixed $v): bool => $v !== null && $v !== '' && $v !== []);
        if (isset($clean['has_reason'])) {
            $clean['has_reason'] = filter_var($clean['has_reason'], FILTER_VALIDATE_BOOL);
        }
        /** @var Filters $valid */
        $valid = Validator::validate($clean, [
            'from' => ['date_format:Y-m-d'],
            'to' => ['date_format:Y-m-d', 'after_or_equal:from'],
            'actor' => ['uuid'],
            'actor_type' => [Rule::in(array_column(AuditActor::cases(), 'value'))],
            'module' => [Rule::in(array_keys(AuditMatrix::byModule()))],
            'actions' => ['array', 'max:50'],
            'actions.*' => ['string', Rule::in(array_merge(...array_values(AuditMatrix::byModule())))],
            'object_type' => ['string', 'max:64', 'regex:/^[a-z_]+$/'],
            'object' => ['string', 'max:200'],
            'visibility' => [Rule::in([AuditMatrix::STANDARD, AuditMatrix::HIGH])],
            'ip' => ['ip'],
            'has_reason' => ['boolean'],
            'trace' => ['uuid'],
        ]);

        return $valid;
    }

    /**
     * @param  Filters  $filters
     * @return array{0: string, 1: list<mixed>} SQL conditions on `audit_log a`, and their bindings
     */
    public static function sql(array $filters): array
    {
        $where = [];
        $bindings = [];
        $add = static function (string $sql, mixed ...$values) use (&$where, &$bindings): void {
            $where[] = $sql;
            array_push($bindings, ...$values);
        };

        if (isset($filters['from'])) {
            $add("a.occurred_at >= ?::date::timestamp AT TIME ZONE 'UTC'", $filters['from']);
        }
        if (isset($filters['to'])) {
            $add("a.occurred_at < (?::date + 1)::timestamp AT TIME ZONE 'UTC'", $filters['to']);
        }
        if (isset($filters['actor'])) {
            // What the system did for Sara is Sara's as well (BR-05).
            $add('(a.actor_id = ?::uuid OR a.on_behalf_of_id = ?::uuid)', $filters['actor'], $filters['actor']);
        }
        if (isset($filters['actor_type'])) {
            $add('a.actor_type = ?', $filters['actor_type']);
        }
        $actions = $filters['actions'] ?? (isset($filters['module']) ? AuditMatrix::byModule()[$filters['module']] ?? [] : []);
        if ($actions !== []) {
            // By key and not by the stored module: entries from before Doc 17 have none.
            $add('a.action_key IN ('.implode(',', array_fill(0, count($actions), '?')).')', ...$actions);
        }
        if (isset($filters['object']) && Str::isUuid($filters['object'])) {
            if (isset($filters['object_type'])) {
                $add('((a.entity = ? AND a.entity_id = ?::uuid) OR a.secondary_objects @> ?::jsonb)', $filters['object_type'], $filters['object'], json_encode([['type' => $filters['object_type'], 'id' => $filters['object']]], JSON_THROW_ON_ERROR));
            } else {
                $add('(a.entity_id = ?::uuid OR a.secondary_objects @> ?::jsonb)', $filters['object'], json_encode([['id' => $filters['object']]], JSON_THROW_ON_ERROR));
            }
        } else {
            if (isset($filters['object_type'])) {
                $add('a.entity = ?', $filters['object_type']);
            }
            if (isset($filters['object'])) {
                $add('a.object_label = ?', $filters['object']);
            }
        }
        if (isset($filters['visibility'])) {
            $add('a.visibility = ?', $filters['visibility']);
        }
        if (isset($filters['ip'])) {
            $add('a.ip = ?::inet', $filters['ip']);
        }
        if (isset($filters['has_reason'])) {
            $add($filters['has_reason'] ? "(a.reason IS NOT NULL OR a.payload->>'reason' <> '')" : "(a.reason IS NULL AND coalesce(a.payload->>'reason', '') = '')");
        }
        if (isset($filters['trace'])) {
            $add('a.correlation_id = ?::uuid', $filters['trace']);
        }

        return [$where === [] ? 'TRUE' : implode(' AND ', $where), $bindings];
    }
}
