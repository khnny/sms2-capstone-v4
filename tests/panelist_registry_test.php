<?php
declare(strict_types=1);

/**
 * Panelist registry: panel composition rule, DIT/CCS detection, Faculty API hook,
 * external account provisioning and expiry.
 *
 *   php tests/panelist_registry_test.php                       (rule checks only, no database)
 *   SMS2_TEST_DB=crad_qa_panelist php tests/panelist_registry_test.php   (adds database checks)
 *
 * The database part runs only against a disposable crad_qa_ database and rolls back.
 */
require_once __DIR__ . '/../config/config.php';
require_once ROOT_PATH . '/includes/faculty-directory.php';
require_once ROOT_PATH . '/modules/crad/includes/panelist-workflow.php';

$checks = 0;
$check = static function (bool $ok, string $label) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    ++$checks;
    echo "PASS: $label\n";
};

// --- Degree and department detection -------------------------------------------------
$check(smsFacultyIsDitTitle('DIT') && smsFacultyIsDitTitle('D.I.T.') && smsFacultyIsDitTitle('Doctor in Information Technology')
    && smsFacultyIsDitTitle('doctor of information technology'), 'DIT spellings are recognized');
$check(!smsFacultyIsDitTitle('PhD') && !smsFacultyIsDitTitle('MIT') && !smsFacultyIsDitTitle(''), 'Other degrees are not DIT');
$check(smsFacultyIsCcs('CCS') && smsFacultyIsCcs('bsit') && smsFacultyIsCcs('College of Computer Studies'), 'CCS and its programs count as CCS');
$check(!smsFacultyIsCcs('CBA') && !smsFacultyIsCcs('External') && !smsFacultyIsCcs(''), 'Other departments are not CCS');
$check(smsFacultyNormalizeDegreeLevel('doctorate') === 'Doctorate' && smsFacultyNormalizeDegreeLevel('PhD') === 'Doctorate'
    && smsFacultyNormalizeDegreeLevel('Masters') === 'Master' && smsFacultyNormalizeDegreeLevel('x') === '', 'Degree levels normalize');
$check(smsFacultyDisplayName('Juan Dela Cruz', 'DIT') === 'Juan Dela Cruz, DIT', 'Display name adds the degree');

// --- Panel composition rule ----------------------------------------------------------
$verified = '2026-11-29 10:00:00';
$externalDit = ['id' => 1, 'applicant_name' => 'Ext DIT', 'applicant_type' => 'external', 'college' => 'External', 'degree_title' => 'DIT', 'credentials_verified_at' => $verified];
$facultyDit = ['id' => 2, 'applicant_name' => 'CCS DIT', 'applicant_type' => 'internal', 'college' => 'CCS', 'degree_title' => 'DIT', 'credentials_verified_at' => $verified];
$ccsMember = ['id' => 3, 'applicant_name' => 'CCS MIT', 'applicant_type' => 'internal', 'college' => 'CCS', 'degree_title' => 'MIT', 'credentials_verified_at' => $verified];
$otherMember = ['id' => 4, 'applicant_name' => 'CBA MBA', 'applicant_type' => 'internal', 'college' => 'CBA', 'degree_title' => 'MBA', 'credentials_verified_at' => $verified];
$unverifiedDit = ['id' => 5, 'applicant_name' => 'Unverified', 'applicant_type' => 'external', 'college' => '', 'degree_title' => 'DIT', 'credentials_verified_at' => null];
$externalMember = ['id' => 6, 'applicant_name' => 'Ext PhD', 'applicant_type' => 'external', 'college' => 'External', 'degree_title' => 'PhD', 'credentials_verified_at' => $verified];

$check(cradPanelCompositionErrors([$externalDit, $ccsMember, $otherMember], 1) === [], 'External DIT chair + CCS + other dept is valid');
$check(cradPanelCompositionErrors([$facultyDit, $ccsMember, $otherMember], 2) === [], 'Faculty DIT chair is valid too');
$check(count(cradPanelCompositionErrors([$ccsMember, $facultyDit, $otherMember], 3)) === 1, 'Non-DIT chair is rejected');
$check(count(cradPanelCompositionErrors([$unverifiedDit, $ccsMember, $otherMember], 5)) === 1, 'Unverified DIT cannot chair');
$check(count(cradPanelCompositionErrors([$externalDit, $ccsMember, $externalMember], 1)) === 1, 'External member does not count as other department');
$check(count(cradPanelCompositionErrors([$externalDit, $otherMember], 1)) === 1, 'Missing CCS member is reported');
$check(count(cradPanelCompositionErrors([$facultyDit, $ccsMember], 2)) === 1, 'CCS chair does not count as the CCS member');
$check(cradPanelCompositionErrors([$ccsMember, $otherMember], 0) === ['Choose a panel chair.'], 'Missing chair is reported');
$check(cradPanelistCategory($unverifiedDit) === 'unverified' && cradPanelistCategory($otherMember) === 'other_department', 'Categories follow verification');
$check(cradDefaultExternalAccessExpiry(new DateTimeImmutable('2026-11-29')) === '2027-05-31'
    && cradDefaultExternalAccessExpiry(new DateTimeImmutable('2027-03-01')) === '2027-05-31', 'External access defaults to end of academic year');

// --- Faculty API record normalization (fixture) ----------------------------------------
$fixture = json_decode((string) file_get_contents(__DIR__ . '/fixtures/faculty-api-sample.json'), true);
$records = array_map('smsFacultyNormalizeApiRecord', $fixture['data']);
$check(count(array_filter($records, static fn(array $r): bool => $r['ok'])) === count($fixture['data']), 'Every fixture record is valid');
$check($records[0]['record']['college'] === 'CCS' && $records[0]['record']['degree_level'] === 'Doctorate', 'Fixture DIT faculty normalizes');
$check($records[1]['record']['college'] === 'CCS', 'BSCS department maps to CCS college');
$check($records[2]['record']['status'] === 'inactive', 'Inactive status is kept');
$check(!smsFacultyNormalizeApiRecord(['employee_id' => '', 'full_name' => 'x', 'email' => 'x@example.edu'])['ok'], 'Missing employee_id is invalid');
$check(smsFacultyNormalizeApiRecord(['employee_id' => 'E1', 'full_name' => 'X', 'email' => 'x@example.edu', 'roles' => ['superadmin', 'panel']])['record']['roles'] === ['panel'],
    'Sync never carries admin roles');

// --- Database checks -------------------------------------------------------------------
$database = (string) getenv('SMS2_TEST_DB');
if ($database === '') {
    echo "SKIP: database checks (set SMS2_TEST_DB to a disposable crad_qa_ database)\n";
    echo "OK: {$checks} checks\n";
    exit(0);
}
if (!str_starts_with($database, 'crad_qa_')) {
    throw new RuntimeException('Set SMS2_TEST_DB to a disposable crad_qa_ database.');
}
$pdo = new PDO('mysql:host=localhost;dbname=' . $database . ';charset=utf8mb4', 'root', '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
// DDL commits implicitly, so prepare the schema before the transaction.
cradEnsurePanelistWorkflowSchema($pdo);
smsFacultyEnsureSchema($pdo);
$poolColumns = $pdo->query('SHOW COLUMNS FROM `crad_panelist_pool`')->fetchAll(PDO::FETCH_COLUMN, 0);
$check(count(array_intersect(['applicant_type', 'user_id', 'college', 'degree_title', 'credentials_verified_at', 'access_expires_at'], $poolColumns)) === 6,
    'Pool has the registry columns');
cradEnsurePanelistWorkflowSchema($pdo);
$check(true, 'Schema upgrade can run twice');

$pdo->beginTransaction();
try {
    $suffix = bin2hex(random_bytes(4));
    $insertApp = $pdo->prepare(
        "INSERT INTO `crad_panelist_applications`
            (application_ref, resume_token_hash, applicant_name, applicant_email, status, application_data, applicant_type, user_id)
         VALUES (?, ?, ?, ?, 'Approved', '{}', ?, ?)"
    );

    // External applicant: approval provisions a panel account that must set its password.
    $extEmail = 'zz_test_ext_' . $suffix . '@example.edu';
    $insertApp->execute(['PA-T-' . $suffix, hash('sha256', 'a' . $suffix), 'Dr. Ext Panel', $extEmail, 'external', null]);
    $extAppId = (int) $pdo->lastInsertId();
    cradSyncApprovedPanelistPool($pdo, $extAppId);
    $poolId = (int) $pdo->query('SELECT id FROM crad_panelist_pool WHERE application_id = ' . $extAppId)->fetchColumn();
    $pdo->prepare("UPDATE crad_panelist_pool SET college = 'External', degree_title = 'DIT', degree_level = 'Doctorate',
        credentials_verified_at = NOW(), access_expires_at = DATE_ADD(CURDATE(), INTERVAL 30 DAY) WHERE id = ?")->execute([$poolId]);
    $account = cradProvisionExternalPanelistAccount($pdo, $poolId);
    $user = $pdo->query('SELECT role_key, status, must_change_password FROM sms2_users WHERE id = ' . (int) $account['user_id'])->fetch();
    $check($account['created'] && $user['role_key'] === 'panel' && (int) $user['must_change_password'] === 1 && $user['status'] === 'active',
        'External approval creates an active panel account that must set its password');
    $check((int) $pdo->query('SELECT user_id FROM crad_panelist_pool WHERE id = ' . $poolId)->fetchColumn() === $account['user_id'], 'Pool row links the new account');
    $check(cradUserIsApprovedPanelist($pdo, $account['user_id']), 'Approved external panelist is recognized');
    $again = cradProvisionExternalPanelistAccount($pdo, $poolId);
    $check(!$again['created'] && $again['user_id'] === $account['user_id'], 'Provisioning again reuses the account');

    // Expiry deactivates the external account and removes panel access.
    $pdo->prepare('UPDATE crad_panelist_pool SET access_expires_at = DATE_SUB(CURDATE(), INTERVAL 1 DAY) WHERE id = ?')->execute([$poolId]);
    $check(cradExpireExternalPanelistAccounts($pdo) >= 1, 'Expired external access is deactivated');
    $check($pdo->query('SELECT status FROM sms2_users WHERE id = ' . (int) $account['user_id'])->fetchColumn() === 'inactive', 'Expired account is inactive');
    $check(!cradUserIsApprovedPanelist($pdo, $account['user_id']), 'Expired panelist loses panel access');

    // Internal faculty: linked by user_id, never deactivated by the external expiry.
    $pdo->prepare("INSERT INTO sms2_users (username, email, password_hash, full_name, role_key, status) VALUES (?, ?, 'x', 'Prof Adviser', 'adviser', 'active')")
        ->execute(['zz_test_adv_' . $suffix, 'zz_test_adv_' . $suffix . '@example.edu']);
    $adviserId = (int) $pdo->lastInsertId();
    $check(!cradUserIsApprovedPanelist($pdo, $adviserId), 'Adviser is not a panelist before approval');
    $insertApp->execute(['PA-U-' . $suffix, hash('sha256', 'b' . $suffix), 'Prof Adviser', 'zz_test_adv_' . $suffix . '@example.edu', 'internal', $adviserId]);
    $intAppId = (int) $pdo->lastInsertId();
    cradSyncApprovedPanelistPool($pdo, $intAppId);
    $intPool = $pdo->query('SELECT applicant_type, user_id FROM crad_panelist_pool WHERE application_id = ' . $intAppId)->fetch();
    $check($intPool['applicant_type'] === 'internal' && (int) $intPool['user_id'] === $adviserId, 'Internal applicant pool row links the faculty account');
    $check(cradUserIsApprovedPanelist($pdo, $adviserId), 'Approved adviser can act as panelist');

    // Faculty directory keeps what CRAD verified, and the Faculty API owns rows once synced.
    smsFacultySaveVerifiedProfile($pdo, $adviserId, ['full_name' => 'Prof Adviser', 'email' => 'a@example.edu', 'department' => 'BSBA', 'college' => 'CBA', 'degree_level' => 'Master', 'degree_title' => 'MBA']);
    $profile = smsFacultyProfileForUser($pdo, $adviserId);
    $check($profile['college'] === 'CBA' && $profile['degree_title'] === 'MBA' && $profile['source'] === 'manual', 'Verified profile is saved in the faculty directory');

    $apiRecord = smsFacultyNormalizeApiRecord(['employee_id' => 'EMP-T-' . $suffix, 'full_name' => 'Prof Adviser', 'email' => 'zz_test_adv_' . $suffix . '@example.edu',
        'department' => 'BSBA', 'college' => 'CBA', 'highest_degree' => 'Doctorate', 'degree_title' => 'DBA', 'status' => 'active', 'roles' => ['adviser']])['record'];
    $dry = smsFacultyApplyApiRecord($pdo, $apiRecord, true);
    $check($dry['action'] === 'update' && smsFacultyProfileForUser($pdo, $adviserId)['degree_title'] === 'MBA', 'Dry run changes nothing');
    $applied = smsFacultyApplyApiRecord($pdo, $apiRecord, false);
    $profile = smsFacultyProfileForUser($pdo, $adviserId);
    $check($applied['user_id'] === $adviserId && $profile['employee_id'] === 'EMP-T-' . $suffix && $profile['source'] === 'faculty_api', 'Sync links the existing account by email');
    smsFacultySaveVerifiedProfile($pdo, $adviserId, ['full_name' => 'Changed', 'email' => 'a@example.edu', 'department' => 'X', 'college' => 'X', 'degree_level' => 'Master', 'degree_title' => 'MBA']);
    $check(smsFacultyProfileForUser($pdo, $adviserId)['degree_title'] === 'DBA', 'CRAD edits do not overwrite Faculty API data');

    $new = smsFacultyApplyApiRecord($pdo, smsFacultyNormalizeApiRecord(['employee_id' => 'EMP-N-' . $suffix, 'full_name' => 'New Faculty',
        'email' => 'zz_test_new_' . $suffix . '@example.edu', 'department' => 'BSIT', 'status' => 'active', 'roles' => ['panel']])['record'], false);
    $newUser = $pdo->query('SELECT role_key, must_change_password FROM sms2_users WHERE id = ' . (int) $new['user_id'])->fetch();
    $check($new['action'] === 'create' && $newUser['role_key'] === 'panel' && (int) $newUser['must_change_password'] === 1, 'Sync creates a new faculty account');
    $skip = smsFacultyApplyApiRecord($pdo, smsFacultyNormalizeApiRecord(['employee_id' => 'EMP-S-' . $suffix, 'full_name' => 'No Role',
        'email' => 'zz_test_skip_' . $suffix . '@example.edu', 'roles' => []])['record'], false);
    $check($skip['action'] === 'skip', 'Sync skips a new person without a CRAD role');

    // Legacy panelist: a faculty member approved through the public form before the registry existed.
    $pdo->prepare("INSERT INTO sms2_users (username, email, password_hash, full_name, role_key, status) VALUES (?, ?, 'x', 'Legacy Faculty', 'adviser', 'active')")
        ->execute(['zz_test_leg_' . $suffix, 'zz_test_leg_' . $suffix . '@example.edu']);
    $legacyUserId = (int) $pdo->lastInsertId();
    $insertApp->execute(['PA-L-' . $suffix, hash('sha256', 'c' . $suffix), 'Legacy Faculty', 'zz_test_leg_' . $suffix . '@example.edu', 'external', null]);
    $legacyAppId = (int) $pdo->lastInsertId();
    cradSyncApprovedPanelistPool($pdo, $legacyAppId);
    $legacyPool = $pdo->query('SELECT * FROM crad_panelist_pool WHERE application_id = ' . $legacyAppId)->fetch();
    $check(cradPanelistCategory($legacyPool) === 'unverified', 'Legacy panelist starts unverified');
    $check(cradFacultyAccountIdForEmail($pdo, 'ZZ_TEST_LEG_' . strtoupper($suffix) . '@example.edu') === $legacyUserId, 'Faculty account is found by email');
    $check(cradFacultyAccountIdForEmail($pdo, $extEmail) === 0, 'A panel-only external account is not treated as faculty');
    $check(cradUserIsExternalPanelist($pdo, $account['user_id']) && !cradUserIsExternalPanelist($pdo, $legacyUserId), 'External panel accounts are told apart from faculty');

    $threw = false;
    try {
        cradParsePanelistVerification(['verified_degree_level' => 'Master', 'verified_degree_title' => 'MBA', 'verified_college' => 'OTHER', 'verified_other_college' => 'BSIT', 'credentials_verified' => '1'], true);
    } catch (RuntimeException $e) {
        $threw = true;
    }
    $check($threw, 'A CCS program cannot be entered as the other department');
    $threw = false;
    try {
        cradParsePanelistVerification(['verified_degree_level' => 'Doctorate', 'verified_degree_title' => 'DIT'], false);
    } catch (RuntimeException $e) {
        $threw = true;
    }
    $check($threw, 'Verification needs the proof checkbox');

    $legacyVerified = cradParsePanelistVerification(['verified_degree_level' => 'Master', 'verified_degree_title' => 'MBA',
        'verified_college' => 'OTHER', 'verified_other_college' => 'College of Business Administration', 'credentials_verified' => '1'], true);
    $legacyApplied = cradApplyPanelistVerification($pdo, $legacyAppId, $legacyVerified, true, $legacyUserId, 1);
    $legacyPool = $pdo->query('SELECT * FROM crad_panelist_pool WHERE application_id = ' . $legacyAppId)->fetch();
    $check($legacyApplied['account']['user_id'] === $legacyUserId && !$legacyApplied['account']['created'], 'Legacy faculty keeps their own account');
    $check($legacyPool['applicant_type'] === 'internal' && cradPanelistCategory($legacyPool) === 'other_department', 'Legacy faculty now counts as other department');
    $check($pdo->query('SELECT applicant_type FROM crad_panelist_applications WHERE id = ' . $legacyAppId)->fetchColumn() === 'internal', 'Application type is corrected too');
    $check(cradUserIsApprovedPanelist($pdo, $legacyUserId), 'Legacy faculty can act as panelist after verification');
} finally {
    $pdo->rollBack();
}

echo "OK: {$checks} checks\n";
