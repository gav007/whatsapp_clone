<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    error_response(405, 'Method not allowed.');
}

$user = require_auth_user();
if ($user['email_verified_at'] !== null) {
    json_response(200, [
        'ok' => true,
        'data' => [
            'verification' => [
                'delivery' => 'already-verified',
            ],
        ],
    ]);
}

$verification = issue_verification_code_for_user($user);
$data = [
    'verification' => [
        'delivery' => $verification['delivery'],
    ],
];
if (is_string($verification['debug_code']) && $verification['debug_code'] !== '') {
    $data['verification']['debug_code'] = $verification['debug_code'];
}

json_response(200, [
    'ok' => true,
    'data' => $data,
]);
