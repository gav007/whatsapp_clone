<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    error_response(405, 'Method not allowed.');
}

$body = read_json_body();
$displayName = is_string($body['display_name'] ?? null)
    ? (string) $body['display_name']
    : (is_string($body['name'] ?? null) ? (string) $body['name'] : '');
$email = is_string($body['email'] ?? null) ? (string) $body['email'] : '';
$password = is_string($body['password'] ?? null) ? (string) $body['password'] : '';

$user = create_user_record($displayName, $email, $password);
login_user($user['id']);
$verification = issue_verification_code_for_user($user);

$data = [
    'user' => public_user($user),
    'verification' => [
        'delivery' => $verification['delivery'],
    ],
];

if (is_string($verification['debug_code']) && $verification['debug_code'] !== '') {
    $data['verification']['debug_code'] = $verification['debug_code'];
}

json_response(201, [
    'ok' => true,
    'data' => $data,
]);
