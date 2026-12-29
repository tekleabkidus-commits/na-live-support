<?php

declare(strict_types=1);

return [
    // The value of the registered setting `ops.alert_email`: who is told by `ops:doctor`
    // when a problem starts and when it ends. Empty: nobody. One address for the whole
    // platform, so it cannot live in the settings table, which belongs to one company.
    'alert_email' => env('OPS_ALERT_EMAIL'),

    // How long `ops:doctor` waits, in seconds. A service that takes the call and never answers
    // must not stop the alarms. These limits are for this command only.
    'limits' => [
        'connect' => 3,    // to open a connection to a service
        'answer' => 5,     // for one answer of a service
        'database' => 10,  // for one query
        'scanner' => 15,   // for one virus scan
        'mail' => 15,      // for an answer while an email is sent
        'slow' => 10,      // when our own side alone took so long, one email at the end tells everything
        'whole_run' => 30, // after this the scheduled run starts no new look, and tells what it knows
        'kill' => 90,      // and after this it is stopped, wherever it is (shorter than its lock of 5 minutes)
    ],

    // A service on the internet that fails is asked once more, so many seconds later.
    'ask_again_after' => 2,

    // The mail account also carries invitations and password resets. After so many emails in one
    // hour, what has just been told is held back and comes in ONE email when the hour is over.
    // A part that was in no email of the last hour is always told at once.
    'emails_per_hour' => 4,

    // A problem starts at the first number and is over below the second one. In between nothing
    // is said, or a number that moves around the limit would send an email every minute.
    'started_over' => [
        'jobs' => [1000, 500],       // work waiting in one line
        'events' => [60, 30],        // seconds that an event waits
        'replies' => [5, 3],         // minutes that a reply waits
        'telegram' => [100, 50],     // messages that Telegram cannot deliver
    ],
];
