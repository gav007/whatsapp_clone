<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    error_response(405, 'Method not allowed.');
}

$body = read_json_body();
$email = sanitize_email(is_string($body['email'] ?? null) ? (string) $body['email'] : '');
$password = is_string($body['password'] ?? null) ? (string) $body['password'] : '';

if ($password === '') {
    error_response(422, 'Password is required.');
}

$user = find_user_by_email($email);
if ($user === null || !password_verify($password, $user['password_hash'])) {
    error_response(401, 'Invalid credentials.');
}

login_user($user['id']);

json_response(200, [
    'ok' => true,
    'data' => [
        'user' => public_user($user),
    ],
]);
