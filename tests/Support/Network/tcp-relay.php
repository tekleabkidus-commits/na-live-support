<?php

declare(strict_types=1);

/*
| A tiny TCP forwarder for tests: listens on 127.0.0.1:<port> and passes every byte to
| <host>:<port> and back. Stopping this process is "the server is away" for its clients;
| starting it again is "the server is back" — with the REAL server behind it untouched.
|
| php tcp-relay.php <listen-port> <target-host> <target-port> [<cut-file>]
|
| While the file <cut-file> exists, a request of a client is still passed on to the server,
| and then the client is cut off WITHOUT the answer: "the server carried it out, the client
| never heard of it".
|
| While the file <cut-file>.deaf exists, every connection that is open at that time goes
| DEAF for good: it stays open, takes what the client sends, passes nothing on and never
| answers. That is a network that broke without telling the client. Connections opened
| after the file is gone work normally.
*/

[$listenPort, $targetHost, $targetPort] = [(int) $argv[1], (string) $argv[2], (int) $argv[3]];
$cutFile = $argv[4] ?? null;

$server = stream_socket_server("tcp://127.0.0.1:{$listenPort}", $errno, $error);
if ($server === false) {
    fwrite(STDERR, "cannot listen: {$error}\n");
    exit(1);
}
stream_set_blocking($server, false);
echo "listening\n";

/** @var array<int, array{0: resource, 1: resource}> $pairs */
$pairs = [];
/** @var array<int, true> $deaf */
$deaf = [];

while (true) {
    $read = [$server];
    foreach ($pairs as [$client, $upstream]) {
        $read[] = $client;
        $read[] = $upstream;
    }
    $write = $except = null;

    if ($cutFile !== null && file_exists($cutFile.'.deaf')) {
        foreach (array_keys($pairs) as $key) {
            $deaf[$key] = true;
        }
    }

    if (stream_select($read, $write, $except, 0, 100_000) === false) {
        break;
    }

    foreach ($read as $socket) {
        if ($socket === $server) {
            $client = stream_socket_accept($server, 0);
            $upstream = @stream_socket_client("tcp://{$targetHost}:{$targetPort}", $errno, $error, 2);
            if ($client !== false && $upstream !== false) {
                $pairs[(int) $client] = [$client, $upstream];
            } elseif ($client !== false) {
                fclose($client);
            }

            continue;
        }

        foreach ($pairs as $key => [$client, $upstream]) {
            if ($socket !== $client && $socket !== $upstream) {
                continue;
            }

            $data = fread($socket, 65536);
            if ($data === '' || $data === false) {
                fclose($client);
                fclose($upstream);
                unset($pairs[$key], $deaf[$key]);
            } elseif (isset($deaf[$key])) {
                // Taken and thrown away.
            } elseif ($socket === $client && $cutFile !== null && file_exists($cutFile)) {
                fwrite($upstream, $data);
                usleep(200_000);
                fclose($client);
                fclose($upstream);
                unset($pairs[$key]);
            } else {
                fwrite($socket === $client ? $upstream : $client, $data);
            }

            break;
        }
    }
}
