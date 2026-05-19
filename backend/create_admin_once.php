<?php
declare(strict_types=1);

/**
 * One-time: creates default admin if users table is empty.
 * DELETE this file after first use in production.
 */
require_once __DIR__ . '/includes/api_bootstrap.php';

global $mongo;

header('Content-Type: text/plain; charset=utf-8');

try {
    $c = count($mongo->find('users'));
    if ($c > 0) {
        echo "Users already exist. Nothing to do.\n";
        exit;
    }
    $hash = password_hash('Admin@123', PASSWORD_DEFAULT);
    
    $userDoc = [
        'user_id' => 1,
        'username' => 'admin',
        'password_hash' => $hash,
        'full_name' => 'مدير النظام',
        'role' => 'ADMIN',
        'is_active' => 1
    ];
    
    $mongo->insertOne('users', $userDoc);
    echo "Created user admin / Admin@123 — change password immediately.\n";
} catch (Throwable $e) {
    http_response_code(500);
    echo 'Error: ' . $e->getMessage();
}
