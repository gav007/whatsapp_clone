<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    error_response(405, 'Method not allowed.');
}

require_verified_auth_user();

$file = $_FILES['file'] ?? null;
if (!is_array($file)) {
    error_response(422, 'Missing file upload.');
}

$attachment = save_uploaded_attachment($file);

json_response(200, [
    'ok' => true,
    'data' => $attachment,
]);
