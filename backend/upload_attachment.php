<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/api_bootstrap.php';
require_once __DIR__ . '/includes/auth.php';

global $mongo;

auth_require_roles(['ADMIN', 'CLERK']);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    api_json_error('Method not allowed.', 405, 'طريقة غير مسموحة.');
}

$propertyId = isset($_POST['property_id']) ? (int) $_POST['property_id'] : 0;
$kind = strtoupper(trim((string) ($_POST['kind'] ?? 'OTHER')));
if (!in_array($kind, ['BLOCK_PLAN', 'PHOTO', 'DOCUMENT', 'OTHER'], true)) {
    $kind = 'OTHER';
}

if ($propertyId <= 0) {
    api_json_error('property_id required.', 400, 'معرّف الملك مطلوب.');
}

if (empty($_FILES['file']) || !is_uploaded_file($_FILES['file']['tmp_name'])) {
    api_json_error('No file uploaded.', 400, 'لم يُرفع أي ملف.');
}

$prop = $mongo->findOne('properties', ['property_id' => $propertyId]);
if (!$prop) {
    api_json_error('Property not found.', 404, 'الملك غير موجود.');
}

$orig = (string) ($_FILES['file']['name'] ?? 'file');
$orig = preg_replace('/[^\\p{L}\\p{N}._\\- ]/u', '_', $orig);
if ($orig === '') {
    $orig = 'file';
}
$mime = $_FILES['file']['type'] !== '' ? (string) $_FILES['file']['type'] : null;
$maxBytes = 12 * 1024 * 1024;
if ((int) ($_FILES['file']['size'] ?? 0) > $maxBytes) {
    api_json_error('File too large.', 400, 'الملف كبير جداً (الحد 12 ميغابايت).');
}

$baseDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'properties' . DIRECTORY_SEPARATOR . $propertyId;
if (!is_dir($baseDir) && !@mkdir($baseDir, 0755, true)) {
    api_json_error('Cannot create upload directory.', 500, 'تعذر إنشاء مجلد التخزين.');
}

$ext = pathinfo($orig, PATHINFO_EXTENSION);
$safe = bin2hex(random_bytes(8)) . ($ext !== '' ? '.' . $ext : '');
$destPath = $baseDir . DIRECTORY_SEPARATOR . $safe;
if (!move_uploaded_file($_FILES['file']['tmp_name'], $destPath)) {
    api_json_error('Upload failed.', 500, 'فشل حفظ الملف.');
}

$fileUrl = 'uploads/properties/' . $propertyId . '/' . $safe;

try {
    $attachments = $prop['attachments'] ?? [];
    $maxId = 0;
    foreach ($attachments as $att) {
        $maxId = max($maxId, (int) ($att['attachment_id'] ?? 0));
    }
    $newAttachmentId = $maxId + 1;
    
    $newAttachment = [
        'attachment_id' => $newAttachmentId,
        'property_id' => $propertyId,
        'kind' => $kind,
        'file_name' => $orig,
        'mime_type' => $mime,
        'file_url' => $fileUrl,
        'uploaded_at' => date('Y-m-d H:i:s'),
    ];
    
    $mongo->updateOne(
        'properties',
        ['property_id' => $propertyId],
        ['$push' => ['attachments' => $newAttachment]]
    );
    
    api_json_success([
        'message' => 'تم رفع الملف.',
        'data' => [
            'attachment_id' => $newAttachmentId,
            'file_url' => $fileUrl,
            'file_name' => $orig,
            'kind' => $kind,
        ],
    ]);
} catch (Throwable $e) {
    @unlink($destPath);
    api_log('upload_attachment', $e->getMessage());
    api_json_error('Database error.', 500, 'فشل تسجيل المرفق.', $e->getMessage());
}
