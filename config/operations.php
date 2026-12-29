<?php

declare(strict_types=1);

return [
    // The value of the registered setting `ops.alert_email`: who is told by `ops:doctor`
    // when a problem starts and when it ends. Empty: nobody. One address for the whole
    // platform, so it cannot live in the settings table, which belongs to one company.
    'alert_email' => env('OPS_ALERT_EMAIL'),
];
