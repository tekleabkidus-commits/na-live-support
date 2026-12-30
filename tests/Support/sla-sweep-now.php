<?php

declare(strict_types=1);

/*
| One pass of the SLA timers by a process of its own, past the lock of the command: php tests/Support/sla-sweep-now.php
| Prints what the pass did, as JSON.
*/

require __DIR__.'/../bootstrap.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

echo json_encode(app(App\Domain\Sla\Timers\SlaTimerSweep::class)->sweep(), JSON_THROW_ON_ERROR);
