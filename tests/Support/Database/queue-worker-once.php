<?php

declare(strict_types=1);

/*
| The real queue worker (`queue:work --once`) as a process of its own, in the test environment,
| with its database behind the test's forwarder.
|
|   php -d memory_limit=128M tests/Support/Database/queue-worker-once.php <port> <queue>
*/

require __DIR__.'/../../bootstrap.php';

foreach (['DB_HOST' => '127.0.0.1', 'DB_PORT' => (string) $argv[1], 'QUEUE_CONNECTION' => 'redis', 'LOG_CHANNEL' => 'stderr', 'LOG_STDERR_FORMATTER' => Monolog\Formatter\JsonFormatter::class] as $name => $value) {
    putenv("{$name}={$value}");
    $_ENV[$name] = $_SERVER[$name] = $value;
}

$app = require __DIR__.'/../../../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);

exit($kernel->call('queue:work', ['connection' => 'redis', '--once' => true, '--queue' => (string) $argv[2], '--tries' => 1]));
