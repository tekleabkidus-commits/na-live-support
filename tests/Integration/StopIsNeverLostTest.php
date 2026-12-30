<?php

declare(strict_types=1);

use App\Console\Concerns\StopsWhenAsked;
use Illuminate\Console\Command;
use Illuminate\Console\Signals;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Process\Process;

/*
|--------------------------------------------------------------------------
| A program that runs on and on never misses the request to stop (ADR 0024, ADR 0007)
|--------------------------------------------------------------------------
|
| A deploy sends SIGTERM once. PHP before 8.4.27 forgets a signal that arrives while a call is
| failing, and a database that is away makes every call fail. So these programs do not let PHP
| call them in the middle of something: the signal waits, and they collect it between two steps.
|
*/

/** A "database" that takes each connection, says nothing for a second and hangs up. @return array{0: Process, 1: string} */
function databaseThatHangsUp(): array
{
    $peer = new Process([PHP_BINARY, '-r', '
        $server = stream_socket_server("tcp://127.0.0.1:0");
        echo stream_socket_get_name($server, false), "\n";
        while ($client = @stream_socket_accept($server, -1)) { echo "connection\n"; sleep(1); fclose($client); }
    ']);
    $peer->setTimeout(120)->start();
    $peer->waitUntil(static fn (string $type, string $line): bool => str_contains($line, ':'));

    return [$peer, substr((string) strrchr(trim(explode("\n", $peer->getOutput())[0]), ':'), 1)];
}

it('stops at the first request, also when it arrives while the database call is failing', function (string $command): void {
    [$peer, $port] = databaseThatHangsUp();
    // APP_ENV: the framework listens to no signal under `testing`.
    $program = new Process([PHP_BINARY, 'artisan', ...explode(' ', $command)], base_path(), ['APP_ENV' => 'local', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => $port], timeout: 90);

    try {
        $program->start();
        $program->waitUntil(static fn (string $type, string $out): bool => preg_match('/not re.* yet/', $out) === 1);
        // Wait for the next call to begin, and ask in the middle of it.
        $peer->getOutput(); // takes in what is still on its way, so that it is cleared too
        $peer->clearOutput();
        $until = hrtime(true) + 20e9;
        while (! str_contains($peer->getOutput(), 'connection') && hrtime(true) < $until) {
            usleep(20_000);
        }
        usleep(300_000);
        $program->signal(SIGTERM);

        $until = hrtime(true) + 10e9;
        while ($program->isRunning() && hrtime(true) < $until) {
            usleep(50_000);
        }
        expect($program->isRunning())->toBeFalse('the first request to stop was lost: '.$program->getOutput())
            ->and($program->getExitCode())->toBe(0);
    } finally {
        $program->stop(1);
        $peer->stop(0);
    }
})->with(['lanes:supervise --interval=1', 'outbox:relay']);

it('the request waits until the program asks for it, whatever PHP is doing when it arrives', function (): void {
    $command = new class extends Command
    {
        use StopsWhenAsked;

        protected $signature = 'fixture:runs-on';

        /** @var list<bool> */
        public array $seen = [];

        public function handle(): int
        {
            $this->listenForStop();
            $this->seen[] = $this->stopAsked();
            posix_kill((int) getmypid(), SIGTERM);
            usleep(1000);
            $this->seen[] = $this->stopping;
            $this->seen[] = $this->stopAsked();

            return self::SUCCESS;
        }
    };
    $command->setLaravel(app());
    $async = pcntl_async_signals();
    $resolver = (new ReflectionProperty(Signals::class, 'availabilityResolver'))->getValue();
    Signals::resolveAvailabilityUsing(static fn (): bool => true);

    try {
        // An application of its own, with its own list of signal handlers.
        $application = new Symfony\Component\Console\Application;
        $application->setAutoExit(false);
        $command->setApplication($application);
        $command->run(new Symfony\Component\Console\Input\ArrayInput([]), new Symfony\Component\Console\Output\NullOutput);
    } finally {
        Signals::resolveAvailabilityUsing($resolver);
        pcntl_signal(SIGTERM, SIG_DFL);
        pcntl_signal(SIGINT, SIG_DFL);
        pcntl_async_signals($async);
    }

    // Asked for: not yet. Arrived, but nobody asked: PHP told nobody. Asked for: yes.
    expect($command->seen)->toBe([false, false, true]);
});

it('no program of ours listens for a signal in another way', function (): void {
    $places = [];
    foreach (Finder::create()->files()->in(app_path())->name('*.php') as $file) {
        if (preg_match('/->trap\(|pcntl_signal\(|SignalableCommandInterface/', $file->getContents()) === 1) {
            $places[] = $file->getRelativePathname();
        }
    }

    sort($places);

    // Limits: `ops:doctor` gives each of its checks a time limit with SIGALRM. It is short and asks nobody to stop.
    expect($places)->toBe(['Console/Concerns/StopsWhenAsked.php', 'Support/Operations/Limits.php']);
});
