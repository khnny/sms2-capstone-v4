<?php
/**
 * SMS 2 - Faculty directory (hook for the future Faculty module integration).
 *
 * Today the Faculty module has no API yet. CRAD still needs to know, for each faculty
 * account, its department/college and highest degree (for example to check that a panel
 * chair holds a DIT, or that a member is from CCS). This file is the single place that
 * answers those questions.
 *
 * Data lives in `sms2_faculty_links`, one row per faculty account:
 *   - filled today by CRAD (panelist approval) or by hand (source = 'manual'),
 *   - filled later by tools/sync-faculty.php from the Faculty API (source = 'faculty_api').
 * When the Faculty API arrives, only the sync tool changes; callers keep using
 * smsFacultyProfileForUser() and the helpers below.
 *
 * Contract: docs/INTEGRATION-API.md section 7.
 */
declare(strict_types=1);

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; } // include-only file

/** Account roles treated as faculty (they may apply as panelists from their own account). */
const SMS_FACULTY_ROLE_KEYS = [
    'adviser', 'panel', 'grammarian', 'research_coordinator', 'research_director',
    'department_chair', 'department_head', 'hr',
];

/** CRAD roles the Faculty sync may write. Admin roles are never touched by the sync. */
const SMS_FACULTY_SYNC_ROLE_KEYS = ['adviser', 'panel', 'grammarian', 'research_coordinator', 'research_director'];

/** Degree levels, lowest to highest. */
const SMS_FACULTY_DEGREE_LEVELS = ['Bachelor', 'Master', 'Doctorate'];

/**
 * Creates the directory table once per connection. Call it before starting a transaction:
 * CREATE TABLE commits implicitly in MySQL, so it is skipped while a transaction is open.
 */
function smsFacultyEnsureSchema(PDO $pdo): void
{
    static $done = [];
    $key = spl_object_id($pdo);
    if (isset($done[$key]) || $pdo->inTransaction()) {
        return;
    }
    $done[$key] = true;
    $pdo->exec("CREATE TABLE IF NOT EXISTS `sms2_faculty_links` (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        user_id INT UNSIGNED DEFAULT NULL,
        employee_id VARCHAR(40) DEFAULT NULL,
        full_name VARCHAR(160) NOT NULL DEFAULT '',
        email VARCHAR(190) NOT NULL DEFAULT '',
        department VARCHAR(120) NOT NULL DEFAULT '',
        college VARCHAR(120) NOT NULL DEFAULT '',
        degree_level VARCHAR(20) NOT NULL DEFAULT '',
        degree_title VARCHAR(80) NOT NULL DEFAULT '',
        status VARCHAR(20) NOT NULL DEFAULT 'active',
        source VARCHAR(20) NOT NULL DEFAULT 'manual',
        synced_at DATETIME DEFAULT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uniq_faculty_user (user_id),
        UNIQUE KEY uniq_faculty_employee (employee_id),
        KEY idx_faculty_email (email),
        KEY idx_faculty_college (college)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function smsFacultyIsFacultyRole(?string $roleKey): bool
{
    return in_array(strtolower(trim((string) $roleKey)), SMS_FACULTY_ROLE_KEYS, true);
}

/**
 * Codes and names that mean "College of Computer Studies". Programs under CCS count too,
 * because the Faculty API sends a department such as "BSIT".
 * Override with the setting `crad_ccs_aliases` (comma separated).
 * @return list<string>
 */
function smsFacultyCcsAliases(): array
{
    $default = 'CCS,College of Computer Studies,BSIT,BSCS,BSIS,ACT,BSEMC';
    $raw = function_exists('smsSetting') ? smsSetting('crad_ccs_aliases', $default) : $default;
    $aliases = array_values(array_filter(array_map(
        static fn(string $v): string => strtolower(trim($v)),
        explode(',', $raw !== '' ? $raw : $default)
    ), static fn(string $v): bool => $v !== ''));

    return $aliases !== [] ? $aliases : ['ccs'];
}

/** True when a college or department value belongs to CCS. */
function smsFacultyIsCcs(?string $collegeOrDepartment): bool
{
    $value = strtolower(trim((string) $collegeOrDepartment));
    if ($value === '') {
        return false;
    }

    return in_array($value, smsFacultyCcsAliases(), true);
}

/** Normalizes a degree level to one of SMS_FACULTY_DEGREE_LEVELS, or '' when unknown. */
function smsFacultyNormalizeDegreeLevel(?string $level): string
{
    $value = strtolower(trim((string) $level));
    return match (true) {
        $value === '' => '',
        str_starts_with($value, 'doct'), in_array($value, ['phd', 'dit', 'edd', 'dba'], true) => 'Doctorate',
        str_starts_with($value, 'mast'), in_array($value, ['ms', 'ma', 'mit', 'msit', 'mscs'], true) => 'Master',
        str_starts_with($value, 'bach'), in_array($value, ['bs', 'ba'], true) => 'Bachelor',
        default => '',
    };
}

/**
 * True when the degree title is a Doctor in/of Information Technology (DIT).
 * Accepts "DIT", "D.I.T.", "Doctor in Information Technology", "Doctor of Information Technology".
 */
function smsFacultyIsDitTitle(?string $degreeTitle): bool
{
    $value = strtolower(trim((string) $degreeTitle));
    if ($value === '') {
        return false;
    }
    $compact = preg_replace('/[^a-z]/', '', $value) ?? '';
    if ($compact === 'dit') {
        return true;
    }

    return preg_match('/doctor\s+(in|of)\s+information\s+technology/', $value) === 1;
}

/** Display name with the degree, for example "Dr. Juan Dela Cruz, DIT". */
function smsFacultyDisplayName(string $fullName, string $degreeTitle = ''): string
{
    $fullName = trim($fullName);
    $degreeTitle = trim($degreeTitle);
    if ($degreeTitle === '' || stripos($fullName, $degreeTitle) !== false) {
        return $fullName;
    }

    return $fullName . ', ' . $degreeTitle;
}

/**
 * The faculty profile for an account: the account itself plus its directory row (if any).
 * @return array{user_id:int, full_name:string, email:string, role_key:string, employee_id:string,
 *               department:string, college:string, degree_level:string, degree_title:string, source:string}|null
 */
function smsFacultyProfileForUser(PDO $pdo, int $userId): ?array
{
    if ($userId <= 0) {
        return null;
    }
    smsFacultyEnsureSchema($pdo);
    $stmt = $pdo->prepare(
        'SELECT u.id, u.full_name, u.email, u.role_key,
                f.employee_id, f.department, f.college, f.degree_level, f.degree_title, f.source
           FROM `sms2_users` u
           LEFT JOIN `sms2_faculty_links` f ON f.user_id = u.id
          WHERE u.id = ? LIMIT 1'
    );
    $stmt->execute([$userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return null;
    }

    return [
        'user_id' => (int) $row['id'],
        'full_name' => (string) $row['full_name'],
        'email' => (string) $row['email'],
        'role_key' => (string) $row['role_key'],
        'employee_id' => (string) ($row['employee_id'] ?? ''),
        'department' => (string) ($row['department'] ?? ''),
        'college' => (string) ($row['college'] ?? ''),
        'degree_level' => (string) ($row['degree_level'] ?? ''),
        'degree_title' => (string) ($row['degree_title'] ?? ''),
        'source' => (string) ($row['source'] ?? ''),
    ];
}

/**
 * Saves what CRAD verified about a faculty account (college, degree) into the directory.
 * Never overwrites a row the Faculty API owns: the API is the source of truth once it exists.
 */
function smsFacultySaveVerifiedProfile(PDO $pdo, int $userId, array $profile): void
{
    if ($userId <= 0) {
        return;
    }
    smsFacultyEnsureSchema($pdo);
    $stmt = $pdo->prepare(
        "INSERT INTO `sms2_faculty_links`
            (user_id, full_name, email, department, college, degree_level, degree_title, source)
         VALUES (?, ?, ?, ?, ?, ?, ?, 'manual')
         ON DUPLICATE KEY UPDATE
            full_name = IF(source = 'faculty_api', full_name, VALUES(full_name)),
            email = IF(source = 'faculty_api', email, VALUES(email)),
            department = IF(source = 'faculty_api', department, VALUES(department)),
            college = IF(source = 'faculty_api', college, VALUES(college)),
            degree_level = IF(source = 'faculty_api' AND degree_level <> '', degree_level, VALUES(degree_level)),
            degree_title = IF(source = 'faculty_api' AND degree_title <> '', degree_title, VALUES(degree_title))"
    );
    $stmt->execute([
        $userId,
        mb_substr((string) ($profile['full_name'] ?? ''), 0, 160),
        mb_substr((string) ($profile['email'] ?? ''), 0, 190),
        mb_substr((string) ($profile['department'] ?? ''), 0, 120),
        mb_substr((string) ($profile['college'] ?? ''), 0, 120),
        smsFacultyNormalizeDegreeLevel((string) ($profile['degree_level'] ?? '')),
        mb_substr((string) ($profile['degree_title'] ?? ''), 0, 80),
    ]);
}

/**
 * Validates and normalizes one record from the Faculty API (or the fixture).
 * @return array{ok:bool, error?:string, record?:array<string,mixed>}
 */
function smsFacultyNormalizeApiRecord(mixed $raw): array
{
    if (!is_array($raw)) {
        return ['ok' => false, 'error' => 'Record is not an object.'];
    }
    $employeeId = trim((string) ($raw['employee_id'] ?? ''));
    $email = strtolower(trim((string) ($raw['email'] ?? '')));
    $name = trim((string) ($raw['full_name'] ?? ''));
    if ($employeeId === '' || mb_strlen($employeeId) > 40) {
        return ['ok' => false, 'error' => 'Missing or too long employee_id.'];
    }
    if ($name === '' || $email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        return ['ok' => false, 'error' => 'Missing name or invalid email for ' . $employeeId . '.'];
    }
    $roles = array_values(array_filter(
        array_map(static fn($r): string => strtolower(trim((string) $r)), is_array($raw['roles'] ?? null) ? $raw['roles'] : []),
        static fn(string $r): bool => in_array($r, SMS_FACULTY_SYNC_ROLE_KEYS, true)
    ));
    $department = trim((string) ($raw['department'] ?? ''));
    $college = trim((string) ($raw['college'] ?? ''));
    if ($college === '' && smsFacultyIsCcs($department)) {
        $college = 'CCS';
    }

    return ['ok' => true, 'record' => [
        'employee_id' => $employeeId,
        'full_name' => mb_substr($name, 0, 160),
        'email' => mb_substr($email, 0, 190),
        'department' => mb_substr($department, 0, 120),
        'college' => mb_substr($college, 0, 120),
        'degree_level' => smsFacultyNormalizeDegreeLevel((string) ($raw['highest_degree'] ?? $raw['degree_level'] ?? '')),
        'degree_title' => mb_substr(trim((string) ($raw['degree_title'] ?? '')), 0, 80),
        'status' => strtolower(trim((string) ($raw['status'] ?? 'active'))) === 'inactive' ? 'inactive' : 'active',
        'roles' => $roles,
    ]];
}

/**
 * Applies one normalized Faculty API record (docs/INTEGRATION-API.md section 7):
 * links by employee_id, else by email; creates an account only for a new person with a CRAD role.
 * @return array{action:string, user_id:int, message:string}
 */
function smsFacultyApplyApiRecord(PDO $pdo, array $record, bool $dryRun): array
{
    smsFacultyEnsureSchema($pdo);
    $find = $pdo->prepare('SELECT user_id FROM `sms2_faculty_links` WHERE employee_id = ? LIMIT 1');
    $find->execute([$record['employee_id']]);
    $userId = (int) ($find->fetchColumn() ?: 0);
    if ($userId === 0) {
        $byEmail = $pdo->prepare('SELECT id FROM `sms2_users` WHERE LOWER(email) = ? LIMIT 1');
        $byEmail->execute([$record['email']]);
        $userId = (int) ($byEmail->fetchColumn() ?: 0);
    }

    $action = $userId > 0 ? 'update' : ($record['roles'] !== [] ? 'create' : 'skip');
    if ($action === 'skip') {
        return ['action' => 'skip', 'user_id' => 0, 'message' => $record['employee_id'] . ': no CRAD role and no account, skipped.'];
    }
    if ($dryRun) {
        return ['action' => $action, 'user_id' => $userId, 'message' => $record['employee_id'] . ': would ' . $action . '.'];
    }

    if ($action === 'create') {
        $username = smsFacultyUniqueUsername($pdo, $record['email']);
        $pdo->prepare(
            "INSERT INTO `sms2_users` (username, email, password_hash, full_name, role_key, status, must_change_password, password_changed_at, notes)
             VALUES (?, ?, ?, ?, ?, ?, 1, NOW(), 'Created by Faculty sync')"
        )->execute([
            $username,
            $record['email'],
            password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT),
            $record['full_name'],
            $record['roles'][0],
            $record['status'],
        ]);
        $userId = (int) $pdo->lastInsertId();
    } else {
        $current = $pdo->prepare('SELECT role_key FROM `sms2_users` WHERE id = ? LIMIT 1');
        $current->execute([$userId]);
        $currentRole = (string) ($current->fetchColumn() ?: '');
        // Only CRAD faculty roles are written; an admin role is never changed by the sync.
        $newRole = in_array($currentRole, SMS_FACULTY_SYNC_ROLE_KEYS, true) && $record['roles'] !== [] && !in_array($currentRole, $record['roles'], true)
            ? $record['roles'][0]
            : $currentRole;
        $pdo->prepare('UPDATE `sms2_users` SET full_name = ?, email = ?, role_key = ?, status = IF(? = \'inactive\', \'inactive\', status) WHERE id = ?')
            ->execute([$record['full_name'], $record['email'], $newRole, $record['status'], $userId]);
    }

    $pdo->prepare(
        "INSERT INTO `sms2_faculty_links`
            (user_id, employee_id, full_name, email, department, college, degree_level, degree_title, status, source, synced_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'faculty_api', NOW())
         ON DUPLICATE KEY UPDATE employee_id = VALUES(employee_id), full_name = VALUES(full_name), email = VALUES(email),
            department = VALUES(department), college = VALUES(college),
            degree_level = IF(VALUES(degree_level) <> '', VALUES(degree_level), degree_level),
            degree_title = IF(VALUES(degree_title) <> '', VALUES(degree_title), degree_title),
            status = VALUES(status), source = 'faculty_api', synced_at = NOW()"
    )->execute([
        $userId, $record['employee_id'], $record['full_name'], $record['email'], $record['department'],
        $record['college'], $record['degree_level'], $record['degree_title'], $record['status'],
    ]);

    return ['action' => $action, 'user_id' => $userId, 'message' => $record['employee_id'] . ': ' . $action . 'd.'];
}

/** A username not yet taken, based on the email's local part. */
function smsFacultyUniqueUsername(PDO $pdo, string $email): string
{
    $base = strtolower((string) preg_replace('/[^a-z0-9._-]/i', '', explode('@', $email, 2)[0]));
    $base = $base !== '' ? mb_substr($base, 0, 60) : 'faculty';
    $check = $pdo->prepare('SELECT 1 FROM `sms2_users` WHERE username = ? LIMIT 1');
    $candidate = $base;
    for ($i = 2; $i < 1000; $i++) {
        $check->execute([$candidate]);
        if ($check->fetchColumn() === false) {
            return $candidate;
        }
        $candidate = $base . $i;
    }

    return $base . bin2hex(random_bytes(3));
}
