<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    error_response(405, 'Method not allowed.');
}

$user = require_verified_auth_user();
$contactId = require_get_param('contact_id');
$sinceRaw = $_GET['since'] ?? null;

if (!is_valid_user($contactId)) {
    error_response(404, 'Contact not found.');
}
if ($user['id'] === $contactId) {
    error_response(422, 'Cannot open a self conversation.');
}
if (!can_message_contact($user['id'], $contactId)) {
    error_response(403, 'You can only message accepted contacts.');
}

$since = null;
if (is_string($sinceRaw) && trim($sinceRaw) !== '') {
    if (!ctype_digit(trim($sinceRaw))) {
        error_response(422, 'Invalid since parameter.');
    }
    $since = (int) trim($sinceRaw);
}

json_response(200, [
    'ok' => true,
    'data' => conversation_messages($user['id'], $contactId, $since),
]);
