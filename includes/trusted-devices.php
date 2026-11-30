<?php
/**
 * SMS 2 - "Remember this device" after an email OTP sign-in.
 *
 * A remembered device skips the login email code until it expires (setting trusted_device_days,
 * default 30). Only the SHA-256 hash of the token is stored; the raw token lives in an HttpOnly cookie
 * (web) or is returned once to an API client (Student Portal) as device_token.
 * Every remembered device of a user is forgotten when their password changes.
 */
declare(strict_types=1);

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; } // include-only file

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/security.php';

const SMS_TRUSTED_DEVICE_COOKIE = 'SMS2_TRUSTED';

function smsTrustedDeviceDays(): int
{
    return max(1, min(90, (int) smsSetting('trusted_device_days', '30')));
}

/** Creates the table once per request. CREATE TABLE commits implicitly: never call it inside a transaction. */
function smsTrustedDevicesEnsureSchema(PDO $pdo): void
{
    static $done = [];
    $key = spl_object_id($pdo);
    if (isset($done[$key]) || $pdo->inTransaction()) {
        return;
    }
    $done[$key] = true;
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `sms2_trusted_devices` (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id INT UNSIGNED NOT NULL,
            token_hash CHAR(64) NOT NULL,
            client_id VARCHAR(80) NOT NULL DEFAULT 'web',
            user_agent VARCHAR(255) NOT NULL DEFAULT '',
            ip VARCHAR(45) NOT NULL DEFAULT '',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            last_used_at DATETIME DEFAULT NULL,
            expires_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uniq_trusted_token (token_hash),
            KEY idx_trusted_user (user_id),
            KEY idx_trusted_expires (expires_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
}

function smsTrustedDevicesDb(): ?PDO
{
    $pdo = db();
    if ($pdo instanceof PDO) {
        smsTrustedDevicesEnsureSchema($pdo);
    }
    return $pdo instanceof PDO ? $pdo : null;
}

/**
 * Remembers a device for the user and returns the raw token (shown or set once, never stored).
 * @return array{token: string, expires_at: string, expires_in: int}
 */
function smsTrustedDeviceCreate(PDO $pdo, int $userId, string $clientId = 'web'): array
{
    smsTrustedDevicesEnsureSchema($pdo);
    $pdo->exec('DELETE FROM `sms2_trusted_devices` WHERE expires_at < NOW()');
    $token = bin2hex(random_bytes(32));
    $seconds = smsTrustedDeviceDays() * 86400;
    $pdo->prepare(
        'INSERT INTO `sms2_trusted_devices` (user_id, token_hash, client_id, user_agent, ip, expires_at)
         VALUES (?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL ? SECOND))'
    )->execute([
        $userId,
        hash('sha256', $token),
        mb_substr($clientId, 0, 80),
        mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
        mb_substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
        $seconds,
    ]);
    $expiresAt = (string) $pdo->query('SELECT DATE_ADD(NOW(), INTERVAL ' . $seconds . ' SECOND)')->fetchColumn();

    return ['token' => $token, 'expires_at' => $expiresAt, 'expires_in' => $seconds];
}

/** True when the token belongs to this user and client and has not expired. Touches last_used_at. */
function smsTrustedDeviceIsValid(PDO $pdo, int $userId, string $token, string $clientId = 'web'): bool
{
    if ($userId <= 0 || preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
        return false;
    }
    smsTrustedDevicesEnsureSchema($pdo);
    // A device remembered before the last password change no longer counts: every way of changing
    // a password (own change, Forgot password, admin reset) sets password_changed_at.
    $stmt = $pdo->prepare(
        "SELECT d.id FROM `sms2_trusted_devices` d
           JOIN `sms2_users` u ON u.id = d.user_id
          WHERE d.token_hash = ? AND d.user_id = ? AND d.client_id = ? AND d.expires_at > NOW()
            AND u.status = 'active'
            AND (u.password_changed_at IS NULL OR d.created_at >= u.password_changed_at)
          LIMIT 1"
    );
    $stmt->execute([hash('sha256', $token), $userId, $clientId]);
    $id = $stmt->fetchColumn();
    if ($id === false) {
        return false;
    }
    $pdo->prepare('UPDATE `sms2_trusted_devices` SET last_used_at = NOW() WHERE id = ?')->execute([(int) $id]);

    return true;
}

/** Forgets every remembered device of a user (after a password change or on request). */
function smsTrustedDevicesRevokeAll(PDO $pdo, int $userId): int
{
    smsTrustedDevicesEnsureSchema($pdo);
    $stmt = $pdo->prepare('DELETE FROM `sms2_trusted_devices` WHERE user_id = ?');
    $stmt->execute([$userId]);

    return $stmt->rowCount();
}

/** @return list<array<string, mixed>> the user's remembered devices, newest first */
function smsTrustedDevicesForUser(PDO $pdo, int $userId): array
{
    smsTrustedDevicesEnsureSchema($pdo);
    $stmt = $pdo->prepare(
        'SELECT d.id, d.client_id, d.user_agent, d.ip, d.created_at, d.last_used_at, d.expires_at
           FROM `sms2_trusted_devices` d JOIN `sms2_users` u ON u.id = d.user_id
          WHERE d.user_id = ? AND d.expires_at > NOW()
            AND (u.password_changed_at IS NULL OR d.created_at >= u.password_changed_at)
          ORDER BY d.id DESC'
    );
    $stmt->execute([$userId]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/* ------------------------------------------------------------------ web cookie */

function smsTrustedDeviceCookieToken(): string
{
    $raw = (string) ($_COOKIE[SMS_TRUSTED_DEVICE_COOKIE] ?? '');
    return preg_match('/^[a-f0-9]{64}$/', $raw) === 1 ? $raw : '';
}

/** True when this browser was remembered by this user. */
function smsTrustedDeviceCookieValidFor(int $userId): bool
{
    $token = smsTrustedDeviceCookieToken();
    $pdo = $token !== '' ? smsTrustedDevicesDb() : null;

    return $pdo !== null && smsTrustedDeviceIsValid($pdo, $userId, $token, 'web');
}

/** Remembers this browser for the user (sets the cookie). */
function smsTrustedDeviceRememberBrowser(int $userId): bool
{
    $pdo = smsTrustedDevicesDb();
    if ($pdo === null || headers_sent()) {
        return false;
    }
    $device = smsTrustedDeviceCreate($pdo, $userId, 'web');
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';

    return setcookie(SMS_TRUSTED_DEVICE_COOKIE, $device['token'], [
        'expires' => time() + $device['expires_in'],
        'path' => '/',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function smsTrustedDeviceForgetBrowserCookie(): void
{
    if (!headers_sent() && isset($_COOKIE[SMS_TRUSTED_DEVICE_COOKIE])) {
        setcookie(SMS_TRUSTED_DEVICE_COOKIE, '', ['expires' => time() - 3600, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
    }
}
