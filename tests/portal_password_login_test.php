<?php
/**
 * Password grant test: the Student Portal's own login page checks the password at SMS 2
 * (lockout, role, email-code challenge, one-time use, remembered device).
 *
 * Run from the project folder against a TEST database:
 *   DB_DATABASE=crad_qa_... php tests/portal_password_login_test.php
 *
 * Uses only zz_test_* accounts and a zz-test-* API client, and removes them at the end.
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
require_once __DIR__ . '/../includes/integration.php';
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
$clientId = 'zz-test-pwportal';
$users = ['zz_test_pw_student', 'zz_test_pw_adviser'];
$cleanup = static function () use ($pdo, $clientId, $users): void {
    $pdo->prepare('DELETE FROM sms2_api_mfa_challenges WHERE client_id = ?')->execute([$clientId]);
    $pdo->prepare('DELETE FROM sms2_api_refresh_tokens WHERE client_id = ?')->execute([$clientId]);
    $pdo->prepare('DELETE FROM sms2_api_clients WHERE client_id = ?')->execute([$clientId]);
    $in = implode(',', array_fill(0, count($users), '?'));
    $pdo->prepare("DELETE FROM sms2_user_authenticators WHERE user_id IN (SELECT id FROM sms2_users WHERE username IN ($in))")->execute($users);
    $pdo->prepare("DELETE FROM sms2_trusted_devices WHERE user_id IN (SELECT id FROM sms2_users WHERE username IN ($in))")->execute($users);
    $pdo->prepare("DELETE FROM sms2_security_otps WHERE user_id IN (SELECT id FROM sms2_users WHERE username IN ($in))")->execute($users);
    $pdo->prepare("DELETE FROM sms2_users WHERE username IN ($in)")->execute($users);
    $pdo->prepare('DELETE FROM sms2_login_throttles WHERE ip_address = ?')->execute([smsClientIp()]);
};

/** Signs in with the password and returns [challenge token, result]. */
$challenge = static function (array $client, string $user, string $deviceToken = '') {
    $r = smsApiPasswordLogin($client, $user, 'ZzTest#2026', $deviceToken);
    return [(string) ($r['mfa']['mfa_token'] ?? ''), $r];
};

try {
    smsIntegrationDb();
    smsEnsureAuthenticatorTable();
    smsEnsureSecurityTables();
    smsTrustedDevicesDb();
    $cleanup();
    $hash = password_hash('ZzTest#2026', PASSWORD_DEFAULT);
    $insert = $pdo->prepare("INSERT INTO sms2_users (username, email, password_hash, full_name, role_key, student_id, status) VALUES (?, ?, ?, ?, ?, ?, 'active')");
    $insert->execute(['zz_test_pw_student', 'zz_test_pw_student@example.test', $hash, 'Zz Pw Student', 'student', 'ZZPW0001']);
    $studentId = (int) $pdo->lastInsertId();
    $insert->execute(['zz_test_pw_adviser', 'zz_test_pw_adviser@example.test', $hash, 'Zz Pw Adviser', 'adviser', null]);
    smsApiClientUpsert($clientId, ['name' => 'Zz Portal', 'redirect_uris' => 'http://127.0.0.1:9/cb', 'allowed_roles' => 'student']);
    $client = smsApiClientFind($clientId);

    [$token, $r] = $challenge($client, 'zz_test_pw_student');
    check('right password gets an email-code challenge, not tokens', empty($r['ok']) && $token !== '');
    check('email is the only method', ($r['mfa']['methods'] ?? []) === ['email']);
    check('code was sent right away (masked address only)', array_key_exists('email_sent', $r['mfa']) && !str_contains((string) ($r['mfa']['sent_to'] ?? ''), 'zz_test_pw_student@'));

    $r = smsApiPasswordLogin($client, 'zz_test_pw_student', 'wrong');
    check('wrong password is refused', empty($r['ok']) && $r['error'] === 'invalid_grant');
    check('refusal says attempts left', str_contains((string) $r['message'], 'attempt'));
    smsClearLoginThrottle('zz_test_pw_student');
    $pdo->exec("UPDATE sms2_users SET failed_login_attempts = 0 WHERE username = 'zz_test_pw_student'");

    $r = smsApiPasswordLogin($client, 'zz_test_pw_adviser', 'ZzTest#2026');
    check('staff account is refused', empty($r['ok']) && $r['error'] === 'access_denied');

    $bad = smsApiMfaVerify($client, $token, 'email', '000000');
    check('wrong code is refused', empty($bad['ok']) && $bad['error'] === 'invalid_code');
    $code = (string) smsCreateOtp($studentId, 'login_2fa', 'System');
    $other = $client;
    $other['client_id'] = 'someone-else';
    check('challenge is bound to the client', smsApiMfaVerify($other, $token, 'email', $code)['error'] === 'mfa_expired');
    check('Authenticator codes are not accepted while the app is off', empty(smsApiMfaVerify($client, $token, 'authenticator', '123456')['ok']));
    $ok = smsApiMfaVerify($client, $token, 'email', $code, true);
    check('right email code finishes sign-in', !empty($ok['ok']) && (int) $ok['user']['id'] === $studentId);
    $deviceToken = (string) ($ok['device']['device_token'] ?? '');
    check('remember returns a device token with its lifetime', strlen($deviceToken) === 64 && (int) ($ok['device']['device_expires_in'] ?? 0) === smsTrustedDeviceDays() * 86400);
    check('only the hash of the device token is stored', (int) $pdo->query("SELECT COUNT(*) FROM sms2_trusted_devices WHERE token_hash = '" . hash('sha256', $deviceToken) . "'")->fetchColumn() === 1
        && (int) $pdo->query("SELECT COUNT(*) FROM sms2_trusted_devices WHERE token_hash = '" . $deviceToken . "'")->fetchColumn() === 0);
    check('challenge works once', smsApiMfaVerify($client, $token, 'email', $code)['error'] === 'mfa_expired');

    $r = smsApiPasswordLogin($client, 'zz_test_pw_student', 'ZzTest#2026', $deviceToken);
    check('remembered device signs in without a code', !empty($r['ok']) && (int) $r['user']['id'] === $studentId);
    check('device token alone is not enough (wrong password refused)', empty(smsApiPasswordLogin($client, 'zz_test_pw_student', 'wrong', $deviceToken)['ok']));
    smsClearLoginThrottle('zz_test_pw_student');
    $pdo->exec("UPDATE sms2_users SET failed_login_attempts = 0 WHERE username = 'zz_test_pw_student'");
    [$otherToken] = $challenge($other, 'zz_test_pw_student', $deviceToken);
    check('a device token from another app is not accepted', $otherToken !== '');

    $pdo->prepare('UPDATE sms2_users SET password_changed_at = DATE_ADD(NOW(), INTERVAL 1 SECOND) WHERE id = ?')->execute([$studentId]);
    sleep(1);
    [$afterChange] = $challenge($client, 'zz_test_pw_student', $deviceToken);
    check('password change makes remembered devices ask for a code again', $afterChange !== '');

    $pdo->exec("UPDATE sms2_users SET must_change_password = 1 WHERE username = 'zz_test_pw_student'");
    [$forcedToken] = $challenge($client, 'zz_test_pw_student');
    $forced = smsApiMfaVerify($client, $forcedToken, 'email', (string) smsCreateOtp($studentId, 'login_2fa', 'System'));
    check('forced password change is reported after the code', empty($forced['ok']) && $forced['error'] === 'password_change_required');
    $pdo->exec("UPDATE sms2_users SET must_change_password = 0 WHERE username = 'zz_test_pw_student'");

    [$lockToken] = $challenge($client, 'zz_test_pw_student');
    $last = [];
    for ($i = 0; $i < smsCodeChallengeMaxAttempts(); $i++) {
        $last = smsApiMfaVerify($client, $lockToken, 'email', '000000');
    }
    check('too many wrong codes closes the challenge', ($last['error'] ?? '') === 'mfa_locked');
    check('closed challenge refuses the right code', empty(smsApiMfaVerify($client, $lockToken, 'email', (string) smsCreateOtp($studentId, 'login_2fa', 'System'))['ok']));
} finally {
    $cleanup();
}

echo PHP_EOL . $pass . ' passed, ' . $fail . ' failed' . PHP_EOL;
exit($fail === 0 ? 0 : 1);
