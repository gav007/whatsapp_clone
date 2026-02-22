<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    error_response(405, 'Method not allowed.');
}

$currentUser = require_verified_auth_user();

json_response(200, [
    'ok' => true,
    'data' => list_contacts_for_user($currentUser['id']),
]);
