<?php

declare(strict_types=1);

/*
| The scheduled `ops:doctor` as a process of its own, on the platform that QuietPlatform::start()
| made: a service that never answers may only hold a process that the test can wait for.
|
|   php tests/Support/doctor-in-trouble.php '{"config.key": value}' [hang] ['{"ENV_NAME": "value"}']
|
| `hang`: the virus scanner takes the question and never comes back. Prints the emails as JSON.
| The environment is there before the platform starts; the config only after it.
*/

require __DIR__.'/../bootstrap.php';

foreach (json_decode($argv[3] ?? '[]', true, flags: JSON_THROW_ON_ERROR) as $name => $value) {
    putenv("{$name}={$value}");
    $_ENV[$name] = $_SERVER[$name] = $value;
}

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
Tests\Support\QuietPlatform::use();
config(json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR));

if (($argv[2] ?? '') === 'hang') {
    $app->instance(App\Domain\Conversations\Media\MediaScanner::class, new class implements App\Domain\Conversations\Media\MediaScanner
    {
        public function scan($stream): never
        {
            [$ours] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            stream_set_timeout($ours, 3600);
            while (true) {
                fread($ours, 1);
            }
        }

        public function maxBytes(): ?int
        {
            return null;
        }
    });
}

Illuminate\Support\Facades\Artisan::call('ops:doctor', ['--scheduled' => true]);

echo json_encode(array_map(
    static fn ($sent): string => (string) $sent->getOriginalMessage()->getTextBody(),
    app('mail.manager')->mailer('array')->getSymfonyTransport()->messages()->all(),
), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
