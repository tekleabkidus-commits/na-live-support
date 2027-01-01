<?php

declare(strict_types=1);

namespace App\Support\Cache;

use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Str;

/**
 * Keeps an old answer out of a shared copy (C-07; Doc 16 NFR-03, NFR-04).
 *
 * Dropping the copy after a write is not enough. A server that read the table just before the write
 * puts its old answer into the copy just after it was dropped, and there it stays until it ends by
 * itself. So every write also changes a mark. Whoever fills the copy takes the mark BEFORE reading
 * the table, and the copy is written only if the mark is still the same, in one step on Redis.
 */
final class ChangeMark
{
    /** Only has to live longer than the slowest read of a table. */
    private const SECONDS = 3600;

    private const SETEX = <<<'LUA'
        if (redis.call('GET', KEYS[1]) or '') ~= ARGV[1] then return 0 end
        for i = 2, #KEYS do redis.call('SETEX', KEYS[i], ARGV[i + 1], ARGV[2]) end
        return 1
        LUA;

    private const HASH = <<<'LUA'
        if (redis.call('GET', KEYS[1]) or '') ~= ARGV[1] then return 0 end
        redis.call('DEL', KEYS[2])
        for i = 3, #ARGV, 2 do redis.call('HSET', KEYS[2], ARGV[i], ARGV[i + 1]) end
        redis.call('EXPIRE', KEYS[2], ARGV[2])
        return 1
        LUA;

    public static function now(Connection $redis, string $key): string
    {
        $mark = $redis->command('get', [self::at($key)]);

        return is_string($mark) ? $mark : '';
    }

    /** After the commit of a write: nothing that was read before this moment can be kept any more. */
    public static function change(Connection $redis, string $key): void
    {
        $redis->command('setex', [self::at($key), self::SECONDS, (string) Str::uuid7()]);
        $redis->command('del', [$key]);
    }

    /** @param array<string, int> $seconds key => how long; every key gets the same value */
    public static function keep(Connection $redis, string $key, string $mark, string $value, array $seconds): void
    {
        $redis->command('eval', [self::SETEX, [self::at($key), ...array_keys($seconds), $mark, $value, ...array_map(strval(...), array_values($seconds))], count($seconds) + 1]);
    }

    /** @param array<string, string> $fields */
    public static function keepHash(Connection $redis, string $key, string $mark, array $fields, int $seconds): void
    {
        $pairs = [];
        foreach ($fields as $field => $value) {
            array_push($pairs, (string) $field, $value);
        }
        $redis->command('eval', [self::HASH, [self::at($key), $key, $mark, (string) $seconds, ...$pairs], 2]);
    }

    private static function at(string $key): string
    {
        return $key.':changed';
    }
}
