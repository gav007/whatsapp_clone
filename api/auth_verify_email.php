<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    error_response(405, 'Method not allowed.');
}

$user = require_auth_user();
$body = read_json_body();
$code = is_string($body['code'] ?? null) ? (string) $body['code'] : '';

verify_email_code_for_user($user, $code);
$fresh = find_user_by_id($user['id']);
if ($fresh === null) {
    error_response(500, 'Account disappeared after verification.');
}

json_response(200, [
    'ok' => true,
    'data' => [
        'user' => public_user($fresh),
    ],
]);
