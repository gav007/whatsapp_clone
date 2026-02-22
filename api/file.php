<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo 'Method not allowed.';
    exit;
}

$user = require_verified_auth_user();
$attachmentId = require_get_param('id');
if (!preg_match('/^a_[a-f0-9]{16}$/', $attachmentId)) {
    http_response_code(422);
    echo 'Invalid attachment id.';
    exit;
}

$attachment = find_attachment_by_id_for_user($attachmentId, $user['id']);
if ($attachment === null) {
    http_response_code(404);
    echo 'Attachment not found.';
    exit;
}

$filename = basename((string) ($attachment['filename'] ?? ''));
$path = uploads_dir() . '/' . $filename;
if ($filename === '' || !is_file($path)) {
    http_response_code(404);
    echo 'Attachment file missing.';
    exit;
}

$mime = (string) ($attachment['mime'] ?? 'application/octet-stream');
$name = (string) ($attachment['name'] ?? $filename);
$size = filesize($path) ?: 0;
$disposition = str_starts_with($mime, 'image/') ? 'inline' : 'attachment';

header('Content-Type: ' . $mime);
header('Content-Length: ' . $size);
header('Content-Disposition: ' . $disposition . '; filename="' . addslashes($name) . '"');
readfile($path);
exit;
