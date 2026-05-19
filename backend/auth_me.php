<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/api_bootstrap.php';
require_once __DIR__ . '/includes/auth.php';

$u = auth_current_user();
if ($u === null) {
    // Anonymous session: allow app and public lookups without forcing login.
    api_json_success([
        'message' => 'OK',
        'data' => [
            'user_id' => 0,
            'username' => 'ضيف',
            'role' => 'CLERK',
            'full_name' => null,
        ],
    ]);
}
api_json_success(['message' => 'OK', 'data' => $u]);
