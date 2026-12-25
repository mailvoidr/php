<?php

// Router for PHP's built-in server: logs each request and plays back canned replies.
$dir = getenv('MAILVOIDR_TEST_DIR');
$replies = json_decode(file_get_contents("$dir/replies.json"), true);
$calls = json_decode(file_get_contents("$dir/calls.json"), true);

$raw = file_get_contents('php://input');
$reply = $replies[count($calls)] ?? ['status' => 599, 'body' => 'unexpected request'];
$calls[] = [
    'method' => $_SERVER['REQUEST_METHOD'],
    'uri' => $_SERVER['REQUEST_URI'],
    'headers' => array_change_key_case(getallheaders()),
    'body' => json_decode($raw, true),
];
file_put_contents("$dir/calls.json", json_encode($calls));

usleep((int) (($reply['delay'] ?? 0) * 1_000_000));
foreach ($reply['headers'] ?? [] as $name => $value) {
    header("$name: $value");
}
http_response_code($reply['status']); // last, because a Location header forces a 302
echo is_string($reply['body']) ? $reply['body'] : json_encode($reply['body']);
