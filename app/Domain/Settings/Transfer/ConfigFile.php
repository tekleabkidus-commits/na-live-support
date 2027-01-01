<?php

declare(strict_types=1);

namespace App\Domain\Settings\Transfer;

use App\Support\Settings\SettingsRegistry;
use InvalidArgumentException;
use JsonException;

/**
 * The file itself (Doc 16 FR-13, T-07): one JSON document with a signature over its content, so a
 * file that was changed by hand, or that another platform wrote, is not read at all (SEC-04).
 *
 * A secret cannot be in it. That is not a filter somebody could forget: the only way a setting gets
 * into a file is `setting()`, and it refuses the type.
 *
 * @phpstan-type Content array{format: string, schema: int, platform: string, made_at: string, workspace: string, workspace_id: string, settings: array<string, mixed>, flags: array<string, bool>, languages: array<string, array{on: bool, customers: bool}>, texts: array<string, array<string, string>>, calendars: list<array<string, mixed>>, notifications: array<string, mixed>, look: array{version: int, fields: array<string, mixed>}}
 */
final class ConfigFile
{
    public const FORMAT = 'na-live-support/configuration';

    /** Goes up when the shape of the file changes. */
    public const SCHEMA = 1;

    public const MOST_BYTES = 8 * 1024 * 1024;

    public function __construct(private readonly SettingsRegistry $registry) {}

    /**
     * One setting on its way into a file.
     *
     * @throws InvalidArgumentException for a secret: there is no shape a secret could take here
     */
    public function setting(string $key, mixed $value): mixed
    {
        if ($this->registry->has($key) && $this->registry->type($key)->isSecret()) {
            throw new InvalidArgumentException(sprintf('"%s" is a secret and has no place in a configuration file (Doc 16 SEC-04)', $key));
        }

        return $value;
    }

    /** @param Content $content */
    public function write(array $content): string
    {
        foreach ($content['settings'] as $key => $value) {
            $this->setting($key, $value);
        }

        return json_encode(['signature' => $this->sign($content), 'content' => $content], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
    }

    /**
     * @return Content
     *
     * @throws TransferRefused
     */
    public function read(string $json): array
    {
        try {
            $file = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new TransferRefused('unreadable');
        }
        $content = is_array($file) ? $file['content'] ?? null : null;
        if (! is_array($file) || ! is_array($content) || ($content['format'] ?? null) !== self::FORMAT) {
            throw new TransferRefused('unreadable');
        }
        if (! is_string($file['signature'] ?? null) || ! hash_equals($this->sign($content), $file['signature'])) {
            throw new TransferRefused('signature');
        }
        $theirs = is_string($content['platform'] ?? null) ? $content['platform'] : '';
        // EC-08: nothing of a newer file is read. Half of it would be a configuration nobody meant.
        if (($content['schema'] ?? null) !== self::SCHEMA && ! (is_int($content['schema'] ?? null) && $content['schema'] < self::SCHEMA) || version_compare($theirs, self::version(), '>')) {
            throw new TransferRefused('newer', ['theirs' => $theirs, 'ours' => self::version()]);
        }

        /** @var Content the signature says this platform wrote it, so it has this platform's shape */
        return $content;
    }

    public static function version(): string
    {
        $version = config('platform.version');

        return is_string($version) ? $version : '0';
    }

    /** Are two values the same, however they were written down? A picture is what is in it, not what its file was called. */
    public static function same(mixed $a, mixed $b): bool
    {
        $plain = static function (mixed $value): string {
            if (is_array($value) && isset($value['sha256'])) {
                $value = $value['sha256'];
            }

            return json_encode(is_array($value) ? self::sorted($value) : $value, JSON_THROW_ON_ERROR);
        };

        return $plain($a) === $plain($b);
    }

    /** @param array<array-key, mixed> $content */
    private function sign(array $content): string
    {
        // Through JSON once, so that a value counts the same before it was written and after it was read.
        /** @var array<array-key, mixed> $plain */
        $plain = json_decode(json_encode($content, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), true, 64, JSON_THROW_ON_ERROR);

        return hash_hmac('sha256', json_encode(self::sorted($plain), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), self::key());
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private static function sorted(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(static fn (mixed $part): mixed => is_array($part) ? self::sorted($part) : $part, $value);
    }

    private static function key(): string
    {
        $own = config('platform.file_key');
        $app = config('app.key');

        return is_string($own) && $own !== '' ? $own : hash_hkdf('sha256', is_string($app) ? $app : '', 32, 'configuration-file');
    }
}
