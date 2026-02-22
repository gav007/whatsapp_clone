<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    error_response(405, 'Method not allowed.');
}

logout_user();

json_response(200, [
    'ok' => true,
    'data' => ['message' => 'Logged out.'],
]);
