<?php

declare(strict_types=1);

/*
 * A Telegram at the end of a slow line, for `php -S` with a few workers: a call with a file takes UPLOAD_SECONDS, every
 * other one answers at once. Each call is a line in CALLS: when it was answered, its method and what it said.
 */
$method = basename((string) $_SERVER['REQUEST_URI']);
$params = $_POST + (array) json_decode((string) file_get_contents('php://input'), true);
if (str_starts_with((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'multipart/form-data')) {
    usleep((int) ((float) getenv('UPLOAD_SECONDS') * 1_000_000));
}
file_put_contents((string) getenv('CALLS'), json_encode(['at' => microtime(true), 'method' => $method, 'says' => $params['text'] ?? $params['caption'] ?? null])."\n", FILE_APPEND | LOCK_EX);
header('Content-Type: application/json');
echo json_encode(['ok' => true, 'result' => ['message_id' => random_int(1, 2_000_000_000), 'date' => time(), 'chat' => ['id' => 1]]]);
