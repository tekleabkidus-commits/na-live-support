<?php

declare(strict_types=1);

namespace Tests\Support;

use Dotenv\Repository\Adapter\EnvConstAdapter;
use Dotenv\Repository\Adapter\PutenvAdapter;
use Dotenv\Repository\Adapter\ServerConstAdapter;
use Dotenv\Repository\RepositoryBuilder;
use Dotenv\Repository\RepositoryInterface;
use Illuminate\Support\Env;

/**
 * Starts the application again as if Laravel Cloud had started it: the platform's own
 * variables, its storage disk config, and nothing that only Docker sets. The addresses are
 * fixtures; no test dials them.
 *
 * The .env file of this folder is not read. Laravel Cloud has one too, with the owner's
 * settings, but the one here is Docker's: CI copies .env.example, and starting the application
 * again would read it again and quietly put back the settings this class has just taken away.
 * What the platform's own .env file does is tested in ManagedHostConfigTest, in real processes.
 */
final class ManagedHost
{
    public const ENV = [
        'LARAVEL_CLOUD' => '1',
        'LARAVEL_CLOUD_DISK_CONFIG' => '[{"disk":"media","is_default":true,"bucket":"fixture-bucket","access_key_id":"fixture","access_key_secret":"fixture","url":"","endpoint":"https://fixtureaccount.eu.r2.cloudflarestorage.com"}]',
        'REVERB_HOST' => 'ws-fixture-reverb.laravel.cloud',
        'REVERB_PORT' => '443',
        'MEILISEARCH_HOST' => 'https://ms-fixture.fra.meilisearch.io',
        'MEDIA_SCANNER' => 'hosted',
        'MEDIA_SCANNER_KEY' => 'fixture-scanner-key',
        'MAIL_MAILER' => 'smtp',
        'MAIL_HOST' => 'smtp.resend.com',
    ];

    private const DOCKER_ONLY = ['REVERB_INTERNAL_HOST', 'REVERB_INTERNAL_PORT', 'SECURITY_CSP_REVERB_ORIGIN', 'AWS_ENDPOINT', 'AWS_TEMPORARY_URL', 'EGRESS_MODE', 'EGRESS_OFF', 'AI_EMBEDDINGS_BASE_URL'];

    /**
     * @param  callable(): void  $start  starts the application
     * @param  array<string, string|null>  $extra  null: this variable does not exist
     */
    public static function boot(callable $start, array $extra = []): void
    {
        $changes = $extra + self::ENV + array_fill_keys(self::DOCKER_ONLY, null);
        $before = [];
        foreach ($changes as $name => $value) {
            $before[$name] = [$_ENV[$name] ?? null, $_SERVER[$name] ?? null, getenv($name)];
            self::set($name, $value, $value, $value ?? false);
        }

        $repository = Env::getRepository();
        self::readFrom(self::processOnly());

        try {
            $start();
        } finally {
            self::readFrom($repository);
            foreach ($before as $name => [$env, $server, $process]) {
                self::set($name, $env, $server, $process);
            }
        }
    }

    /** Reads the process's own variables; a .env file has nowhere to write to. */
    private static function processOnly(): RepositoryInterface
    {
        return RepositoryBuilder::createWithNoAdapters()
            ->addReader(ServerConstAdapter::class)
            ->addReader(EnvConstAdapter::class)
            ->addReader(PutenvAdapter::class)
            ->make();
    }

    private static function readFrom(RepositoryInterface $repository): void
    {
        (static function () use ($repository): void {
            Env::$repository = $repository;
        })->bindTo(null, Env::class)();
    }

    private static function set(string $name, mixed $env, mixed $server, string|false $process): void
    {
        if ($env === null) {
            unset($_ENV[$name]);
        } else {
            $_ENV[$name] = $env;
        }
        if ($server === null) {
            unset($_SERVER[$name]);
        } else {
            $_SERVER[$name] = $server;
        }
        putenv($process === false ? $name : "{$name}={$process}");
    }
}
