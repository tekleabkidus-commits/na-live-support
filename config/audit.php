<?php

declare(strict_types=1);

/*
|------------------------------------------------------------------------------
| The audit engine (Doc 17, ADR 0071)
|------------------------------------------------------------------------------
*/

return [
    'chain' => [
        // Which canonical form a day's links use (docs/AUDIT-CANONICAL-FORM.md). While `next` is
        // set, every link is hashed in both forms, and the seal names both (EC-07).
        'version' => 1,
        'next' => null,
        // Entries linked in one transaction.
        'batch' => 500,
    ],

    'verify' => [
        // Share of a company's sealed days that the nightly check walks (at least one, plus yesterday).
        'sample_percent' => (int) env('AUDIT_VERIFY_SAMPLE_PERCENT', 5),
        'max_minutes' => 25,
    ],

    // FR-12: the daily seals can be written to a place outside this system. Off until somebody
    // chooses one (docs/runbooks/audit-anchoring.md). The credentials need only the right to add.
    'anchor' => [
        'driver' => env('AUDIT_ANCHOR_DRIVER'), // null | http | s3
        'http' => [
            'endpoint' => env('AUDIT_ANCHOR_URL'),
            'token' => env('AUDIT_ANCHOR_TOKEN'),
        ],
        's3' => [
            'bucket' => env('AUDIT_ANCHOR_BUCKET'),
            'region' => env('AUDIT_ANCHOR_REGION', 'auto'),
            'endpoint' => env('AUDIT_ANCHOR_ENDPOINT'),
            'key' => env('AUDIT_ANCHOR_KEY'),
            'secret' => env('AUDIT_ANCHOR_SECRET'),
            'lock_years' => (int) env('AUDIT_ANCHOR_LOCK_YEARS', 7),
        ],
    ],

    // OFF until the owner switches them on: these delete data for good. `--dry-run` shows what
    // would go. docs/runbooks/retention-switches.md says what each one deletes.
    'retention' => [
        'scheduled' => (bool) env('AUDIT_RETENTION_SCHEDULED', false),
        'messages_scheduled' => (bool) env('MESSAGES_RETENTION_SCHEDULED', false),
        'floor_months' => 24,
    ],

    'exports' => [
        'expire_hours' => 72,
        'max_entries' => 200_000,
        'link_minutes' => 10,
    ],

    'privacy' => [
        'media_link_minutes' => 15,
        // Until Doc 18's backup catalogue exists: how long the oldest backup is kept.
        'backup_expiry_days' => (int) env('BACKUP_RETENTION_DAYS', 35),
    ],
];
