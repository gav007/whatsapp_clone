<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    error_response(405, 'Method not allowed.');
}

$user = require_verified_auth_user();
$body = read_json_body();
$contactId = is_string($body['contact_id'] ?? null) ? trim((string) $body['contact_id']) : '';

if ($contactId === '') {
    error_response(422, 'contact_id is required.');
}
if (!is_valid_user($contactId)) {
    error_response(404, 'Contact not found.');
}
if (!can_message_contact($user['id'], $contactId)) {
    error_response(403, 'You can only mark accepted contact threads as read.');
}

$count = mark_thread_read($user['id'], $contactId);

json_response(200, [
    'ok' => true,
    'data' => [
        'updated' => $count,
    ],
]);
