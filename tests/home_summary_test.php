<?php
declare(strict_types=1);

/**
 * Home summary and announcement visibility: who sees which announcement and banner, the API fields,
 * and the home-page match.
 *
 *   php tests/home_summary_test.php                              (rules only)
 *   SMS2_TEST_DB=crad_qa_... php tests/home_summary_test.php      (adds database checks; rolled back)
 */
require_once __DIR__ . '/../config/config.php';
require_once ROOT_PATH . '/includes/announcements.php';
require_once ROOT_PATH . '/includes/home-summary.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once ROOT_PATH . '/includes/navigation-context.php';

$checks = 0;
$check = static function (bool $ok, string $label) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    ++$checks;
    echo "PASS: $label\n";
};

$today = date('Y-m-d');
$base = ['status' => 'published', 'audience' => 'all', 'scheduled_for' => '', 'expires_at' => ''];
$check(smsAnnouncementVisibleTo($base, 'adviser') && smsAnnouncementVisibleTo($base, 'student'), '"all" is seen by every role');
$check(smsAnnouncementVisibleTo(['audience' => 'adviser'] + $base, 'adviser') && !smsAnnouncementVisibleTo(['audience' => 'adviser'] + $base, 'panel'), 'A role audience is seen only by that role');
$check(!smsAnnouncementVisibleTo(['status' => 'draft'] + $base, 'adviser'), 'Drafts are hidden');
$check(!smsAnnouncementVisibleTo(['scheduled_for' => date('Y-m-d', strtotime('+2 days'))] + $base, 'adviser'), 'Scheduled for later is hidden');
$check(!smsAnnouncementVisibleTo(['expires_at' => date('Y-m-d', strtotime('-1 day'))] + $base, 'adviser'), 'Expired is hidden');
$check(smsAnnouncementVisibleTo(['expires_at' => $today] + $base, 'adviser'), 'Expiring today is still shown');
$check(smsAnnouncementVisibleTo(['status' => 'draft', 'audience' => 'panel'] + $base, 'registrar', true), 'Admins see every announcement');

$check(smsHomeInitials('Dr. Roberto M. Santos') === 'RS' && smsHomeInitials('Registrar') === 'R', 'Initials skip titles');
$check(mb_strlen(smsHomeExcerpt(str_repeat('word ', 100), 50)) <= 50, 'Excerpt is cut');

if (function_exists('smsRoleHomeUrl')) {
    $_SERVER['REQUEST_URI'] = (string) parse_url(smsRoleHomeUrl('panel'), PHP_URL_PATH);
    $check(smsIsRoleHomePage('panel'), 'The panel home page is recognized');
    $_SERVER['REQUEST_URI'] = '/modules/crad/pages/panel-applications.php';
    $check(!smsIsRoleHomePage('panel'), 'Another page is not the home page');
}

$database = (string) getenv('SMS2_TEST_DB');
if ($database === '') {
    echo "SKIP: database checks (set SMS2_TEST_DB to a disposable crad_qa_ database)\nOK: {$checks} checks\n";
    exit(0);
}
if (!str_starts_with($database, 'crad_qa_')) {
    throw new RuntimeException('Set SMS2_TEST_DB to a disposable crad_qa_ database.');
}
putenv('DB_DATABASE=' . $database);
$pdo = db();
smsEnsureAnnouncementTables();
$pdo->beginTransaction();
try {
    $ins = $pdo->prepare("INSERT INTO sms2_admin_announcements (title, body, image_path, status, audience, category, created_by_name, published_at)
                          VALUES (?, 'Body', ?, 'published', ?, 'General', 'Test', NOW())");
    $ins->execute(['zz_test adviser only', 'b0000000000000000000000000000002.png', 'adviser']);
    $adviserOnly = (int) $pdo->lastInsertId();
    $ins->execute(['zz_test everyone', null, 'all']);

    $forPanel = array_column(smsAnnouncementPublicRows(smsAnnouncementFetch(true, 50, 'panel')), 'title');
    $forAdviser = smsAnnouncementPublicRows(smsAnnouncementFetch(true, 50, 'adviser'));
    $check(in_array('zz_test everyone', $forPanel, true) && !in_array('zz_test adviser only', $forPanel, true), 'The panel list leaves out the adviser-only item');
    $row = array_values(array_filter($forAdviser, static fn(array $r): bool => $r['title'] === 'zz_test adviser only'))[0] ?? null;
    $check($row !== null && $row['has_image'] === true && $row['image_version'] > 0, 'Rows report has_image and image_version');
    $check(smsAnnouncementVisibleImage($adviserOnly, 'panel') === null, 'Another role cannot fetch the banner');
    $check(smsAnnouncementVisibleImage($adviserOnly, 'adviser') === null, 'A missing banner file gives no image (not an error)');

    require_once ROOT_PATH . '/includes/integration-data.php';
    $api = smsApiAnnouncements(['role_key' => 'adviser']);
    $apiRow = array_values(array_filter($api, static fn(array $r): bool => $r['title'] === 'zz_test adviser only'))[0] ?? null;
    $check($apiRow !== null && $apiRow['has_image'] === true && array_key_exists('image_version', $apiRow), 'API rows carry has_image and image_version');
} finally {
    $pdo->rollBack();
}

echo "OK: {$checks} checks\n";
