<?php

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    return;
}
if (! in_array($_SERVER['REQUEST_URI'], ['/api/v1/events', '/api/v1/events/batch', '/api/v1/deployments'], true) || $_SERVER['CONTENT_TYPE'] !== 'application/json') {
    http_response_code(400);

    return;
}
$dir = getenv('SDK_TEST_DIR');
$payload = json_decode(file_get_contents('php://input'), true, flags: JSON_THROW_ON_ERROR);
file_put_contents("$dir/requests", json_encode([$_SERVER['HTTP_AUTHORIZATION'], $payload])."\n", FILE_APPEND);
http_response_code(is_file("$dir/status") ? (int) file_get_contents("$dir/status") : 201);
