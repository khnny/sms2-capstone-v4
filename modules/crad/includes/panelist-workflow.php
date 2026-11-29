<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

function cradEnsurePanelistWorkflowSchema(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS `crad_panelist_applications` (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        application_ref VARCHAR(32) NOT NULL,
        resume_token_hash CHAR(64) NOT NULL,
        applicant_name VARCHAR(180) NOT NULL DEFAULT '',
        applicant_email VARCHAR(190) NOT NULL DEFAULT '',
        status VARCHAR(32) NOT NULL DEFAULT 'Draft',
        application_data LONGTEXT NOT NULL,
        submitted_at DATETIME DEFAULT NULL,
        reviewed_by INT UNSIGNED DEFAULT NULL,
        reviewed_at DATETIME DEFAULT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uniq_panel_application_ref (application_ref),
        UNIQUE KEY uniq_panel_resume_token (resume_token_hash),
        KEY idx_panel_application_status (status),
        KEY idx_panel_application_email (applicant_email)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS `crad_panel_application_documents` (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        application_id INT UNSIGNED NOT NULL,
        document_type VARCHAR(40) NOT NULL,
        original_name VARCHAR(255) NOT NULL,
        mime_type VARCHAR(120) NOT NULL,
        file_size INT UNSIGNED NOT NULL,
        file_data LONGBLOB NOT NULL,
        uploaded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uniq_panel_application_document (application_id, document_type),
        KEY idx_panel_document_application (application_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS `crad_panel_application_history` (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        application_id INT UNSIGNED NOT NULL,
        old_status VARCHAR(32) DEFAULT NULL,
        new_status VARCHAR(32) NOT NULL,
        actor_user_id INT UNSIGNED DEFAULT NULL,
        actor_name VARCHAR(180) NOT NULL DEFAULT 'Applicant',
        note TEXT DEFAULT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_panel_application_history (application_id, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS `crad_panelist_pool` (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        application_id INT UNSIGNED NOT NULL,
        application_ref VARCHAR(32) NOT NULL,
        applicant_name VARCHAR(180) NOT NULL DEFAULT '',
        applicant_email VARCHAR(190) NOT NULL DEFAULT '',
        institution VARCHAR(190) NOT NULL DEFAULT '',
        department VARCHAR(190) NOT NULL DEFAULT '',
        position VARCHAR(190) NOT NULL DEFAULT '',
        primary_specialization VARCHAR(190) NOT NULL DEFAULT '',
        secondary_specialization VARCHAR(190) NOT NULL DEFAULT '',
        research_areas TEXT NOT NULL,
        expertise_keywords TEXT NOT NULL,
        years_research_experience VARCHAR(80) NOT NULL DEFAULT '',
        defense_preferences TEXT NOT NULL,
        available_days VARCHAR(190) NOT NULL DEFAULT '',
        available_time_ranges VARCHAR(190) NOT NULL DEFAULT '',
        preferred_schedule TEXT NOT NULL,
        unavailable_periods TEXT NOT NULL,
        panel_status VARCHAR(32) NOT NULL DEFAULT 'Pending',
        approval_date DATETIME DEFAULT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uniq_panel_pool_application (application_id),
        KEY idx_panel_pool_status (panel_status),
        KEY idx_panel_pool_name (applicant_name)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    require_once ROOT_PATH . '/includes/faculty-directory.php';
    smsFacultyEnsureSchema($pdo);

    // Panelist registry: internal (faculty account) vs external applicants, verified
    // college/degree for the panel composition rule, and the external account's expiry.
    cradAddMissingColumns($pdo, 'crad_panelist_applications', [
        'applicant_type' => "ADD applicant_type VARCHAR(20) NOT NULL DEFAULT 'external'",
        'user_id' => 'ADD user_id INT UNSIGNED DEFAULT NULL, ADD KEY idx_panel_application_user (user_id)',
    ]);
    cradAddMissingColumns($pdo, 'crad_panelist_pool', [
        'applicant_type' => "ADD applicant_type VARCHAR(20) NOT NULL DEFAULT 'external'",
        'user_id' => 'ADD user_id INT UNSIGNED DEFAULT NULL, ADD KEY idx_panel_pool_user (user_id)',
        'college' => "ADD college VARCHAR(120) NOT NULL DEFAULT ''",
        'degree_level' => "ADD degree_level VARCHAR(20) NOT NULL DEFAULT ''",
        'degree_title' => "ADD degree_title VARCHAR(80) NOT NULL DEFAULT ''",
        'credentials_verified_at' => 'ADD credentials_verified_at DATETIME DEFAULT NULL',
        'credentials_verified_by' => 'ADD credentials_verified_by INT UNSIGNED DEFAULT NULL',
        'access_expires_at' => 'ADD access_expires_at DATE DEFAULT NULL',
    ]);
}

/** Adds each column (ALTER fragment keyed by column name) that the table does not have yet. */
function cradAddMissingColumns(PDO $pdo, string $table, array $fragments): void
{
    $columns = $pdo->query('SHOW COLUMNS FROM `' . str_replace('`', '', $table) . '`')->fetchAll(PDO::FETCH_COLUMN, 0) ?: [];
    foreach ($fragments as $column => $fragment) {
        if (!in_array($column, $columns, true)) {
            $pdo->exec('ALTER TABLE `' . str_replace('`', '', $table) . '` ' . $fragment);
        }
    }
}

/** Applicant types: a faculty member applying from their own account, or someone from outside the school. */
function cradPanelistApplicantTypes(): array
{
    return ['internal' => 'Faculty (internal)', 'external' => 'External (outside the school)'];
}

/**
 * Panel composition rule for Bestlink CRAD:
 *   - the chair holds a DIT (faculty or external),
 *   - at least one member is CCS faculty,
 *   - at least one member is faculty from another department of the school.
 * Only CRAD-verified college/degree values count.
 *
 * @param list<array<string,mixed>> $panelists pool rows of the selected panel
 * @return list<string> what is missing (empty when the panel is valid)
 */
function cradPanelCompositionErrors(array $panelists, int $chairPoolId): array
{
    require_once ROOT_PATH . '/includes/faculty-directory.php';
    $errors = [];
    $chair = null;
    $members = [];
    foreach ($panelists as $panelist) {
        if ((int) ($panelist['id'] ?? 0) === $chairPoolId) {
            $chair = $panelist;
        } else {
            $members[] = $panelist;
        }
    }
    if ($chair === null) {
        $errors[] = 'Choose a panel chair.';
    } elseif (!cradPanelistIsVerifiedDit($chair)) {
        $errors[] = 'The chair must hold a CRAD-verified DIT (Doctor in Information Technology). '
            . (string) ($chair['applicant_name'] ?? 'The selected chair') . ' does not.';
    }
    $hasCcs = false;
    $hasOther = false;
    foreach ($members as $member) {
        $category = cradPanelistCategory($member);
        $hasCcs = $hasCcs || $category === 'ccs';
        $hasOther = $hasOther || $category === 'other_department';
    }
    if (!$hasCcs) {
        $errors[] = 'Add at least one member from the CCS department.';
    }
    if (!$hasOther) {
        $errors[] = 'Add at least one member who is faculty from another department of the school.';
    }

    return $errors;
}

function cradPanelistIsVerifiedDit(array $panelist): bool
{
    require_once ROOT_PATH . '/includes/faculty-directory.php';
    return !empty($panelist['credentials_verified_at']) && smsFacultyIsDitTitle((string) ($panelist['degree_title'] ?? ''));
}

/**
 * Where a panelist sits for the composition rule: 'ccs', 'other_department', 'external' or 'unverified'.
 */
function cradPanelistCategory(array $panelist): string
{
    require_once ROOT_PATH . '/includes/faculty-directory.php';
    if (empty($panelist['credentials_verified_at'])) {
        return 'unverified';
    }
    if ((string) ($panelist['applicant_type'] ?? 'external') !== 'internal') {
        return 'external';
    }

    return smsFacultyIsCcs((string) ($panelist['college'] ?? '')) ? 'ccs' : 'other_department';
}

/** Short labels shown next to a panelist in panel configuration. */
function cradPanelistBadges(array $panelist): array
{
    $badges = [];
    $category = cradPanelistCategory($panelist);
    $badges[] = match ($category) {
        'ccs' => ['label' => 'CCS faculty', 'tone' => 'primary'],
        'other_department' => ['label' => 'Other dept: ' . ((string) ($panelist['college'] ?? '') ?: 'faculty'), 'tone' => 'info'],
        'external' => ['label' => 'External', 'tone' => 'secondary'],
        default => ['label' => 'Credentials not verified', 'tone' => 'warning'],
    };
    if (cradPanelistIsVerifiedDit($panelist)) {
        $badges[] = ['label' => 'DIT · can chair', 'tone' => 'success'];
    } elseif (trim((string) ($panelist['degree_title'] ?? '')) !== '') {
        $badges[] = ['label' => (string) $panelist['degree_title'], 'tone' => 'light'];
    }

    return $badges;
}

/** True when the account is an approved panelist in the pool (any role, for example an adviser). */
function cradUserIsApprovedPanelist(PDO $pdo, int $userId): bool
{
    if ($userId <= 0) {
        return false;
    }
    try {
        $stmt = $pdo->prepare(
            "SELECT 1 FROM `crad_panelist_pool` p
               JOIN `crad_panelist_applications` a ON a.id = p.application_id
              WHERE p.user_id = ? AND a.status = 'Approved' AND p.panel_status <> 'Inactive'
                AND (p.access_expires_at IS NULL OR p.access_expires_at >= CURDATE())
              LIMIT 1"
        );
        $stmt->execute([$userId]);
        return $stmt->fetchColumn() !== false;
    } catch (Throwable $e) {
        return false; // schema not installed yet
    }
}

/**
 * Reads what CRAD verified from the review form. Throws RuntimeException with a message for the officer.
 * @return array{college:string, degree_level:string, degree_title:string, access_expires_at:?string}
 */
function cradParsePanelistVerification(array $post, bool $isInternal): array
{
    require_once ROOT_PATH . '/includes/faculty-directory.php';
    if (empty($post['credentials_verified'])) {
        throw new RuntimeException('Confirm that you checked the degree proof.');
    }
    $verified = [
        'degree_level' => smsFacultyNormalizeDegreeLevel((string) ($post['verified_degree_level'] ?? '')),
        'degree_title' => mb_substr(trim((string) ($post['verified_degree_title'] ?? '')), 0, 80),
        'college' => '',
        'access_expires_at' => null,
    ];
    if ($verified['degree_level'] === '' || $verified['degree_title'] === '') {
        throw new RuntimeException('Enter the verified degree level and degree title.');
    }
    if ($isInternal) {
        $collegeChoice = (string) ($post['verified_college'] ?? '');
        $otherCollege = mb_substr(trim((string) ($post['verified_other_college'] ?? '')), 0, 120);
        if ($collegeChoice === 'CCS') {
            $verified['college'] = 'CCS';
        } elseif ($collegeChoice === 'OTHER' && $otherCollege !== '' && !smsFacultyIsCcs($otherCollege)) {
            $verified['college'] = $otherCollege;
        } else {
            throw new RuntimeException('Choose CCS, or enter the name of the other department (not a CCS program).');
        }
    } else {
        $verified['college'] = 'External';
        $expiry = DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($post['access_expires_at'] ?? ''), new DateTimeZone('Asia/Manila'));
        if (!$expiry || $expiry < new DateTimeImmutable('today', new DateTimeZone('Asia/Manila'))) {
            throw new RuntimeException('Set an access end date for the external panelist (today or later).');
        }
        $verified['access_expires_at'] = $expiry->format('Y-m-d');
    }

    return $verified;
}

/**
 * Stores verified credentials on the pool row and gives the panelist an account:
 * a faculty applicant keeps their own account (and the directory gets the verified values),
 * an external applicant gets a panel account. Run inside the caller's transaction.
 * @return array{pool: array<string,mixed>, account: array{user_id:int, created:bool, username:string}}
 */
function cradApplyPanelistVerification(PDO $pdo, int $applicationId, array $verified, bool $isInternal, int $facultyUserId, int $actorId): array
{
    require_once ROOT_PATH . '/includes/faculty-directory.php';
    $pdo->prepare(
        'UPDATE `crad_panelist_pool`
            SET applicant_type = ?, college = ?, degree_level = ?, degree_title = ?, access_expires_at = ?,
                credentials_verified_at = NOW(), credentials_verified_by = ?
          WHERE application_id = ?'
    )->execute([
        $isInternal ? 'internal' : 'external', $verified['college'], $verified['degree_level'], $verified['degree_title'],
        $verified['access_expires_at'], $actorId, $applicationId,
    ]);
    $poolStmt = $pdo->prepare('SELECT * FROM `crad_panelist_pool` WHERE application_id = ? LIMIT 1');
    $poolStmt->execute([$applicationId]);
    $pool = $poolStmt->fetch(PDO::FETCH_ASSOC) ?: null;
    if (!$pool) {
        throw new RuntimeException('The panelist pool record could not be found.');
    }

    if (!$isInternal) {
        return ['pool' => $pool, 'account' => cradProvisionExternalPanelistAccount($pdo, (int) $pool['id'])];
    }

    $userStmt = $pdo->prepare('SELECT id, username FROM `sms2_users` WHERE id = ? LIMIT 1');
    $userStmt->execute([$facultyUserId]);
    $user = $userStmt->fetch(PDO::FETCH_ASSOC);
    if (!$user) {
        throw new RuntimeException('The faculty account of this applicant no longer exists.');
    }
    $pdo->prepare('UPDATE `crad_panelist_pool` SET user_id = ? WHERE id = ?')->execute([(int) $user['id'], (int) $pool['id']]);
    $pdo->prepare("UPDATE `crad_panelist_applications` SET applicant_type = 'internal', user_id = ? WHERE id = ?")
        ->execute([(int) $user['id'], $applicationId]);
    // Keep what CRAD verified in the faculty directory until the Faculty module sync takes over.
    smsFacultySaveVerifiedProfile($pdo, (int) $user['id'], [
        'full_name' => (string) $pool['applicant_name'],
        'email' => (string) $pool['applicant_email'],
        'department' => (string) $pool['department'],
        'college' => $verified['college'],
        'degree_level' => $verified['degree_level'],
        'degree_title' => $verified['degree_title'],
    ]);
    $pool['user_id'] = (int) $user['id'];

    return ['pool' => $pool, 'account' => ['user_id' => (int) $user['id'], 'created' => false, 'username' => (string) $user['username']]];
}

/**
 * The faculty account for an older application that came through the public form: the account with the
 * applicant's email and a faculty role. Returns 0 when there is none.
 */
function cradFacultyAccountIdForEmail(PDO $pdo, string $email): int
{
    require_once ROOT_PATH . '/includes/faculty-directory.php';
    // An account CRAD created for an external panelist has the panel role but is not faculty.
    $stmt = $pdo->prepare(
        "SELECT u.id, u.role_key FROM `sms2_users` u
          WHERE LOWER(u.email) = ?
            AND NOT EXISTS (SELECT 1 FROM `crad_panelist_pool` p WHERE p.user_id = u.id AND p.applicant_type = 'external')
          LIMIT 1"
    );
    $stmt->execute([strtolower(trim($email))]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row && smsFacultyIsFacultyRole((string) $row['role_key']) ? (int) $row['id'] : 0;
}

/** True when the account was created for (or linked to) an external panelist, so it is not faculty. */
function cradUserIsExternalPanelist(PDO $pdo, int $userId): bool
{
    if ($userId <= 0) {
        return false;
    }
    $stmt = $pdo->prepare("SELECT 1 FROM `crad_panelist_pool` WHERE user_id = ? AND applicant_type = 'external' LIMIT 1");
    $stmt->execute([$userId]);

    return $stmt->fetchColumn() !== false;
}

/** Default end of access for an external panelist: the end of the current academic year (May 31). */
function cradDefaultExternalAccessExpiry(?DateTimeImmutable $today = null): string
{
    $today ??= new DateTimeImmutable('today', new DateTimeZone('Asia/Manila'));
    $year = (int) $today->format('Y');
    $end = new DateTimeImmutable($year . '-05-31', new DateTimeZone('Asia/Manila'));

    return ($today > $end ? $end->modify('+1 year') : $end)->format('Y-m-d');
}

/**
 * Gives an approved external panelist a panel account, or links the existing account with the same email.
 * New accounts get a random password and must change it; the panelist sets it through Forgot password.
 * @return array{user_id:int, created:bool, username:string}
 */
function cradProvisionExternalPanelistAccount(PDO $pdo, int $poolId): array
{
    require_once ROOT_PATH . '/includes/faculty-directory.php';
    $stmt = $pdo->prepare('SELECT * FROM `crad_panelist_pool` WHERE id = ? LIMIT 1');
    $stmt->execute([$poolId]);
    $pool = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$pool) {
        throw new RuntimeException('The panelist pool record was not found.');
    }
    $email = strtolower(trim((string) $pool['applicant_email']));
    if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        throw new RuntimeException('The applicant email is not valid, so no account can be created.');
    }

    $existing = $pdo->prepare('SELECT id, username, role_key FROM `sms2_users` WHERE LOWER(email) = ? LIMIT 1');
    $existing->execute([$email]);
    $user = $existing->fetch(PDO::FETCH_ASSOC);
    $created = false;
    if ($user) {
        $userId = (int) $user['id'];
        $username = (string) $user['username'];
        // Reactivate an expired external panel account; never touch other roles.
        if ((string) $user['role_key'] === 'panel') {
            $pdo->prepare("UPDATE `sms2_users` SET status = 'active' WHERE id = ? AND status = 'inactive'")->execute([$userId]);
        }
    } else {
        $username = smsFacultyUniqueUsername($pdo, $email);
        $pdo->prepare(
            "INSERT INTO `sms2_users` (username, email, password_hash, full_name, role_key, status, must_change_password, password_changed_at, notes)
             VALUES (?, ?, ?, ?, 'panel', 'active', 1, NOW(), ?)"
        )->execute([
            $username,
            $email,
            password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT),
            mb_substr((string) $pool['applicant_name'], 0, 150),
            'External panelist (' . (string) $pool['application_ref'] . ')',
        ]);
        $userId = (int) $pdo->lastInsertId();
        $created = true;
    }
    $pdo->prepare('UPDATE `crad_panelist_pool` SET user_id = ? WHERE id = ?')->execute([$userId, $poolId]);

    return ['user_id' => $userId, 'created' => $created, 'username' => $username];
}

/**
 * Deactivates panel accounts of external panelists whose access has expired.
 * Only accounts with the plain 'panel' role created for the pool are touched.
 */
function cradExpireExternalPanelistAccounts(PDO $pdo): int
{
    try {
        $stmt = $pdo->prepare(
            "UPDATE `sms2_users` u
               JOIN `crad_panelist_pool` p ON p.user_id = u.id
                SET u.status = 'inactive'
              WHERE p.applicant_type = 'external' AND u.role_key = 'panel' AND u.status = 'active'
                AND p.access_expires_at IS NOT NULL AND p.access_expires_at < CURDATE()"
        );
        $stmt->execute();
        return $stmt->rowCount();
    } catch (Throwable $e) {
        error_log('External panelist expiry failed: ' . $e->getMessage());
        return 0;
    }
}

/** Emails an approved panelist how to sign in. Failure is reported, not fatal. */
function cradSendPanelistApprovalEmail(array $pool, array $account, bool $isExternal): array
{
    require_once ROOT_PATH . '/includes/mail.php';
    $name = htmlspecialchars((string) $pool['applicant_name'], ENT_QUOTES, 'UTF-8');
    $loginUrl = htmlspecialchars(rtrim((string) BASE_URL, '/') . '/login/login.php', ENT_QUOTES, 'UTF-8');
    $forgotUrl = htmlspecialchars(rtrim((string) BASE_URL, '/') . '/login/forgot-password.php', ENT_QUOTES, 'UTF-8');
    $username = htmlspecialchars((string) $account['username'], ENT_QUOTES, 'UTF-8');
    $expiry = trim((string) ($pool['access_expires_at'] ?? ''));
    $body = '<p>Good day, ' . $name . '.</p>'
        . '<p>The Center for Research and Development (CRAD) approved your application as a research defense panelist.</p>';
    if ($isExternal && !empty($account['created'])) {
        $body .= '<p>An SMS 2 panel account was created for you. Username: <strong>' . $username . '</strong>.</p>'
            . '<p>Set your password first through <a href="' . $forgotUrl . '">Forgot password</a> using this email address, then sign in at <a href="' . $loginUrl . '">' . $loginUrl . '</a>.</p>';
    } else {
        $body .= '<p>Sign in with your existing account (<strong>' . $username . '</strong>) at <a href="' . $loginUrl . '">' . $loginUrl . '</a>. Defenses assigned to you appear under Assigned Defenses.</p>';
    }
    if ($isExternal && $expiry !== '') {
        $body .= '<p>Your panel access is valid until <strong>' . htmlspecialchars($expiry, ENT_QUOTES, 'UTF-8') . '</strong>. You only see the defenses assigned to you.</p>';
    }

    return smsSendMail((string) $pool['applicant_email'], 'CRAD panelist application approved', smsMailWrapHtml('Panelist application approved', $body));
}

function cradPanelApplicationHistory(
    PDO $pdo,
    int $applicationId,
    ?string $oldStatus,
    string $newStatus,
    ?int $actorUserId,
    string $actorName,
    string $note = ''
): void {
    $stmt = $pdo->prepare(
        'INSERT INTO `crad_panel_application_history`
            (application_id, old_status, new_status, actor_user_id, actor_name, note)
         VALUES (?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([$applicationId, $oldStatus, $newStatus, $actorUserId, $actorName, $note]);
}

function cradPanelistPoolStatuses(): array
{
    return ['Pending', 'Eligible', 'Available', 'Assigned', 'Inactive'];
}

function cradEnsurePanelistAssignmentSchema(PDO $pdo): void
{
    $assignmentTable = sms2_quote_table(crad_table('panel_pool_assignments'));
    $pdo->exec("CREATE TABLE IF NOT EXISTS {$assignmentTable} (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        pool_id INT UNSIGNED NOT NULL,
        research_group_id INT UNSIGNED NOT NULL,
        defense_type VARCHAR(60) NOT NULL,
        panel_role VARCHAR(20) NOT NULL DEFAULT 'Member',
        assignment_status VARCHAR(32) NOT NULL DEFAULT 'Assigned',
        assigned_by INT UNSIGNED DEFAULT NULL,
        assigned_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uniq_pool_group_defense (pool_id, research_group_id, defense_type),
        KEY idx_pool_assignment_group (research_group_id, defense_type),
        KEY idx_pool_assignment_status (assignment_status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS `crad_research_defense_schedules` (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        research_group_id INT UNSIGNED DEFAULT NULL,
        proposal_id INT UNSIGNED DEFAULT NULL,
        proposal_number VARCHAR(30) DEFAULT NULL,
        group_number VARCHAR(40) NOT NULL DEFAULT '',
        research_group VARCHAR(120) NOT NULL DEFAULT '',
        research_title VARCHAR(255) NOT NULL DEFAULT '',
        adviser_name VARCHAR(160) DEFAULT NULL,
        panel_members TEXT DEFAULT NULL,
        panel_chair VARCHAR(160) DEFAULT NULL,
        defense_type VARCHAR(60) NOT NULL DEFAULT 'Proposal Defense',
        venue VARCHAR(120) DEFAULT NULL,
        defense_datetime DATETIME DEFAULT NULL,
        defense_end_datetime DATETIME DEFAULT NULL,
        status VARCHAR(40) NOT NULL DEFAULT 'Ready for Scheduling',
        recorded_by INT UNSIGNED DEFAULT NULL,
        recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        KEY idx_rds_proposal_id (proposal_id),
        KEY idx_rds_proposal_number (proposal_number),
        KEY idx_rds_status (status),
        KEY idx_rds_group_stage (research_group_id, defense_type)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $columns = $pdo->query("SHOW COLUMNS FROM `crad_research_defense_schedules`")->fetchAll(PDO::FETCH_COLUMN, 0);
    $addColumns = [
        'research_group_id' => "ALTER TABLE `crad_research_defense_schedules` ADD research_group_id INT UNSIGNED DEFAULT NULL",
        'proposal_id' => "ALTER TABLE `crad_research_defense_schedules` ADD proposal_id INT UNSIGNED DEFAULT NULL",
        'proposal_number' => "ALTER TABLE `crad_research_defense_schedules` ADD proposal_number VARCHAR(30) DEFAULT NULL",
        'research_group' => "ALTER TABLE `crad_research_defense_schedules` ADD research_group VARCHAR(120) NOT NULL DEFAULT ''",
        'research_title' => "ALTER TABLE `crad_research_defense_schedules` ADD research_title VARCHAR(255) NOT NULL DEFAULT ''",
        'adviser_name' => "ALTER TABLE `crad_research_defense_schedules` ADD adviser_name VARCHAR(160) DEFAULT NULL",
        'panel_members' => "ALTER TABLE `crad_research_defense_schedules` ADD panel_members TEXT DEFAULT NULL",
        'panel_chair' => "ALTER TABLE `crad_research_defense_schedules` ADD panel_chair VARCHAR(160) DEFAULT NULL",
        'defense_type' => "ALTER TABLE `crad_research_defense_schedules` ADD defense_type VARCHAR(60) NOT NULL DEFAULT 'Proposal Defense'",
        'venue' => "ALTER TABLE `crad_research_defense_schedules` ADD venue VARCHAR(120) DEFAULT NULL",
        'defense_datetime' => "ALTER TABLE `crad_research_defense_schedules` ADD defense_datetime DATETIME DEFAULT NULL",
        'defense_end_datetime' => "ALTER TABLE `crad_research_defense_schedules` ADD defense_end_datetime DATETIME DEFAULT NULL",
        'status' => "ALTER TABLE `crad_research_defense_schedules` ADD status VARCHAR(40) NOT NULL DEFAULT 'Ready for Scheduling'",
        'recorded_by' => "ALTER TABLE `crad_research_defense_schedules` ADD recorded_by INT UNSIGNED DEFAULT NULL",
        'recorded_at' => "ALTER TABLE `crad_research_defense_schedules` ADD recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP",
        'updated_at' => "ALTER TABLE `crad_research_defense_schedules` ADD updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP",
    ];
    foreach ($addColumns as $column => $sql) {
        if (!in_array($column, $columns, true)) {
            $pdo->exec($sql);
        }
    }

    $legacyUnique = $pdo->query(
        "SHOW INDEX FROM `crad_research_defense_schedules`
         WHERE Key_name = 'uniq_rds_group_number' AND Non_unique = 0"
    )->fetch();
    if ($legacyUnique) {
        $pdo->exec('ALTER TABLE `crad_research_defense_schedules` DROP INDEX uniq_rds_group_number');
    }
}

function cradPanelAvailabilityConflicts(array $panelist, DateTimeImmutable $start, DateTimeImmutable $end): array
{
    $conflicts = [];
    $days = trim((string) ($panelist['available_days'] ?? ''));
    $dayNumber = (int) $start->format('N');
    $dayAliases = [
        1 => ['monday', 'mon'],
        2 => ['tuesday', 'tue', 'tues'],
        3 => ['wednesday', 'wed'],
        4 => ['thursday', 'thu', 'thur', 'thurs'],
        5 => ['friday', 'fri'],
        6 => ['saturday', 'sat'],
        7 => ['sunday', 'sun'],
    ];
    $availableDayNumbers = [];
    if (preg_match('/\bweekdays?\b/i', $days) === 1) {
        $availableDayNumbers = [1, 2, 3, 4, 5];
    } elseif (preg_match('/\bweekends?\b/i', $days) === 1) {
        $availableDayNumbers = [6, 7];
    } else {
        foreach ($dayAliases as $number => $aliases) {
            foreach ($aliases as $alias) {
                if (preg_match('/\b' . $alias . '\b/i', $days) === 1) {
                    $availableDayNumbers[] = $number;
                    break;
                }
            }
        }
        if (preg_match('/\b(mon(?:day)?|tue(?:sday)?|wed(?:nesday)?|thu(?:rsday)?|fri(?:day)?)\s*(?:-|to|–)\s*(mon(?:day)?|tue(?:sday)?|wed(?:nesday)?|thu(?:rsday)?|fri(?:day)?)\b/i', $days, $range) === 1) {
            $rangeStart = array_search(strtolower($range[1]), ['monday', 'tuesday', 'wednesday', 'thursday', 'friday'], true);
            $rangeEnd = array_search(strtolower($range[2]), ['monday', 'tuesday', 'wednesday', 'thursday', 'friday'], true);
            if ($rangeStart === false) {
                $rangeStart = array_search(substr(strtolower($range[1]), 0, 3), ['mon', 'tue', 'wed', 'thu', 'fri'], true);
            }
            if ($rangeEnd === false) {
                $rangeEnd = array_search(substr(strtolower($range[2]), 0, 3), ['mon', 'tue', 'wed', 'thu', 'fri'], true);
            }
            if ($rangeStart !== false && $rangeEnd !== false && $rangeStart <= $rangeEnd) {
                $availableDayNumbers = range($rangeStart + 1, $rangeEnd + 1);
            }
        }
    }
    if ($days !== '' && $availableDayNumbers !== [] && !in_array($dayNumber, $availableDayNumbers, true)) {
        $conflicts[] = $panelist['applicant_name'] . ' is not available on ' . $start->format('l') . '.';
    }

    $unavailable = trim((string) ($panelist['unavailable_periods'] ?? ''));
    if ($unavailable !== '' && (
        stripos($unavailable, $start->format('Y-m-d')) !== false
        || preg_match('/\b' . preg_quote($start->format('F j'), '/') . '\b/i', $unavailable) === 1
    )) {
        $conflicts[] = $panelist['applicant_name'] . ' marked this date as unavailable.';
    }

    $timeRanges = trim((string) ($panelist['available_time_ranges'] ?? ''));
    if ($timeRanges !== '') {
        preg_match_all(
            '/(\d{1,2}(?::\d{2})?\s*(?:am|pm)?)\s*(?:-|to|–)\s*(\d{1,2}(?::\d{2})?\s*(?:am|pm)?)/i',
            $timeRanges,
            $matches,
            PREG_SET_ORDER
        );
        if ($matches === []) {
            $conflicts[] = $panelist['applicant_name'] . "'s availability time format could not be checked; use a range such as 9:00 AM-5:00 PM.";
        } else {
            $isCovered = false;
            foreach ($matches as $match) {
                $rangeStart = strtotime($start->format('Y-m-d') . ' ' . $match[1]);
                $rangeEnd = strtotime($start->format('Y-m-d') . ' ' . $match[2]);
                if ($rangeStart !== false && $rangeEnd !== false
                    && $start->getTimestamp() >= $rangeStart && $end->getTimestamp() <= $rangeEnd) {
                    $isCovered = true;
                    break;
                }
            }
            if (!$isCovered) {
                $conflicts[] = $panelist['applicant_name'] . ' is outside the available time range they provided.';
            }
        }
    }

    return $conflicts;
}

function cradPanelistQualifiedForDefenseType(array $panelist, string $defenseType): bool
{
    $preferences = trim((string) ($panelist['defense_preferences'] ?? ''));
    if ($preferences === '') {
        return true;
    }

    $decoded = json_decode($preferences, true);
    if (is_array($decoded)) {
        $preferences = implode(', ', array_map('strval', $decoded));
    }

    return stripos($preferences, $defenseType) !== false;
}

function cradSyncApprovedPanelistPool(PDO $pdo, int $applicationId): void
{
    $stmt = $pdo->prepare('SELECT * FROM `crad_panelist_applications` WHERE id = ? LIMIT 1');
    $stmt->execute([$applicationId]);
    $application = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$application) {
        return;
    }

    $data = json_decode((string) $application['application_data'], true) ?: [];
    $applicantName = trim((string) ($application['applicant_name'] ?: ($data['applicant_name'] ?? '')));
    $email = trim((string) ($application['applicant_email'] ?: ($data['applicant_email'] ?? '')));

    if ((string) $application['status'] !== 'Approved') {
        $stmt = $pdo->prepare(
            'UPDATE `crad_panelist_pool`
             SET panel_status = CASE WHEN panel_status = "Assigned" THEN "Assigned" ELSE "Inactive" END,
                 updated_at = CURRENT_TIMESTAMP
             WHERE application_id = ?'
        );
        $stmt->execute([$applicationId]);
        return;
    }

    $panelStatus = 'Eligible';
    $poolData = [
        'application_id' => $applicationId,
        'application_ref' => (string) $application['application_ref'],
        'applicant_name' => $applicantName,
        'applicant_email' => $email,
        'institution' => (string) ($data['institution'] ?? ''),
        'department' => (string) ($data['college_department'] ?? ''),
        'position' => (string) ($data['position'] ?? ''),
        'primary_specialization' => (string) ($data['primary_specialization'] ?? ''),
        'secondary_specialization' => (string) ($data['secondary_specialization'] ?? ''),
        'research_areas' => (string) ($data['research_areas'] ?? ''),
        'expertise_keywords' => (string) ($data['expertise_keywords'] ?? ''),
        'years_research_experience' => (string) ($data['years_research_experience'] ?? ''),
        'defense_preferences' => (string) ($data['defense_preferences'] ?? ''),
        'available_days' => (string) ($data['available_days'] ?? ''),
        'available_time_ranges' => (string) ($data['available_time_ranges'] ?? ''),
        'preferred_schedule' => (string) ($data['preferred_schedule'] ?? ''),
        'unavailable_periods' => (string) ($data['unavailable_periods'] ?? ''),
        'panel_status' => $panelStatus,
        'approval_date' => null,
        'applicant_type' => (string) ($application['applicant_type'] ?? 'external') === 'internal' ? 'internal' : 'external',
        'user_id' => (int) ($application['user_id'] ?? 0) > 0 ? (int) $application['user_id'] : null,
    ];

    $check = $pdo->prepare('SELECT id FROM `crad_panelist_pool` WHERE application_id = ? LIMIT 1');
    $check->execute([$applicationId]);
    if ($check->fetchColumn() !== false) {
        $stmt = $pdo->prepare(
            'UPDATE `crad_panelist_pool`
             SET application_ref = ?, applicant_name = ?, applicant_email = ?, institution = ?, department = ?,
                 position = ?, primary_specialization = ?, secondary_specialization = ?, research_areas = ?,
                 expertise_keywords = ?, years_research_experience = ?, defense_preferences = ?,
                 available_days = ?, available_time_ranges = ?, preferred_schedule = ?, unavailable_periods = ?,
                 panel_status = ?, applicant_type = ?, user_id = COALESCE(?, user_id),
                 approval_date = COALESCE(approval_date, NOW()), updated_at = CURRENT_TIMESTAMP
             WHERE application_id = ?'
        );
        $stmt->execute([
            $poolData['application_ref'],
            $poolData['applicant_name'],
            $poolData['applicant_email'],
            $poolData['institution'],
            $poolData['department'],
            $poolData['position'],
            $poolData['primary_specialization'],
            $poolData['secondary_specialization'],
            $poolData['research_areas'],
            $poolData['expertise_keywords'],
            $poolData['years_research_experience'],
            $poolData['defense_preferences'],
            $poolData['available_days'],
            $poolData['available_time_ranges'],
            $poolData['preferred_schedule'],
            $poolData['unavailable_periods'],
            $poolData['panel_status'],
            $poolData['applicant_type'],
            $poolData['user_id'],
            $applicationId,
        ]);
        return;
    }

    $stmt = $pdo->prepare(
        'INSERT INTO `crad_panelist_pool`
            (application_id, application_ref, applicant_name, applicant_email, institution, department, position,
             primary_specialization, secondary_specialization, research_areas, expertise_keywords,
             years_research_experience, defense_preferences, available_days, available_time_ranges,
             preferred_schedule, unavailable_periods, panel_status, approval_date, applicant_type, user_id)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, COALESCE(?, NOW()), ?, ?)'
    );
    $stmt->execute([
        $poolData['application_id'],
        $poolData['application_ref'],
        $poolData['applicant_name'],
        $poolData['applicant_email'],
        $poolData['institution'],
        $poolData['department'],
        $poolData['position'],
        $poolData['primary_specialization'],
        $poolData['secondary_specialization'],
        $poolData['research_areas'],
        $poolData['expertise_keywords'],
        $poolData['years_research_experience'],
        $poolData['defense_preferences'],
        $poolData['available_days'],
        $poolData['available_time_ranges'],
        $poolData['preferred_schedule'],
        $poolData['unavailable_periods'],
        $poolData['panel_status'],
        $poolData['approval_date'],
        $poolData['applicant_type'],
        $poolData['user_id'],
    ]);
}

/** Setting-key suffix for a defense type, for example "Proposal Defense" -> "proposal_defense". */
function cradPanelSizeSlug(string $defenseType): string
{
    return trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower($defenseType)), '_');
}

/**
 * Allowed number of panelists for a defense type (P1.2: configure number of panelists).
 * Defaults to 2 to 5 members. Exactly one chair is always required, separately from these limits.
 * @return array{min: int, max: int}
 */
function cradPanelSizeLimits(string $defenseType): array
{
    $slug = cradPanelSizeSlug($defenseType);
    $min = (int) smsSetting('crad_panel_min_' . $slug, '2');
    $max = (int) smsSetting('crad_panel_max_' . $slug, '5');
    $min = max(2, min(7, $min));
    $max = max($min, min(7, $max));

    return ['min' => $min, 'max' => $max];
}

/** @return array{ok: bool, error?: string} */
function cradSavePanelSizeLimits(string $defenseType, int $min, int $max): array
{
    if ($min < 2 || $max > 7 || $max < $min) {
        return ['ok' => false, 'error' => 'Panel size must be between 2 and 7 members, and the maximum cannot be below the minimum.'];
    }
    $slug = cradPanelSizeSlug($defenseType);
    smsSetSetting('crad_panel_min_' . $slug, (string) $min);
    smsSetSetting('crad_panel_max_' . $slug, (string) $max);

    return ['ok' => true];
}
