<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/api_bootstrap.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/property_service.php';

global $mongo;

auth_require_login_json();

try {
    $rows = property_service_fetch_all($mongo);
    api_json_success([
        'message' => 'OK',
        'data' => $rows,
    ]);
} catch (Throwable $e) {
    api_log('get_properties', $e->getMessage());
    api_json_error('Failed to fetch properties.', 500, 'تعذر تحميل البيانات.', $e->getMessage());
}
