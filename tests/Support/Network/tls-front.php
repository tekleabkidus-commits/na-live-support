<?php

declare(strict_types=1);

/*
| TLS in front of a plain server, for tests: listens with TLS on 127.0.0.1:<port> and passes
| every byte to <host>:<port> and back. A managed cache is reached over TLS (ADR 0028).
|
| The test stops this process with SIGSTOP and lets it go on with SIGCONT. In between, the
| system still accepts a new TCP connection for it, and the TLS handshake waits: that is a
| server that is slow for some seconds, not dead.
|
|   php tls-front.php <listen-port> <target-host> <target-port> <certificate-and-key.pem>
*/

[$listenPort, $targetHost, $targetPort, $pem] = [(int) $argv[1], (string) $argv[2], (int) $argv[3], (string) $argv[4]];

$server = stream_socket_server("ssl://127.0.0.1:{$listenPort}", $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create(['ssl' => ['local_cert' => $pem]]));
if ($server === false) {
    fwrite(STDERR, "cannot listen: {$error}\n");
    exit(1);
}
echo "listening\n";

/** @var array<int, array{0: resource, 1: resource}> $pairs */
$pairs = [];
while (true) {
    $read = [$server, ...array_merge(...array_values($pairs) ?: [[]])];
    $write = $except = null;
    if (@stream_select($read, $write, $except, 1) === false) {
        continue;
    }

    foreach ($read as $socket) {
        if ($socket === $server) {
            $client = @stream_socket_accept($server, 5);
            $upstream = $client !== false ? @stream_socket_client("tcp://{$targetHost}:{$targetPort}", $errno, $error, 2) : false;
            if ($client !== false && $upstream !== false) {
                stream_set_blocking($client, false);
                $pairs[(int) $client] = [$client, $upstream];
            }

            continue;
        }

        foreach ($pairs as $key => [$client, $upstream]) {
            if ($socket !== $client && $socket !== $upstream) {
                continue;
            }
            $data = fread($socket, 65536);
            if (($data === '' || $data === false) && feof($socket)) {
                fclose($client);
                fclose($upstream);
                unset($pairs[$key]);
            } elseif (is_string($data) && $data !== '') {
                fwrite($socket === $client ? $upstream : $client, $data);
            }

            break;
        }
    }
}
