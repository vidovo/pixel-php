<?php

// The collector, as far as the tests need it, run by PHP's built-in server.
// It keeps the last request in the file PIXEL_TEST_RECEIVED names. The first
// part of the path says how to answer.

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

file_put_contents(getenv('PIXEL_TEST_RECEIVED'), json_encode([
    'method' => $_SERVER['REQUEST_METHOD'],
    'path' => $path,
    'authorization' => $_SERVER['HTTP_AUTHORIZATION'] ?? null,
    'content_type' => $_SERVER['CONTENT_TYPE'] ?? null,
    'body' => json_decode(file_get_contents('php://input'), true),
]));

if (str_starts_with($path, '/wrong/')) {
    http_response_code(400);
    header('Content-Type: application/json');
    echo '{"error": "event 0: order_id is missing"}';
} elseif (str_starts_with($path, '/busy/')) {
    http_response_code(503);
    header('Retry-After: 2');
} else {
    http_response_code(204);
}
