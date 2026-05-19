<?php
declare(strict_types=1);

/**
 * Session-based auth for JSON APIs (users table).
 */

function auth_session_start(): void
{
    if (session_status() === PHP_SESSION_NONE) {
        $isHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
        session_start([
            'cookie_httponly' => true,
            'cookie_secure' => $isHttps,
            'cookie_samesite' => 'Lax',
            'use_strict_mode' => true,
            'use_only_cookies' => true,
        ]);
    }
}

/**
 * @return array{user_id:int, username:string, role:string, full_name:?string}
 */
function auth_current_user(): ?array
{
    auth_session_start();
    if (empty($_SESSION['user_id']) || empty($_SESSION['role'])) {
        return null;
    }

    return [
        'user_id' => (int) $_SESSION['user_id'],
        'username' => (string) $_SESSION['username'],
        'role' => (string) $_SESSION['role'],
        'full_name' => isset($_SESSION['full_name']) ? (string) $_SESSION['full_name'] : null,
    ];
}

function auth_require_login_json(): array
{
    $u = auth_current_user();
    if ($u === null) {
        api_json_error('غير مصرّح.', 401, 'يجب تسجيل الدخول.');
    }

    return $u;
}

/**
 * @param list<string> $roles
 * @return array{user_id:int, username:string, role:string, full_name:?string}
 */
function auth_require_roles(array $roles): array
{
    $u = auth_require_login_json();
    if (!in_array($u['role'], $roles, true)) {
        api_json_error('صلاحيات غير كافية.', 403, 'هذا الإجراء غير مسموح لدورك.');
    }

    return $u;
}

function auth_login(object $db, string $username, string $password): bool
{
    if ($db instanceof MongoDBConnection) {
        $row = $db->findOne('users', ['username' => $username]);
    } else {
        $stmt = $db->prepare(
            'SELECT user_id, username, password_hash, full_name, role, is_active
             FROM users WHERE username = ? LIMIT 1'
        );
        $stmt->bind_param('s', $username);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
    }

    if (!$row || (int) ($row['is_active'] ?? 0) !== 1) {
        return false;
    }
    if (!password_verify($password, (string) $row['password_hash'])) {
        return false;
    }

    // Upgrade stored hash automatically when algorithm/cost policy changes.
    if (password_needs_rehash((string) $row['password_hash'], PASSWORD_DEFAULT)) {
        $newHash = password_hash($password, PASSWORD_DEFAULT);
        if ($db instanceof MongoDBConnection) {
            $db->updateOne('users', ['username' => $username], ['$set' => ['password_hash' => $newHash]]);
        } else {
            $up = $db->prepare('UPDATE users SET password_hash = ? WHERE user_id = ? LIMIT 1');
            $uid = (int) $row['user_id'];
            $up->bind_param('si', $newHash, $uid);
            $up->execute();
            $up->close();
        }
    }

    auth_session_start();
    session_regenerate_id(true);
    $_SESSION['user_id'] = (int) ($row['user_id'] ?? 0);
    $_SESSION['username'] = (string) $row['username'];
    $_SESSION['role'] = (string) $row['role'];
    $_SESSION['full_name'] = $row['full_name'] !== null ? (string) $row['full_name'] : null;

    return true;
}

function auth_logout(): void
{
    auth_session_start();
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
}
