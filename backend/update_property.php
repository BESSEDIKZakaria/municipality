<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/api_bootstrap.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/property_service.php';

global $mongo;

auth_require_roles(['ADMIN', 'CLERK']);

try {
    $input = api_read_json_body();
    $propertyId = (int) ($input['property_id'] ?? 0);
    unset($input['property_id']);

    property_service_update($mongo, $propertyId, $input);

    $verifyDoc = $mongo->findOne('properties', ['property_id' => $propertyId]);

    if (!$verifyDoc) {
        api_json_error('Update not verified.', 500, 'لم يُؤكَّد التحديث.', 'Row missing after update.');
    }

    api_log('update_property', 'OK property_id=' . $propertyId);
    api_json_success([
        'message' => 'تم تحديث السجل.',
        'data' => ['property_id' => $propertyId, 'verified_in_db' => true],
    ]);
} catch (InvalidArgumentException $e) {
    api_json_error($e->getMessage(), 400, $e->getMessage());
} catch (OutOfBoundsException $e) {
    api_json_error($e->getMessage(), 404, $e->getMessage());
} catch (Throwable $e) {
    $isDup = str_contains($e->getMessage(), 'مُسجّل مسبقاً') || str_contains($e->getMessage(), 'Duplicate');
    $msg = $isDup ? 'رقم الجرد مُسجّل مسبقاً.' : 'فشل تحديث السجل.';
    api_log('update_property', $e->getMessage());
    api_json_error($msg, 500, 'فشل التحديث.', $e->getMessage());
}
