<?php
/**
 * DB time zone test: MySQL NOW() must match PHP date() on every runtime
 * connection, even when the MySQL server itself runs in UTC (HostForge).
 *
 * Run from the project folder:
 *   php tests/db_timezone_test.php
 *
 * Read-only: only runs SELECT / SET time_zone on its own sessions.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$_SESSION = [];
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../modules/crad/config/config.php';

$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($detail !== '' && !$ok ? ' (' . $detail . ')' : '') . PHP_EOL;
}

/** Seconds between MySQL NOW() and PHP time() read as local wall-clock time. */
function clockDrift(PDO $pdo): int
{
    $dbNow = (string) $pdo->query('SELECT NOW()')->fetchColumn();
    return abs(strtotime($dbNow) - time());
}

check('PHP runs in Asia/Manila', date_default_timezone_get() === 'Asia/Manila');

// 1. Simulate a UTC server session, then apply the fix.
$raw = new PDO(
    'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET,
    DB_USER,
    DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$raw->exec("SET time_zone = '+00:00'");
$utcDrift = clockDrift($raw);
check('UTC session is 8 hours off PHP before the fix', abs($utcDrift - 8 * 3600) < 120, "drift {$utcDrift}s");

sms2ApplyDbTimezone($raw);
check('session time zone is +08:00 after the fix', $raw->query('SELECT @@session.time_zone')->fetchColumn() === '+08:00');
check('NOW() matches PHP after the fix', clockDrift($raw) < 120, 'drift ' . clockDrift($raw) . 's');

// 2. The shared connections apply it on their own.
$main = getDatabaseConnection();
check('getDatabaseConnection() uses +08:00', $main->query('SELECT @@session.time_zone')->fetchColumn() === '+08:00');
check('getDatabaseConnection() NOW() matches PHP', clockDrift($main) < 120);

$crad = getCradDatabaseConnection();
check('getCradDatabaseConnection() uses +08:00', $crad->query('SELECT @@session.time_zone')->fetchColumn() === '+08:00');
check('getCradDatabaseConnection() NOW() matches PHP', clockDrift($crad) < 120);

echo PHP_EOL . "Passed: {$pass}, Failed: {$fail}" . PHP_EOL;
exit($fail === 0 ? 0 : 1);
