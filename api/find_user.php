<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    error_response(405, 'Method not allowed.');
}

$user = require_verified_auth_user();
$pulseId = require_get_param('pulse_id');
$target = find_user_by_pulse_id($pulseId);
if ($target === null) {
    error_response(404, 'No user found for that Pulse ID.');
}
if ($target['id'] === $user['id']) {
    error_response(422, 'This is your own Pulse ID.');
}

$relation = find_contact_relation($user['id'], $target['id']);
$status = $relation['status'] ?? 'none';

json_response(200, [
    'ok' => true,
    'data' => [
        'user' => [
            'id' => $target['id'],
            'pulse_id' => $target['pulse_id'],
            'display_name' => $target['display_name'],
            'avatar_color' => $target['avatar_color'],
            'last_seen' => $target['last_seen'],
        ],
        'relation' => [
            'status' => $status,
            'request_id' => $relation['id'] ?? null,
            'is_requester' => $relation ? ($relation['requester_id'] === $user['id']) : false,
        ],
    ],
]);
