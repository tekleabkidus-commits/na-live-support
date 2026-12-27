<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Starts the application again as if Laravel Cloud had started it: the platform's own
 * variables, its storage disk config, and nothing that only Docker sets. The addresses are
 * fixtures; no test dials them.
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

    private const DOCKER_ONLY = ['REVERB_INTERNAL_HOST', 'REVERB_INTERNAL_PORT', 'SECURITY_CSP_REVERB_ORIGIN', 'AWS_ENDPOINT', 'AWS_TEMPORARY_URL', 'EGRESS_MODE', 'EGRESS_OFF'];

    /**
     * @param  callable(): void  $start  starts the application
     * @param  array<string, string>  $extra
     */
    public static function boot(callable $start, array $extra = []): void
    {
        $changes = $extra + self::ENV + array_fill_keys(self::DOCKER_ONLY, null);
        $before = [];
        foreach ($changes as $name => $value) {
            $before[$name] = [$_ENV[$name] ?? null, $_SERVER[$name] ?? null, getenv($name)];
            self::set($name, $value, $value, $value ?? false);
        }

        try {
            $start();
        } finally {
            foreach ($before as $name => [$env, $server, $process]) {
                self::set($name, $env, $server, $process);
            }
        }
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
