<?php

declare(strict_types=1);

/*
| A database provider that ends TLS in front of Postgres, as Laravel Cloud's does: the client's
| connection is encrypted, yet Postgres itself sees none and says so in pg_stat_ssl.
|
| Usage: php tls-ending-proxy.php <postgres host> <postgres port>
| Prints its own port, then serves clients one after the other until it is stopped.
*/

[, $host, $port] = $argv;

// Its own two-line OpenSSL configuration: the image may have none.
$configuration = tempnam(sys_get_temp_dir(), 'fixture-ssl');
file_put_contents($configuration, "[req]\ndistinguished_name=dn\n[dn]\n");
$options = ['config' => $configuration, 'digest_alg' => 'sha256', 'private_key_bits' => 2048];

$key = openssl_pkey_new($options);
$certificate = openssl_csr_sign(openssl_csr_new(['commonName' => 'fixture'], $key, $options), null, $key, 1, $options);
openssl_x509_export($certificate, $certificatePem);
openssl_pkey_export($key, $keyPem, null, $options);
$pem = tempnam(sys_get_temp_dir(), 'fixture-pem');
file_put_contents($pem, $certificatePem.$keyPem);
register_shutdown_function(static fn () => @unlink($pem));

$server = stream_socket_server('tcp://127.0.0.1:0', context: stream_context_create(['ssl' => ['local_cert' => $pem]]));
unlink($configuration);
echo substr(strrchr(stream_socket_get_name($server, false), ':'), 1), "\n";

while (($client = stream_socket_accept($server, 60)) !== false) {
    fread($client, 8);      // Postgres's own "may I use TLS?" …
    fwrite($client, 'S');   // … yes
    if (stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLS_SERVER) !== true) {
        continue;
    }

    $postgres = stream_socket_client("tcp://{$host}:{$port}");
    stream_set_blocking($client, false);
    stream_set_blocking($postgres, false);

    while (! feof($client) && ! feof($postgres)) {
        $ready = [$client, $postgres];
        $none = null;
        stream_select($ready, $none, $none, 1);
        foreach ([[$client, $postgres], [$postgres, $client]] as [$from, $to]) {
            while (($bytes = (string) fread($from, 8192)) !== '') {
                fwrite($to, $bytes);
            }
        }
    }
    fclose($postgres);
    fclose($client);
}
