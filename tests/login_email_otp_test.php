<?php
/**
 * SMS 2 sign-in with an email code on every login, "Remember this device", masked email,
 * resend limits kept in the database, the Authenticator feature switch and the break-glass setting.
 *
 * Run against a TEST database (accounts are zz_test_* and removed at the end):
 *   DB_DATABASE=crad_qa_... php tests/login_email_otp_test.php
 * No real e-mail is needed: the test reads the code with smsCreateOtp().
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$_SESSION = [];
$_SERVER['REMOTE_ADDR'] = '192.0.2.' . random_int(10, 250);
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/authentication.php';
require_once __DIR__ . '/../includes/totp.php';
require_once __DIR__ . '/../includes/security-workflow.php';
require_once __DIR__ . '/../includes/trusted-devices.php';

$pass = 0;
$fail = 0;
function check(string $name, bool $ok): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . PHP_EOL;
}

$pdo = getDatabaseConnection();
$username = 'zz_test_otp_staff';
$cleanup = static function () use ($pdo, $username): void {
    $pdo->prepare('DELETE FROM sms2_trusted_devices WHERE user_id IN (SELECT id FROM sms2_users WHERE username = ?)')->execute([$username]);
    $pdo->prepare('DELETE FROM sms2_security_otps WHERE user_id IN (SELECT id FROM sms2_users WHERE username = ?)')->execute([$username]);
    $pdo->prepare('DELETE FROM sms2_user_authenticators WHERE user_id IN (SELECT id FROM sms2_users WHERE username = ?)')->execute([$username]);
    $pdo->prepare('DELETE FROM sms2_users WHERE username = ?')->execute([$username]);
    $pdo->prepare('DELETE FROM sms2_login_throttles WHERE ip_address = ?')->execute([smsClientIp()]);
};
$freshSession = static function (): void {
    $_SESSION = [];
    $_COOKIE = [];
};

try {
    smsEnsureSecurityTables();
    smsEnsureAuthenticatorTable();
    smsTrustedDevicesDb();
    $cleanup();
    $pdo->prepare("INSERT INTO sms2_users (username, email, password_hash, full_name, role_key, status, password_changed_at)
                   VALUES (?, 'zz_test_otp_staff@example.test', ?, 'Zz Otp Staff', 'crad_officer', 'active', DATE_SUB(NOW(), INTERVAL 1 DAY))")
        ->execute([$username, password_hash('ZzTest#2026', PASSWORD_DEFAULT)]);
    $userId = (int) $pdo->lastInsertId();

    // Email masking
    check('email is masked', smsMaskEmail('juandelacruz@gmail.com') === 'ju**********@gmail.com');
    check('short local part keeps one letter', smsMaskEmail('ab@x.com') === 'a*@x.com' && smsMaskEmail('nope') === '');

    // Every login asks for an email code
    $freshSession();
    $r = smsLoginAttempt($username, 'ZzTest#2026');
    check('right password asks for the email code', empty($r['ok']) && !empty($r['needs_2fa']));
    check('pending sign-in uses email', ($_SESSION['pending_2fa']['method'] ?? '') === 'email' && empty($_SESSION['user_id']));
    check('code is created right away', (int) $pdo->query("SELECT COUNT(*) FROM sms2_security_otps WHERE user_id = {$userId} AND purpose = 'login_2fa'")->fetchColumn() === 1);
    check('verify page shows only a masked address', ($_SESSION['pending_2fa']['email_masked'] ?? '') === 'zz***************@example.test');
    check('wrong password is still refused', empty(smsLoginAttempt($username, 'wrong')['needs_2fa']));
    smsClearLoginThrottle($username);
    $pdo->exec("UPDATE sms2_users SET failed_login_attempts = 0 WHERE id = {$userId}");

    // The code: hashed, single use, expires
    $code = (string) smsCreateOtp($userId, 'login_2fa', 'System');
    check('only the hash of the code is stored', (int) $pdo->query("SELECT COUNT(*) FROM sms2_security_otps WHERE code_hash = '" . hash('sha256', $code) . "'")->fetchColumn() === 1
        && (int) $pdo->query("SELECT COUNT(*) FROM sms2_security_otps WHERE code_hash = '{$code}'")->fetchColumn() === 0);
    check('right code works once', smsVerifyOtp($userId, 'login_2fa', $code) && !smsVerifyOtp($userId, 'login_2fa', $code));
    $expired = (string) smsCreateOtp($userId, 'login_2fa', 'System');
    $pdo->exec("UPDATE sms2_security_otps SET expires_at = DATE_SUB(NOW(), INTERVAL 1 SECOND) WHERE user_id = {$userId} AND used_at IS NULL");
    check('expired code is refused', !smsVerifyOtp($userId, 'login_2fa', $expired));
    $first = (string) smsCreateOtp($userId, 'login_2fa', 'System');
    smsCreateOtp($userId, 'login_2fa', 'System');
    check('a new code replaces the old one', !smsVerifyOtp($userId, 'login_2fa', $first));

    // Resend limit kept in the database (a new browser session does not reset it)
    $freshSession();
    $resend = smsCheckOtpResendAllowed($userId, 'login_2fa');
    check('resend inside the cooldown waits, even in a new session', empty($resend['ok']) && (int) $resend['wait_seconds'] > 0);
    $pdo->exec("UPDATE sms2_security_otps SET created_at = DATE_SUB(NOW(), INTERVAL 2 MINUTE) WHERE user_id = {$userId}");
    $freshSession();
    check('too many codes in a short time is locked', !empty(smsCheckOtpResendAllowed($userId, 'login_2fa')['locked']));
    $pdo->exec("UPDATE sms2_security_otps SET created_at = DATE_SUB(NOW(), INTERVAL 1 HOUR) WHERE user_id = {$userId}");
    $freshSession();
    check('after the window, a code may be sent again', !empty(smsCheckOtpResendAllowed($userId, 'login_2fa')['ok']));

    // Remember this device
    $device = smsTrustedDeviceCreate($pdo, $userId, 'web');
    check('device is remembered for the configured days', $device['expires_in'] === smsTrustedDeviceDays() * 86400);
    $freshSession();
    $_COOKIE[SMS_TRUSTED_DEVICE_COOKIE] = $device['token'];
    $r = smsLoginAttempt($username, 'ZzTest#2026');
    check('remembered browser signs in without a code', !empty($r['ok']) && (int) ($_SESSION['user_id'] ?? 0) === $userId);
    $freshSession();
    $_COOKIE[SMS_TRUSTED_DEVICE_COOKIE] = str_repeat('a', 64);
    check('an unknown device token still asks for a code', !empty(smsLoginAttempt($username, 'ZzTest#2026')['needs_2fa']));
    check('a device is not valid for another user', !smsTrustedDeviceIsValid($pdo, $userId + 999999, $device['token']));
    $pdo->prepare('UPDATE sms2_trusted_devices SET expires_at = DATE_SUB(NOW(), INTERVAL 1 SECOND) WHERE token_hash = ?')->execute([hash('sha256', $device['token'])]);
    check('an expired device asks for a code again', !smsTrustedDeviceIsValid($pdo, $userId, $device['token']));
    $second = smsTrustedDeviceCreate($pdo, $userId, 'web');
    $pdo->exec("UPDATE sms2_users SET password_changed_at = DATE_ADD(NOW(), INTERVAL 1 SECOND) WHERE id = {$userId}");
    sleep(1);
    check('a password change forgets remembered devices', !smsTrustedDeviceIsValid($pdo, $userId, $second['token']) && smsTrustedDevicesForUser($pdo, $userId) === []);
    $third = smsTrustedDeviceCreate($pdo, $userId, 'web');
    check('forget all removes them', smsTrustedDevicesRevokeAll($pdo, $userId) >= 1 && !smsTrustedDeviceIsValid($pdo, $userId, $third['token']));

    // Authenticator feature switch
    $secret = smsAuthenticatorBeginSetup($userId);
    smsSetSetting('authenticator_enabled', '1');
    smsAuthenticatorConfirmEnable($userId, smsTotpCode((string) $secret));
    check('with the feature on, the Authenticator works', smsAuthenticatorIsEnabled($userId) && smsAuthenticatorVerifyLogin($userId, smsTotpCode((string) $secret)));
    smsSetSetting('authenticator_enabled', '0');
    check('with the feature off, a stored Authenticator is ignored', !smsAuthenticatorIsEnabled($userId) && !smsAuthenticatorVerifyLogin($userId, smsTotpCode((string) $secret)));
    check('section label follows the switch', smsSignInSecurityLabel() === 'Devices & Passkey');

    // Break-glass and the setting
    putenv('SMS2_LOGIN_OTP=off');
    check('SMS2_LOGIN_OTP=off turns the code off (mail outage)', !smsLoginOtpRequired());
    $freshSession();
    check('with it off, the password alone signs in', !empty(smsLoginAttempt($username, 'ZzTest#2026')['ok']));
    putenv('SMS2_LOGIN_OTP');
    check('without the override the code is required', smsLoginOtpRequired());
} finally {
    putenv('SMS2_LOGIN_OTP');
    smsSetSetting('authenticator_enabled', '0');
    $cleanup();
}

echo PHP_EOL . $pass . ' passed, ' . $fail . ' failed' . PHP_EOL;
exit($fail === 0 ? 0 : 1);
