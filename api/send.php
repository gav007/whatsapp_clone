<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    error_response(405, 'Method not allowed.');
}

$user = require_verified_auth_user();
$body = read_json_body();
$contactId = is_string($body['contact_id'] ?? null) ? trim((string) $body['contact_id']) : '';
$text = is_string($body['text'] ?? null) ? (string) $body['text'] : '';
$attachmentPayload = is_array($body['attachment'] ?? null) ? $body['attachment'] : null;

if ($contactId === '') {
    error_response(422, 'contact_id is required.');
}
if (!is_valid_user($contactId)) {
    error_response(404, 'Contact not found.');
}
if ($user['id'] === $contactId) {
    error_response(422, 'Cannot send to self.');
}
if (!can_message_contact($user['id'], $contactId)) {
    error_response(403, 'You can only message accepted contacts.');
}

$attachment = attachment_from_payload($attachmentPayload);
$message = create_message_record($user['id'], $contactId, $text, $attachment);

json_response(200, [
    'ok' => true,
    'data' => $message,
]);
