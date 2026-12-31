<?php

declare(strict_types=1);

/*
|------------------------------------------------------------------------------
| Pennant on the company's own switch table (Doc 16 T-06; Doc 01 FR-11, ADR 0005)
|------------------------------------------------------------------------------
|
| Not Pennant's stock `features` table: that one keys its rows by a free-form scope
| string and has no tenant_id, so no row security could guard it (C-02, N-01). The
| driver `tenant` (App\Support\Flags\TenantFlagDriver) reads `tenant_feature_flags`,
| and the scope of every question is the company the request or job belongs to
| (App\Providers\ModulesServiceProvider sets that once, for every caller).
|
*/

return [
    'default' => env('PENNANT_STORE', 'tenant'),

    'stores' => [
        'tenant' => [
            'driver' => 'tenant',
        ],

        'array' => [
            'driver' => 'array',
        ],
    ],
];
