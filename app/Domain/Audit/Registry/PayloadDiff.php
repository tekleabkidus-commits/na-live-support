<?php

declare(strict_types=1);

namespace App\Domain\Audit\Registry;

/**
 * Old and new, read from an entry's payload (Doc 17 FR-01).
 *
 * The modules have two spellings: `old`/`new` maps, and pairs like old_status/new_status or
 * from_version/to_version. Both become the same two maps here, at the moment of writing for new
 * entries and at the moment of reading for entries from before Doc 17.
 */
final class PayloadDiff
{
    private const PAIRS = [['old_', 'new_'], ['from_', 'to_'], ['previous_', 'new_'], ['winning_', 'attempted_']];

    /**
     * @param  array<string, mixed>  $payload
     * @return array{old: array<string, mixed>|null, new: array<string, mixed>|null}
     */
    public static function of(array $payload): array
    {
        $old = self::map($payload['old'] ?? null);
        $new = self::map($payload['new'] ?? null);

        foreach (self::PAIRS as [$before, $after]) {
            foreach ($payload as $field => $value) {
                if (! str_starts_with($field, $before)) {
                    continue;
                }
                $name = substr($field, strlen($before));
                if (array_key_exists($after.$name, $payload)) {
                    $label = $name === 'value' && is_string($payload['key'] ?? null) ? $payload['key'] : $name;
                    $old[$label] = $value;
                    $new[$label] = $payload[$after.$name];
                }
            }
        }

        // A value that did not change is not part of the change (FR-04: changed fields only).
        foreach (array_intersect_key($old, $new) as $field => $value) {
            if ($value === $new[$field]) {
                unset($old[$field], $new[$field]);
            }
        }

        return ['old' => $old === [] ? null : $old, 'new' => $new === [] ? null : $new];
    }

    /** @return array<string, mixed> */
    private static function map(mixed $value): array
    {
        if ($value === null) {
            return [];
        }
        if (! is_array($value) || array_is_list($value) && $value !== []) {
            return ['value' => $value];
        }

        /** @var array<string, mixed> $value */
        return $value;
    }
}
