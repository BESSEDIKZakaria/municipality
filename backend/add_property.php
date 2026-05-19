<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/api_bootstrap.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/property_service.php';

global $mongo;

auth_require_roles(['ADMIN', 'CLERK']);

try {
    $input = api_read_json_body();
    $data = property_service_create($mongo, $input);

    if (!$data['verified_in_db']) {
        api_json_error(
            'Insert not verified in database.',
            500,
            'لم يُؤكَّد حفظ السجل.',
            'Verification failed.'
        );
    }

    api_log('add_property', 'OK property_id=' . $data['property_id']);
    api_json_success([
        'message' => 'تم حفظ السجل.',
        'data' => $data,
    ]);
} catch (InvalidArgumentException $e) {
    api_json_error($e->getMessage(), 400, $e->getMessage());
} catch (Throwable $e) {
    $isDup = str_contains($e->getMessage(), 'مُسجّل مسبقاً') || str_contains($e->getMessage(), 'Duplicate');
    $msg = $isDup ? 'رقم الجرد مُسجّل مسبقاً.' : 'فشل إضافة السجل.';
    api_log('add_property', $e->getMessage());
    api_json_error($msg, 500, 'فشل الحفظ.', $e->getMessage());
}
