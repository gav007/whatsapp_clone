<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    error_response(405, 'Method not allowed.');
}

$user = require_verified_auth_user();
$body = read_json_body();
$pulseId = is_string($body['pulse_id'] ?? null) ? (string) $body['pulse_id'] : '';
if ($pulseId === '') {
    error_response(422, 'pulse_id is required.');
}

$result = send_contact_request($user['id'], $pulseId);

json_response(200, [
    'ok' => true,
    'data' => $result,
]);
