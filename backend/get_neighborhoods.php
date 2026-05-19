<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/api_bootstrap.php';
require_once __DIR__ . '/includes/auth.php';

global $mongo;

auth_require_login_json();

$districtId = isset($_GET['district_id']) ? (int) $_GET['district_id'] : 0;
if ($districtId <= 0) {
    api_json_error('district_id required.', 400, 'معرّف المقاطعة مطلوب.');
}

try {
    $rows = $mongo->find('neighborhoods', ['district_id' => $districtId], ['name_ar' => 1]);
    api_json_success(['message' => 'OK', 'data' => $rows]);
} catch (Throwable $e) {
    api_log('get_neighborhoods', $e->getMessage());
    api_json_error('Failed.', 500, null, $e->getMessage());
}
