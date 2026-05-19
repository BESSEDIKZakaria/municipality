<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/api_bootstrap.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/property_service.php';

global $mongo;

auth_require_roles(['ADMIN', 'CLERK']);

try {
    $input = api_read_json_body();
    $propertyId = (int) ($input['property_id'] ?? ($_GET['property_id'] ?? 0));

    property_service_delete($mongo, $propertyId);

    api_log('delete_property', 'OK property_id=' . $propertyId);
    api_json_success([
        'message' => 'تم حذف السجل.',
        'data' => ['property_id' => $propertyId, 'deleted' => true],
    ]);
} catch (InvalidArgumentException $e) {
    api_json_error($e->getMessage(), 400, $e->getMessage());
} catch (OutOfBoundsException $e) {
    api_json_error($e->getMessage(), 404, $e->getMessage());
} catch (Throwable $e) {
    api_log('delete_property', $e->getMessage());
    api_json_error('Failed to delete property.', 500, 'فشل الحذف.', $e->getMessage());
}
