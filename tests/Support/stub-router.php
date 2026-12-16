<?php

declare(strict_types=1);

// Router for `php -S` behind Quonfig\Tests\Support\HttpStub. Answers every
// request from the scripted responses in $QUONFIG_STUB_DIR/config.json and
// appends one JSON line per request (method, uri, headers, base64 body) to
// $QUONFIG_STUB_DIR/requests.jsonl.
//
// config.json: {"responses": [{"status": 200, "body": "...", "etag": "\"e1\"",
// "delayMs": 0}, ...]}. Request n (0-based) gets responses[min(n, last)]. A
// response with an etag answers 304 to a matching If-None-Match.

$dir = getenv('QUONFIG_STUB_DIR');
if (!is_string($dir) || $dir === '') {
    http_response_code(500);

    return true;
}
$config = json_decode((string) file_get_contents($dir . '/config.json'), true);
$responses = $config['responses'];

$headers = [];
foreach ($_SERVER as $name => $value) {
    if (str_starts_with($name, 'HTTP_')) {
        $headers[strtolower(str_replace('_', '-', substr($name, 5)))] = $value;
    }
}

$log = $dir . '/requests.jsonl';
$fh = fopen($log, 'c+');
flock($fh, LOCK_EX);
$n = 0;
while (fgets($fh) !== false) {
    ++$n;
}
fwrite($fh, json_encode(['method' => $_SERVER['REQUEST_METHOD'], 'uri' => $_SERVER['REQUEST_URI'], 'headers' => $headers, 'body' => base64_encode((string) file_get_contents('php://input'))]) . "\n");
flock($fh, LOCK_UN);
fclose($fh);

$r = $responses[min($n, count($responses) - 1)];
if (($r['delayMs'] ?? 0) > 0) {
    usleep($r['delayMs'] * 1000);
}
$etag = $r['etag'] ?? null;
if ($etag !== null && ($headers['if-none-match'] ?? null) === $etag) {
    http_response_code(304);
    header('ETag: ' . $etag);

    return true;
}
http_response_code($r['status'] ?? 200);
if ($etag !== null) {
    header('ETag: ' . $etag);
}
header('Content-Type: application/json');
echo $r['body'] ?? '';

return true;
