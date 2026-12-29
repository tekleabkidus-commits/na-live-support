<?php

declare(strict_types=1);

/*
| `sms:release-held` in the middle of its work, for the test that kills it hard: it takes the
| lock as every run does, says "working" and never comes back.
*/

require __DIR__.'/../bootstrap.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

Illuminate\Support\Facades\DB::listen(static function ($event): void {
    if (str_contains($event->sql, 'pg_try_advisory_lock')) {
        echo 'working';
        sleep(3600);
    }
});
Illuminate\Support\Facades\Artisan::call('sms:release-held');
