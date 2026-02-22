<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    error_response(405, 'Method not allowed.');
}

$currentUser = require_verified_auth_user();
$contacts = list_contacts_for_user($currentUser['id']);

json_response(200, [
    'ok' => true,
    'data' => array_map(static fn(array $c): array => [
        'id' => $c['id'],
        'pulse_id' => $c['pulse_id'],
        'display_name' => $c['display_name'],
        'avatar_color' => $c['avatar_color'],
        'last_seen' => $c['last_seen'],
    ], $contacts),
]);
