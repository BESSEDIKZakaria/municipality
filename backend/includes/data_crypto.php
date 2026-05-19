<?php
declare(strict_types=1);

/**
 * Application-level field encryption for sensitive business data.
 *
 * Configure key via:
 * - APP_DATA_KEY_B64 (recommended): base64 of 32 random bytes
 * - APP_DATA_KEY (fallback): passphrase hashed to 32 bytes
 */

function data_crypto_key(): string
{
    static $key = null;
    if ($key !== null) {
        return $key;
    }

    // Load environment config once (contains APP_DATA_KEY_B64).
    static $envLoaded = false;
    if (!$envLoaded) {
        $envFile = dirname(__DIR__) . '/.env.php';
        if (is_file($envFile)) {
            require_once $envFile;
        }
        $envLoaded = true;
    }

    $b64 = (string) getenv('APP_DATA_KEY_B64');
    if ($b64 !== '') {
        $raw = base64_decode($b64, true);
        if (is_string($raw) && strlen($raw) === 32) {
            $key = $raw;
            return $key;
        }
    }

    $pass = (string) getenv('APP_DATA_KEY');
    if ($pass !== '') {
        $key = hash('sha256', $pass, true);
        return $key;
    }

    // ⛔ No key configured — refuse to run with a weak default.
    throw new RuntimeException(
        'APP_DATA_KEY_B64 not set. Create backend/.env.php or set the environment variable.'
    );
}

function data_encrypt_value(?string $plain): ?string
{
    if ($plain === null) {
        return null;
    }
    if ($plain === '') {
        return '';
    }
    if (str_starts_with($plain, 'enc:v1:')) {
        return $plain;
    }

    $iv = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt($plain, 'aes-256-gcm', data_crypto_key(), OPENSSL_RAW_DATA, $iv, $tag, '', 16);
    if (!is_string($cipher) || $tag === '') {
        throw new RuntimeException('Failed to encrypt field value.');
    }

    return 'enc:v1:' . base64_encode($iv . $tag . $cipher);
}

function data_decrypt_value(?string $value): ?string
{
    if ($value === null || $value === '') {
        return $value;
    }
    if (!str_starts_with($value, 'enc:v1:')) {
        return $value; // backward compatibility for old plaintext rows
    }

    $payload = substr($value, 7);
    $raw = base64_decode($payload, true);
    if (!is_string($raw) || strlen($raw) < 29) {
        return null;
    }

    $iv = substr($raw, 0, 12);
    $tag = substr($raw, 12, 16);
    $cipher = substr($raw, 28);
    $plain = openssl_decrypt($cipher, 'aes-256-gcm', data_crypto_key(), OPENSSL_RAW_DATA, $iv, $tag, '');

    return is_string($plain) ? $plain : null;
}

function data_blind_index(?string $plain): ?string
{
    if ($plain === null) {
        return null;
    }
    $normalized = trim($plain);
    if ($normalized === '') {
        return null;
    }

    return hash_hmac('sha256', $normalized, data_crypto_key());
}
