<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/api_bootstrap.php';

global $mongo;

try {
    $dbName = $mongo->getDatabaseName();
    $count = count($mongo->find('properties'));

    api_json_success([
        'message' => 'OK',
        'database' => $dbName,
        'properties_count' => $count,
        'php_sapi' => PHP_SAPI,
    ]);
} catch (Throwable $e) {
    api_log('health', $e->getMessage());
    api_json_error('Health check failed.', 500, null, $e->getMessage());
}
