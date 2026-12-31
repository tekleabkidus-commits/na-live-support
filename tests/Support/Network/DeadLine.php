<?php

declare(strict_types=1);

namespace Tests\Support\Network;

use RuntimeException;

/** The test's hand on the service `dead-line` (docker/mocks/dead-line): a way to the database whose line can die. */
final class DeadLine
{
    public const HOST = 'dead-line';

    /** What a program needs to go through it, with short limits: a dead line is noticed after about 3 seconds. */
    public const SHORT = ['DB_HOST' => self::HOST, 'DB_PORT' => '5432', 'DB_CONNECT_TIMEOUT' => '2', 'DB_TCP_USER_TIMEOUT' => '3', 'DB_KEEPALIVES_IDLE' => '1', 'DB_KEEPALIVES_INTERVAL' => '1'];

    /** die, break:<seconds>, shut, open, clean: the words are explained in dead-line.pl. */
    public static function say(string $word): string
    {
        $control = @stream_socket_client('tcp://'.self::HOST.':5433', $errno, $error, 5);
        if ($control === false) {
            throw new RuntimeException('the service dead-line does not answer: '.$error);
        }
        stream_set_timeout($control, 60);
        fwrite($control, $word."\n");
        $answer = trim((string) fgets($control));
        fclose($control);

        return $answer === '' || $answer === 'unknown' ? throw new RuntimeException("dead-line did not do '{$word}'") : $answer;
    }
}
