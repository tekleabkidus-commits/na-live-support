<?php

declare(strict_types=1);

namespace App\Domain\Audit\Chain;

use InvalidArgumentException;

/**
 * The exact text of an entry that its hash is made from (Doc 17 FR-12, T-04, EC-07).
 *
 * docs/AUDIT-CANONICAL-FORM.md describes it so that somebody without this code can make the same
 * hash. A form is never changed: a change is a new version, and for a time every link carries the
 * hash of both. A day keeps the versions of its first link.
 */
final class Canonicalizer
{
    /** The columns, in this order, as SQL gives them (text, numbers, true/false, JSON). */
    public const COLUMNS = <<<'SQL'
        a.id, a.tenant_id, to_char(a.occurred_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"') AS occurred,
        a.action_key, a.module, a.visibility, a.entity, a.entity_id, a.object_label, a.secondary_objects,
        a.actor_type, a.actor_id, a.actor_label, a.on_behalf_of_type, a.on_behalf_of_id, a.on_behalf_of_label,
        a.payload, a.old, a.new, a.reason, host(a.ip) AS ip, a.user_agent, a.correlation_id, a.corrects, a.schema_violation
        SQL;

    private const FIELDS = [
        'id', 'tenant_id', 'occurred', 'action_key', 'module', 'visibility', 'entity', 'entity_id', 'object_label', 'secondary_objects',
        'actor_type', 'actor_id', 'actor_label', 'on_behalf_of_type', 'on_behalf_of_id', 'on_behalf_of_label',
        'payload', 'old', 'new', 'reason', 'ip', 'user_agent', 'correlation_id', 'corrects', 'schema_violation',
    ];

    private const JSON_FIELDS = ['secondary_objects', 'payload', 'old', 'new'];

    public static function entryHash(object $entry, int $version): string
    {
        return hash('sha256', self::text($entry, $version));
    }

    public static function text(object $entry, int $version): string
    {
        $row = (array) $entry;
        $values = [];
        foreach (self::FIELDS as $field) {
            $value = $row[$field] ?? null;
            if (is_string($value) && in_array($field, self::JSON_FIELDS, true)) {
                $value = self::sorted(json_decode($value, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING));
            }
            $values[$field] = $value;
        }
        $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION;

        return match ($version) {
            // Every field, empty ones as null.
            1 => json_encode($values, $flags),
            // The same without empty fields, so that a new column does not change old hashes.
            2 => "v2\n".json_encode(array_filter($values, static fn (mixed $v): bool => $v !== null), $flags),
            default => throw new InvalidArgumentException("Unknown canonical form {$version}."),
        };
    }

    /** The value a day begins with: a day of one company can never be passed off as another's. */
    public static function dayStart(string $tenantId, string $day, int $version): string
    {
        return hash('sha256', "audit-day\n{$version}\n{$tenantId}\n{$day}");
    }

    public static function link(string $previous, string $entryHash): string
    {
        return hash('sha256', $previous.$entryHash);
    }

    private static function sorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::sorted(...), $value);
    }
}
