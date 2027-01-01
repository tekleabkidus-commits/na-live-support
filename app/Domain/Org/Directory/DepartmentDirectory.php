<?php

declare(strict_types=1);

namespace App\Domain\Org\Directory;

use Illuminate\Support\Facades\DB;

/**
 * Doc 11 FR-01/FR-02 — the live departments and their open queues, by name, in the reader's language
 * (C-08). It answers WHAT exists; which of them a person may choose is asked by the door that lists them.
 */
final class DepartmentDirectory
{
    /** @return list<array{id: string, name: string, queues: list<array{id: string, name: string}>}> */
    public function live(): array
    {
        $queues = [];
        /** @var object{id: string, name: string, department_id: string} $queue */
        foreach (DB::table('queues')->whereNull('deleted_at')->where('is_active', true)->orderBy('position')->orderBy('name')->get(['id', 'name', 'department_id']) as $queue) {
            $queues[$queue->department_id][] = ['id' => $queue->id, 'name' => $queue->name];
        }

        $out = [];
        /** @var object{id: string, name: string} $department */
        foreach (DB::table('departments')->whereNull('deleted_at')->where('is_active', true)->orderBy('position')->orderBy('created_at')->get(['id', 'name']) as $department) {
            $out[] = ['id' => $department->id, 'name' => self::localName($department->name), 'queues' => $queues[$department->id] ?? []];
        }

        return $out;
    }

    /**
     * Names of these departments, deleted ones too: an old ticket still says where it was.
     *
     * @param  list<string>  $ids
     * @return array<string, string>
     */
    public function names(array $ids): array
    {
        $out = [];
        if ($ids !== []) {
            /** @var object{id: string, name: string} $row */
            foreach (DB::table('departments')->whereIn('id', $ids)->get(['id', 'name']) as $row) {
                $out[$row->id] = self::localName($row->name);
            }
        }

        return $out;
    }

    /** `name` is {"en": …, "am": …}: the reader's language, else English, else whatever is there. */
    private static function localName(string $json): string
    {
        $names = array_filter((array) json_decode($json, true), static fn (mixed $name): bool => is_string($name) && $name !== '');
        $name = $names[app()->getLocale()] ?? $names['en'] ?? reset($names);

        return is_string($name) ? $name : '';
    }
}
