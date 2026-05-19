<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/api_bootstrap.php';
require_once __DIR__ . '/includes/auth.php';

auth_logout();
api_json_success(['message' => 'تم تسجيل الخروج.', 'data' => []]);
