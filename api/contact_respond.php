<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    error_response(405, 'Method not allowed.');
}

$user = require_verified_auth_user();
$body = read_json_body();
$requestIdRaw = $body['request_id'] ?? ($body['id'] ?? null);
$action = is_string($body['action'] ?? null) ? (string) $body['action'] : '';

if (is_int($requestIdRaw)) {
    $requestId = $requestIdRaw;
} elseif (is_string($requestIdRaw) && preg_match('/^[1-9][0-9]*$/', trim($requestIdRaw))) {
    $requestId = (int) trim($requestIdRaw);
} else {
    $requestId = 0;
}

if ($requestId <= 0) {
    error_response(422, 'request_id must be a positive integer.');
}

$result = respond_contact_request($user['id'], $requestId, $action);

json_response(200, [
    'ok' => true,
    'data' => $result,
]);
