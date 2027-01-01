<?php

declare(strict_types=1);

namespace App\Http\Controllers\Inbox;

/** The two fields of the dialogs that name a place (Doc 06 FR-12, FR-22): a department, and a queue of it. */
final class PlaceFields
{
    /** @return array<string, list<string>> */
    public static function rules(bool $departmentRequired): array
    {
        return [
            'department_id' => $departmentRequired ? ['required', 'string', 'uuid'] : ['sometimes', 'nullable', 'string', 'uuid'],
            'queue_id' => ['sometimes', 'nullable', 'string', 'uuid'],
        ];
    }
}
