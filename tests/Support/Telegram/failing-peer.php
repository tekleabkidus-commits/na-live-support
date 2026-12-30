<?php

declare(strict_types=1);

/*
 * A network peer that fails on demand, on a real socket — for "did the message leave?"
 * (ADR 0025). Prints its address, then one line per request that ARRIVED.
 *
 *   silent   reads the request and never answers
 *   close    reads the request and closes the connection
 *   garbage  answers 200 with a body that is not JSON
 *   late502  takes two seconds, then answers "502 Bad Gateway"
 *   second   answers the first request, then closes on the second, then answers again
 */

$mode = $argv[1] ?? 'silent';
$server = stream_socket_server('tcp://127.0.0.1:0');
if ($server === false) {
    exit(1);
}
echo stream_socket_get_name($server, false), "\n";

$answer = static function (string $body): string {
    return sprintf("HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: %d\r\n\r\n%s", strlen($body), $body);
};
$ok = $answer('{"ok":true,"result":{"message_id":1}}');
$count = 0;
$clients = [];

while (true) {
    $ready = [$server, ...$clients];
    $write = $except = null;
    if (stream_select($ready, $write, $except, 30) < 1) {
        exit(0);
    }

    foreach ($ready as $socket) {
        if ($socket === $server) {
            $client = stream_socket_accept($server);
            $clients[(int) $client] = $client;

            continue;
        }

        $request = '';
        while (! str_contains($request, "\r\n\r\n") && is_string($bytes = fread($socket, 65536)) && $bytes !== '') {
            $request .= $bytes;
        }
        if ($request === '') { // the other side hung up
            unset($clients[(int) $socket]);
            fclose($socket);

            continue;
        }

        $count++;
        echo 'arrived ', strtok($request, ' '), "\n";

        if ($mode === 'silent') {
            continue; // held open, never answered
        }
        if ($mode === 'close' || ($mode === 'second' && $count === 2)) {
            unset($clients[(int) $socket]);
            fclose($socket);

            continue;
        }
        if ($mode === 'late502') {
            sleep(2);
            $body = '{"ok":false,"error_code":502,"description":"Bad Gateway"}';
            fwrite($socket, sprintf("HTTP/1.1 502 Bad Gateway\r\nContent-Type: application/json\r\nContent-Length: %d\r\n\r\n%s", strlen($body), $body));

            continue;
        }
        fwrite($socket, $mode === 'garbage' ? $answer('<html>') : $ok);
    }
}
