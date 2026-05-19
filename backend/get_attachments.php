<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/api_bootstrap.php';
require_once __DIR__ . '/includes/auth.php';

global $mongo;

auth_require_login_json();

$propertyId = isset($_GET['property_id']) ? (int) $_GET['property_id'] : 0;
if ($propertyId <= 0) {
    api_json_error('property_id required.', 400, 'معرّف الملك مطلوب.');
}

try {
    $prop = $mongo->findOne('properties', ['property_id' => $propertyId]);
    $rows = $prop && isset($prop['attachments']) ? $prop['attachments'] : [];
    
    // Sort by uploaded_at DESC
    usort($rows, function ($a, $b) {
        return strcmp($b['uploaded_at'] ?? '', $a['uploaded_at'] ?? '');
    });
    
    api_json_success(['message' => 'OK', 'data' => $rows]);
} catch (Throwable $e) {
    api_log('get_attachments', $e->getMessage());
    api_json_error('Failed.', 500, null, $e->getMessage());
}
