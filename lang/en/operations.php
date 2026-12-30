<?php

declare(strict_types=1);

/*
| The emails of `ops:doctor` about the platform itself (Doc 18 NFR-03). Both languages are sent
| in one email; the sentence of each check is the one the command prints, in English.
*/

return [
    'alert' => [
        'started_subject' => ':app: a problem started',
        'started_intro' => 'These parts have a problem now. When a part works again, you get one more email. No such email comes for a message, a chat or a disconnected phone that nobody repairs within 24 hours: after that it is only a warning in the full list.',
        'solved_subject' => ':app: the problem is over',
        'solved_intro' => 'These problems are over.',
        'summary_subject' => ':app: what changed in the last hour',
        'summary_intro' => 'These parts changed in the last hour, perhaps several times. This is how they are now.',
        'summary_broken' => 'These still have a problem:',
        'summary_over' => 'These work again:',
        'summary_next' => 'If one of these parts changes again in the next hour, you get one email about it when that hour is over. Any other part is still told at once.',
        'last_of_hour' => 'This was already a full hour of emails. If the same parts change again, you get one email about all of it when the hour is over. Any other part is still told at once.',
        'test_subject' => ':app: this is only a test',
        'test_intro' => 'This is only a test of the alert emails. It came the same way as a real alert, so real alerts are sent to this address too. It says nothing about how the system is now.',
        'see_all' => 'To see everything: php artisan ops:doctor',
    ],
    'telegram' => [
        'dead_token' => 'Telegram refuses the bot token. Connect the bot again with a new token from BotFather.',
        'wrong_answer' => 'Telegram did not answer correctly. Wait some minutes and look again; the bot and its token need no change.',
    ],
];
