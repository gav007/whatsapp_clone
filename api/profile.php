<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

$user = require_auth_user();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    json_response(200, [
        'ok' => true,
        'data' => [
            'user' => public_user($user),
        ],
    ]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $body = read_json_body();
    $displayName = is_string($body['display_name'] ?? null) ? (string) $body['display_name'] : '';
    if ($displayName === '') {
        error_response(422, 'display_name is required.');
    }

    update_user_display_name($user['id'], $displayName);
    $fresh = find_user_by_id($user['id']);
    if ($fresh === null) {
        error_response(500, 'Unable to load updated profile.');
    }

    json_response(200, [
        'ok' => true,
        'data' => [
            'user' => public_user($fresh),
        ],
    ]);
}

error_response(405, 'Method not allowed.');
