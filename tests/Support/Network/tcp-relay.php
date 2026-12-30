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
|
| While the file <cut-file>.hold exists, requests still reach the server, and the server's
| answers are KEPT BACK. When the file is gone they are handed to the client, late. That
| is a server that is slow, not dead.
|
| The file <cut-file>.hold-when holds two lines: a text and a number of seconds. The first
| request that contains the text is passed on, the file is removed, and the answers on that
| connection are kept back for that many seconds. That is a server that goes slow exactly
| while it works on one chosen request.
|
| While the file <cut-file>.refuse exists, a NEW connection is closed at once; the open
| ones go on. That is "a new client cannot be built at this moment".
|
| When the file <cut-file>.stray appears, its content is written to every open client
| connection once, as if it came from the server, and the file is removed. That is "an
| answer that is still on its way to a client that has stopped waiting for it".
|
| The file <cut-file>.pings holds the number of PING commands that came from the clients of THIS forwarder.
|
| The file <cut-file>.open always holds the number of client connections that are open, and
| the file <cut-file>.accepted the number that were ever made.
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
/** @var array<int, string> $held answers of the server that are kept back, per connection */
$held = [];
/** @var array<int, float> $slowUntil connection => the time until which its answers are kept back */
$slowUntil = [];
$openWritten = -1;
$accepted = 0;
$pings = 0;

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

    if ($cutFile !== null) {
        if (count($pairs) !== $openWritten) {
            file_put_contents($cutFile.'.open', (string) count($pairs));
            $openWritten = count($pairs);
        }

        if (file_exists($cutFile.'.stray')) {
            $stray = (string) file_get_contents($cutFile.'.stray');
            unlink($cutFile.'.stray');
            foreach ($pairs as [$client]) {
                @fwrite($client, $stray);
            }
        }

        $holdAll = file_exists($cutFile.'.hold');
        foreach ($held as $key => $late) {
            if (! $holdAll && ($slowUntil[$key] ?? 0.0) <= microtime(true)) {
                if (isset($pairs[$key])) {
                    @fwrite($pairs[$key][0], $late);
                }
                unset($held[$key], $slowUntil[$key]);
            }
        }
    }

    if (stream_select($read, $write, $except, 0, 100_000) === false) {
        break;
    }

    foreach ($read as $socket) {
        if ($socket === $server) {
            $client = stream_socket_accept($server, 0);
            if ($client !== false && $cutFile !== null) {
                file_put_contents($cutFile.'.accepted', (string) ++$accepted);
            }
            $refuse = $cutFile !== null && file_exists($cutFile.'.refuse');
            $upstream = $client !== false && ! $refuse ? @stream_socket_client("tcp://{$targetHost}:{$targetPort}", $errno, $error, 2) : false;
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
            if ($socket === $client && $cutFile !== null && is_string($data) && ($sent = substr_count(strtoupper($data), "$4\r\nPING\r\n")) > 0) {
                file_put_contents($cutFile.'.pings', (string) ($pings += $sent)); // before it goes on: whoever has the answer sees the number
            }
            if ($data === '' || $data === false) {
                fclose($client);
                fclose($upstream);
                unset($pairs[$key], $deaf[$key], $held[$key], $slowUntil[$key]);
            } elseif (isset($deaf[$key])) {
                // Taken and thrown away.
            } elseif ($socket === $upstream && $cutFile !== null && (file_exists($cutFile.'.hold') || ($slowUntil[$key] ?? 0.0) > microtime(true))) {
                $held[$key] = ($held[$key] ?? '').$data;
            } elseif ($socket === $client && $cutFile !== null && file_exists($cutFile.'.hold-when')
                && count($when = explode("\n", trim((string) file_get_contents($cutFile.'.hold-when')))) === 2 && str_contains($data, $when[0])) {
                unlink($cutFile.'.hold-when');
                $slowUntil[$key] = microtime(true) + (float) $when[1];
                fwrite($upstream, $data);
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
