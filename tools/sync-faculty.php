<?php
/**
 * SMS 2 - Faculty accounts sync (CRAD as client of the Faculty module API).
 *
 * Ready for the Faculty module: until its API exists, run it against the fixture.
 *
 *   php tools/sync-faculty.php --fixture=tests/fixtures/faculty-api-sample.json --dry-run
 *   php tools/sync-faculty.php                 (uses FACULTY_API_URL and FACULTY_API_KEY)
 *
 * Options:
 *   --fixture=PATH   Read the Faculty API response from a JSON file instead of the network
 *   --dry-run        Print what would change; write nothing
 *
 * What it does (docs/INTEGRATION-API.md section 7):
 *   - links each employee_id to an sms2_users account (by employee_id, else by email),
 *   - updates name, email, department, college and degree in sms2_faculty_links,
 *   - creates an account (random password, must_change_password = 1) only for a new person with a CRAD role,
 *   - status "inactive" makes the account inactive (never deleted),
 *   - only CRAD faculty roles are written; admin roles are never changed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/audit.php';
require_once __DIR__ . '/../includes/faculty-directory.php';

$options = getopt('', ['fixture:', 'dry-run']);
$dryRun = array_key_exists('dry-run', $options);
$fixture = isset($options['fixture']) ? (string) $options['fixture'] : '';

if ($fixture !== '') {
    $path = is_file($fixture) ? $fixture : dirname(__DIR__) . '/' . ltrim($fixture, '/\\');
    if (!is_file($path)) {
        fwrite(STDERR, "Fixture not found: {$fixture}\n");
        exit(1);
    }
    $raw = (string) file_get_contents($path);
} else {
    $url = (string) (sms2_env_first(['FACULTY_API_URL']) ?? '');
    $key = (string) (sms2_env_first(['FACULTY_API_KEY']) ?? '');
    if ($url === '' || $key === '') {
        fwrite(STDERR, "FACULTY_API_URL and FACULTY_API_KEY are not set. The Faculty module API is not connected yet.\n"
            . "Test with: php tools/sync-faculty.php --fixture=tests/fixtures/faculty-api-sample.json --dry-run\n");
        exit(2);
    }
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key, 'Accept: application/json'],
    ]);
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if (!is_string($raw) || $status !== 200) {
        fwrite(STDERR, "Faculty API request failed (HTTP {$status}).\n");
        exit(1);
    }
}

$decoded = json_decode($raw, true);
$records = is_array($decoded['data'] ?? null) ? $decoded['data'] : null;
if ($records === null) {
    fwrite(STDERR, "Unexpected response: expected {\"data\": [...]}.\n");
    exit(1);
}

$pdo = db();
if (!$pdo instanceof PDO) {
    fwrite(STDERR, "Database unavailable.\n");
    exit(1);
}

smsFacultyEnsureSchema($pdo); // before any transaction: CREATE TABLE commits implicitly
$counts = ['create' => 0, 'update' => 0, 'skip' => 0, 'invalid' => 0];
foreach ($records as $item) {
    $normalized = smsFacultyNormalizeApiRecord($item);
    if (!$normalized['ok']) {
        $counts['invalid']++;
        echo 'INVALID  ' . $normalized['error'] . PHP_EOL;
        continue;
    }
    try {
        if (!$dryRun) {
            $pdo->beginTransaction();
        }
        $result = smsFacultyApplyApiRecord($pdo, $normalized['record'], $dryRun);
        if (!$dryRun) {
            $pdo->commit();
        }
        $counts[$result['action']]++;
        echo strtoupper(str_pad($result['action'], 8)) . ' ' . $result['message'] . PHP_EOL;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $counts['invalid']++;
        echo 'ERROR    ' . ($normalized['record']['employee_id'] ?? '?') . ': ' . $e->getMessage() . PHP_EOL;
    }
}

$summary = sprintf(
    '%sFaculty sync: %d created, %d updated, %d skipped, %d invalid.',
    $dryRun ? '[dry run] ' : '',
    $counts['create'], $counts['update'], $counts['skip'], $counts['invalid']
);
echo $summary . PHP_EOL;
if (!$dryRun && function_exists('logActivity')) {
    logActivity('faculty_sync', $summary, 'crad', null, 'Faculty sync');
}
exit($counts['invalid'] > 0 ? 1 : 0);
