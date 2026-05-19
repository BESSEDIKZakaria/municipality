<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/api_bootstrap.php';
require_once __DIR__ . '/includes/auth.php';

global $mongo;

auth_require_login_json();

try {
    $designations = $mongo->find('property_designations', [], ['is_revenue_generating' => 1, 'name_ar' => 1]);
    $usages = $mongo->find('property_usages', [], ['name_ar' => 1]);
    $districts = $mongo->find('districts', [], ['name_ar' => 1]);

    api_json_success([
        'message' => 'OK',
        'data' => [
            'designations' => $designations,
            'usages' => $usages,
            'districts' => $districts,
        ],
    ]);
} catch (Throwable $e) {
    api_log('get_lookups', $e->getMessage());
    api_json_error('Failed to load lookups.', 500, 'تعذر تحميل القوائم.', $e->getMessage());
}
