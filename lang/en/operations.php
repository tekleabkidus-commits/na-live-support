<?php

declare(strict_types=1);

/*
| The emails of `ops:doctor` about the platform itself (Doc 18 NFR-03). Both languages are sent
| in one email; the sentence of each check is the one the command prints.
*/

return [
    'alert' => [
        'started_subject' => ':app: a problem started',
        'started_intro' => 'These parts have a problem now. You get one more email when it is over.',
        'solved_subject' => ':app: the problem is over',
        'solved_intro' => 'These problems are over.',
        'see_all' => 'To see everything: php artisan ops:doctor',
    ],
];
