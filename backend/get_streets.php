<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/api_bootstrap.php';
require_once __DIR__ . '/includes/auth.php';

global $mongo;

auth_require_login_json();

$neighborhoodId = isset($_GET['neighborhood_id']) ? (int) $_GET['neighborhood_id'] : 0;
if ($neighborhoodId <= 0) {
    api_json_error('neighborhood_id required.', 400, 'معرّف الحي مطلوب.');
}

try {
    $rows = $mongo->find('streets', ['neighborhood_id' => $neighborhoodId], ['name_ar' => 1]);
    api_json_success(['message' => 'OK', 'data' => $rows]);
} catch (Throwable $e) {
    api_log('get_streets', $e->getMessage());
    api_json_error('Failed.', 500, null, $e->getMessage());
}
