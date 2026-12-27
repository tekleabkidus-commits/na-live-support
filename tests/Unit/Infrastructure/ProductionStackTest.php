<?php

declare(strict_types=1);

/*
| Doc 18 FR-06/FR-12/FR-13/FR-14, ADR 0024: what must stay true of the PRODUCTION files.
| These read files only. The running stack is proven by ci/prod-stack/run.sh (CI Stage 3c).
*/

use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

function repoFile(string $path): string
{
    $contents = file_get_contents(dirname(__DIR__, 3).'/'.$path);
    expect($contents)->toBeString();

    return (string) $contents;
}

/** @return array<string, array<string, mixed>> */
function composeServices(string $path): array
{
    $services = [];
    foreach (Yaml::parse(repoFile($path))['services'] as $name => $service) {
        // Symfony's parser leaves `<<` in place when it holds an anchor with its own `<<`.
        while (isset($service['<<'])) {
            $base = $service['<<'];
            unset($service['<<']);
            $service += $base;
        }
        $services[$name] = $service;
    }

    return $services;
}

/** @return list<string> */
function phpExtensionsIn(string $dockerfile): array
{
    preg_match('/install-php-extensions((?:\s+\\\\?\s*[a-z_]+)+)/', repoFile($dockerfile), $match);
    preg_match_all('/[a-z_]+/', $match[1] ?? '', $names);
    sort($names[0]);

    return $names[0];
}

/**
 * Run the real entrypoint with a complete good environment, changed by $overrides.
 *
 * @param  array<string, string|false>  $overrides
 */
function startProduction(array $overrides = []): Process
{
    $script = str_replace('/app/.env.example', dirname(__DIR__, 3).'/.env.example', repoFile('docker/app/prod-entrypoint.sh'));
    $strong = static fn (string $seed): string => hash('sha256', $seed);

    $process = new Process(['sh', '-c', $script, 'na-entrypoint', 'echo', 'STARTED'], null, [
        ...array_fill_keys(array_keys(getenv()), false),
        'PATH' => (string) getenv('PATH'),
        'APP_ENV' => 'production',
        'APP_DEBUG' => 'false',
        'APP_URL' => 'https://support.fixture.example',
        'APP_KEY' => 'base64:'.base64_encode(str_repeat('k', 32)),
        'DB_PASSWORD' => $strong('app'),
        'DB_PLATFORM_PASSWORD' => $strong('platform'),
        'REDIS_VOLATILE_PASSWORD' => $strong('volatile'),
        'REDIS_DURABLE_PASSWORD' => $strong('durable'),
        'REVERB_APP_KEY' => $strong('reverb-key'),
        'REVERB_APP_SECRET' => $strong('reverb'),
        'MEILISEARCH_KEY' => $strong('search'),
        'AWS_ACCESS_KEY_ID' => $strong('store-user'),
        'AWS_SECRET_ACCESS_KEY' => $strong('store'),
        'TELEGRAM_API_BASE' => 'https://api.telegram.org',
        'ADDIS_AI_BASE_URL' => 'https://api.addisassistant.com/v1',
        'MAIL_HOST' => 'smtp.fixture.example',
        ...$overrides,
    ]);
    $process->run();

    return $process;
}

test('production starts with strong values and refuses everything published or missing', function (): void {
    expect(startProduction()->getOutput())->toBe("STARTED\n");

    preg_match_all('/^(DB_PASSWORD|DB_PLATFORM_PASSWORD|DB_MIGRATOR_PASSWORD|REDIS_VOLATILE_PASSWORD|REDIS_DURABLE_PASSWORD|REVERB_APP_KEY|REVERB_APP_SECRET|MEILISEARCH_KEY|AWS_ACCESS_KEY_ID|AWS_SECRET_ACCESS_KEY)=(.+)$/m', repoFile('.env.example'), $published, PREG_SET_ORDER);
    expect(count($published))->toBeGreaterThanOrEqual(9);

    $refused = array_map(static fn (array $row): array => [$row[1] => $row[2]], $published);
    foreach ([
        ['APP_KEY' => ''],
        ['APP_KEY' => 'base64:short'],
        ['APP_ENV' => 'local'],
        ['APP_DEBUG' => 'true'],
        ['APP_URL' => 'http://support.fixture.example'],
        ['APP_URL' => 'https://localhost'],
        ['DB_PASSWORD' => ''],
        ['DB_PASSWORD' => 'short'],
        ['TELEGRAM_API_BASE' => 'http://telegram-mock:8000'],
        ['MAIL_HOST' => 'mailpit'],
    ] as $bad) {
        $refused[] = $bad;
    }

    foreach ($refused as $bad) {
        $process = startProduction($bad);
        $name = (string) array_key_first($bad);

        expect($process->getExitCode())->toBe(78, "{$name} was accepted")
            ->and($process->getOutput())->toBe('')
            ->and($process->getErrorOutput())->toContain('REFUSING TO START')->toContain($name);
        // It names the setting and never repeats the value.
        if (strlen((string) $bad[$name]) > 8 && ! str_starts_with($name, 'APP_')) {
            expect($process->getErrorOutput())->not->toContain((string) $bad[$name]);
        }
    }
});

test('only the edge is public, and only on 80 and 443', function (): void {
    $published = array_filter(array_map(static fn (array $s): mixed => $s['ports'] ?? null, composeServices('docker/compose.prod.yaml')));

    expect($published)->toBe(['edge' => ['0.0.0.0:80:80', '0.0.0.0:443:443']]);
});

test('only the edge and the egress proxy have a route to the internet', function (): void {
    $networks = Yaml::parse(repoFile('docker/compose.prod.yaml'))['networks'];
    $routable = array_keys(array_filter($networks, static fn (?array $n): bool => ($n['internal'] ?? false) !== true));
    expect($routable)->toBe(['outside', 'outbound']);

    foreach (composeServices('docker/compose.prod.yaml') as $name => $service) {
        // A service with no `networks` would silently join Docker's default one.
        expect($service)->toHaveKey('networks');
        $joined = array_is_list($service['networks']) ? $service['networks'] : array_keys($service['networks']);
        expect(array_values(array_intersect($joined, $routable)))
            ->toBe(match ($name) {
                'edge' => ['outside'],
                'egress-proxy' => ['outbound'],
                default => [],
            }, $name);
    }
});

test('every service restarts, reports health and has bounded logs', function (): void {
    foreach (composeServices('docker/compose.prod.yaml') as $name => $service) {
        expect($service['logging']['options'] ?? null)->toBe(['max-size' => '10m', 'max-file' => '5'], $name);
        if ($name === 'migrate') { // runs once, by hand of `na`
            continue;
        }
        expect($service['restart'])->toBe('unless-stopped', $name)
            ->and($service)->toHaveKey('healthcheck');
    }
});

test('every image is pinned: by digest, or built here from bases pinned by digest', function (): void {
    foreach (composeServices('docker/compose.prod.yaml') as $name => $service) {
        expect($service['image'])->toMatch('/@sha256:[0-9a-f]{64}$|^na-live-support\/[a-z-]+:\$\{RELEASE/', $name);
    }

    foreach (['docker/app/Dockerfile.prod', 'docker/egress-proxy/Dockerfile.prod', 'sidecars/embeddings/Dockerfile'] as $file) {
        preg_match_all('/^FROM (\S+)(?: AS (\S+))?|--from=(\S+)/m', repoFile($file), $found, PREG_SET_ORDER);
        $stages = array_filter(array_column($found, 2));
        foreach ($found as $use) {
            $image = $use[3] ?? $use[1];
            expect(in_array($image, $stages, true) || preg_match('/@sha256:[0-9a-f]{64}$/', $image) === 1)->toBeTrue("{$file}: {$image}");
        }
    }
});

test('no local password, mock, harness or Mailpit is in a production file', function (): void {
    preg_match_all('/^[A-Z_]+=(\S*(?:local|secret)\S*)$/m', repoFile('.env.example'), $published);
    $forbidden = ['mock', 'mailpit', 'harness', 'dev-ca', ...array_filter($published[1], static fn (string $v): bool => ! str_contains($v, '://') && ! in_array($v, ['local', 'localhost'], true))];

    foreach (['docker/compose.prod.yaml', 'docker/app/Dockerfile.prod', 'docker/edge/Caddyfile', 'docker/egress-proxy/filter.prod', 'docker/prod/na'] as $file) {
        // Comments explain what is absent; only the instructions count.
        $instructions = strtolower((string) preg_replace('/^\s*#.*$|\s#\s.*$/m', '', repoFile($file)));
        foreach ($forbidden as $word) {
            expect(str_contains($instructions, strtolower($word)))->toBeFalse("{$file} contains {$word}");
        }
    }
});

test('the egress allowlist holds exactly the hosts the MVP needs', function (): void {
    $hosts = array_values(array_filter(
        explode("\n", repoFile('docker/egress-proxy/filter.prod')),
        static fn (string $line): bool => $line !== '' && ! str_starts_with($line, '#'),
    ));

    expect($hosts)->toBe([
        '^api\.telegram\.org$',
        '^api\.addisassistant\.com$',
        '^api\.pwnedpasswords\.com$',
        '^database\.clamav\.net$',
    ]);
});

test('production has the same PHP extensions as the image the tests run in', function (): void {
    expect(phpExtensionsIn('docker/app/Dockerfile.prod'))
        ->toBe(phpExtensionsIn('docker/app/Dockerfile'))
        ->toContain('pdo_pgsql');
});

test('every application process compose.yaml runs also runs in production', function (): void {
    // This is what makes `lanes` impossible to forget: it fails the day compose.yaml has it.
    $processes = static function (string $file): array {
        $commands = [];
        foreach (composeServices($file) as $name => $service) {
            $command = $service['command'] ?? null;
            if (is_array($command) && ($command[1] ?? null) === 'artisan') {
                $commands[$name] = $command[2];
            }
        }

        return $commands;
    };

    $local = $processes('docker/compose.yaml');
    $production = $processes('docker/compose.prod.yaml');

    expect($local)->not->toBeEmpty()
        ->and(array_diff_assoc($local, $production))->toBe([]);
});
