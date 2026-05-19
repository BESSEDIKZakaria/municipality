<?php
declare(strict_types=1);

/**
 * Shared bootstrap for all JSON APIs (municipal_assets).
 * - JSON Content-Type
 * - Loads mysqli ($mysqli from db.php)
 * - Strict response helpers
 */

if (!headers_sent()) {
    header('Content-Type: application/json; charset=utf-8');
}

if (ob_get_level() === 0) {
    ob_start();
}

register_shutdown_function(static function (): void {
    $lastError = error_get_last();
    if ($lastError === null) {
        return;
    }
    $fatalTypes = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];
    if (!in_array($lastError['type'] ?? 0, $fatalTypes, true)) {
        return;
    }
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(500);
    }
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    echo json_encode([
        'success' => false,
        'error' => 'خطأ داخلي في الخادم.',
        'message' => 'حدث خطأ غير متوقع أثناء تنفيذ الطلب.',
        'details' => (string) ($lastError['message'] ?? ''),
    ], JSON_UNESCAPED_UNICODE);
});

require_once dirname(__DIR__) . '/db.php';

/**
 * @return array<string, mixed>
 */
function api_read_json_body(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

/**
 * @param array<string, mixed> $payload
 */
function api_json_success(array $payload = [], int $http = 200): never
{
    http_response_code($http);
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    $out = array_merge(['success' => true], $payload);
    echo json_encode($out, JSON_UNESCAPED_UNICODE);
    exit;
}

function api_json_error(
    string $error,
    int $http = 400,
    ?string $message = null,
    ?string $details = null
): never {
    http_response_code($http);
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    $out = ['success' => false, 'error' => $error];
    if ($message !== null) {
        $out['message'] = $message;
    }
    if ($details !== null) {
        $out['details'] = $details;
    }
    echo json_encode($out, JSON_UNESCAPED_UNICODE);
    exit;
}

function api_log(string $channel, string $msg): void
{
    $line = date('c') . " [{$channel}] {$msg}\n";
    @file_put_contents(dirname(__DIR__) . '/api_debug.log', $line, FILE_APPEND | LOCK_EX);
    error_log('[municipal_assets:' . $channel . '] ' . $msg);
}
