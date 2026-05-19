<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/api_bootstrap.php';
require_once __DIR__ . '/includes/auth.php';

global $mongo;

try {
    $input = api_read_json_body();
    $username = trim((string) ($input['username'] ?? ''));
    $password = (string) ($input['password'] ?? '');
    if ($username === '' || $password === '') {
        api_json_error('اسم المستخدم وكلمة المرور مطلوبان.', 400, 'بيانات ناقصة.');
    }
    if (!auth_login($mongo, $username, $password)) {
        api_json_error('بيانات الدخول غير صحيحة.', 401, 'فشل تسجيل الدخول.');
    }
    $u = auth_current_user();
    api_json_success([
        'message' => 'تم تسجيل الدخول.',
        'data' => [
            'user_id' => $u['user_id'],
            'username' => $u['username'],
            'role' => $u['role'],
            'full_name' => $u['full_name'],
        ],
    ]);
} catch (Throwable $e) {
    api_log('login', $e->getMessage());
    api_json_error('خطأ في تسجيل الدخول.', 500, null, $e->getMessage());
}
