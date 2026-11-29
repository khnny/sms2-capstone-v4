<?php
/**
 * Defense Application (To-Do P1.1): a research group asks CRAD for a defense.
 *
 * Flow: Draft -> Submitted -> Under Review -> Approved -> Scheduled -> Completed.
 * A Rejected application is edited and resubmitted by the student (Rejected -> Submitted).
 *
 * Gates:
 *   - The group must be ready for the defense it applies for (checked on submit and again on approval):
 *       Proposal Defense: Chapters 1-3 approved (or Research 1 clearance done), same rule as the pre-oral queue;
 *       Final Defense: the adviser recommended the group for final defense.
 *   - "Scheduled" is not set by hand: it is set when CRAD confirms the defense schedule in Panel
 *     Configuration (cradPanelAppMarkScheduled), and the application keeps the schedule id.
 *   - "Completed" is only allowed after the scheduled defense has ended.
 *
 * Every status change writes a history row. Documents are stored under storage/uploads/panel_applications;
 * a replaced document is kept as an older version, never deleted.
 */

const CRAD_PANEL_APP_TABLE = 'crad_defense_panel_requests';
const CRAD_PANEL_APP_HISTORY_TABLE = 'crad_defense_panel_request_history';
const CRAD_PANEL_APP_DOC_TABLE = 'crad_defense_panel_request_documents';
const CRAD_PANEL_APP_MAX_BYTES = 10485760;
const CRAD_PANEL_APP_MAX_MEMBERS = 10;

/** Allowed next statuses. The student moves Draft/Rejected to Submitted; CRAD moves the rest. */
const CRAD_PANEL_APP_TRANSITIONS = [
    'Draft' => ['Submitted'],
    'Rejected' => ['Submitted'],
    'Submitted' => ['Under Review'],
    'Under Review' => ['Approved', 'Rejected'],
    'Approved' => ['Scheduled'],
    'Scheduled' => ['Completed'],
];

/** Statuses CRAD may set by hand. "Scheduled" comes from confirming the schedule. */
const CRAD_PANEL_APP_MANUAL_STATUSES = ['Under Review', 'Approved', 'Rejected', 'Completed'];

/** Defense types a group can apply for (values match crad_research_defense_schedules.defense_type). */
function cradPanelAppDefenseTypes(): array
{
    return [
        'Proposal Defense' => 'Pre-oral / Proposal Defense (Chapters 1-3)',
        'Final Defense' => 'Final Defense',
    ];
}

function cradPanelAppDocTypes(): array
{
    return [
        'manuscript' => 'Manuscript for the defense (PDF)',
        'approval_sheet' => 'Signed approval sheet (PDF or image)',
    ];
}

function cradPanelAppEditableStatuses(): array
{
    return ['Draft', 'Rejected'];
}

function cradPanelAppEnsureSchema(PDO $pdo): void
{
    static $done = [];
    $key = spl_object_id($pdo);
    // CREATE/ALTER commit implicitly in MySQL: run once, and never inside a transaction.
    if (isset($done[$key]) || $pdo->inTransaction()) {
        return;
    }
    $done[$key] = true;
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `" . CRAD_PANEL_APP_TABLE . "` (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            application_ref VARCHAR(40) NOT NULL,
            research_group_id INT UNSIGNED NOT NULL,
            group_number VARCHAR(60) NOT NULL DEFAULT '',
            student_id VARCHAR(40) NOT NULL DEFAULT '',
            research_title VARCHAR(255) NOT NULL DEFAULT '',
            adviser_name VARCHAR(160) NOT NULL DEFAULT '',
            members_text TEXT DEFAULT NULL,
            status VARCHAR(30) NOT NULL DEFAULT 'Draft',
            review_remarks TEXT DEFAULT NULL,
            submitted_at DATETIME DEFAULT NULL,
            reviewed_at DATETIME DEFAULT NULL,
            created_by_user_id INT UNSIGNED DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uniq_panel_app_ref (application_ref),
            KEY idx_panel_app_group (research_group_id),
            KEY idx_panel_app_status (status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `" . CRAD_PANEL_APP_HISTORY_TABLE . "` (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            application_id INT UNSIGNED NOT NULL,
            from_status VARCHAR(30) DEFAULT NULL,
            to_status VARCHAR(30) NOT NULL,
            actor_user_id INT UNSIGNED DEFAULT NULL,
            actor_name VARCHAR(160) DEFAULT NULL,
            remarks TEXT DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_panel_app_history_app (application_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `" . CRAD_PANEL_APP_DOC_TABLE . "` (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            application_id INT UNSIGNED NOT NULL,
            doc_type VARCHAR(40) NOT NULL,
            original_name VARCHAR(255) NOT NULL,
            stored_name VARCHAR(120) NOT NULL,
            mime VARCHAR(60) NOT NULL,
            size_bytes INT UNSIGNED NOT NULL,
            uploaded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_panel_app_doc_app (application_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    cradPanelAppAddMissingColumns($pdo, CRAD_PANEL_APP_TABLE, [
        // Earlier applications asked for the final manuscript, so they are Final Defense requests.
        'defense_type' => "ADD defense_type VARCHAR(40) NOT NULL DEFAULT 'Final Defense'",
        'defense_schedule_id' => 'ADD defense_schedule_id INT UNSIGNED DEFAULT NULL',
    ]);
    cradPanelAppAddMissingColumns($pdo, CRAD_PANEL_APP_DOC_TABLE, [
        'superseded_at' => 'ADD superseded_at DATETIME DEFAULT NULL',
    ]);
}

function cradPanelAppAddMissingColumns(PDO $pdo, string $table, array $fragments): void
{
    $columns = $pdo->query('SHOW COLUMNS FROM `' . str_replace('`', '', $table) . '`')->fetchAll(PDO::FETCH_COLUMN, 0) ?: [];
    foreach ($fragments as $column => $fragment) {
        if (!in_array($column, $columns, true)) {
            $pdo->exec('ALTER TABLE `' . str_replace('`', '', $table) . '` ' . $fragment);
        }
    }
}

function cradPanelAppStatusLabel(string $status): string
{
    return $status !== '' ? $status : 'Draft';
}

/** Bootstrap badge tone for a status. */
function cradPanelAppStatusTone(string $status): string
{
    return match ($status) {
        'Submitted' => 'info',
        'Under Review' => 'warning',
        'Approved' => 'primary',
        'Scheduled' => 'success',
        'Completed' => 'dark',
        'Rejected' => 'danger',
        default => 'secondary',
    };
}

/** @return array<string, mixed>|null */
function cradPanelAppFind(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare("SELECT * FROM `" . CRAD_PANEL_APP_TABLE . "` WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/** The latest application for a group, or null. */
function cradPanelAppLatestForGroup(PDO $pdo, int $groupId): ?array
{
    $stmt = $pdo->prepare("SELECT * FROM `" . CRAD_PANEL_APP_TABLE . "` WHERE research_group_id = ? ORDER BY id DESC LIMIT 1");
    $stmt->execute([$groupId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * Whether the group may apply for (or be approved for) this defense.
 * @return array{ok: bool, reason: string}
 */
function cradPanelAppEligibility(PDO $pdo, int $groupId, string $defenseType): array
{
    if ($groupId <= 0) {
        return ['ok' => false, 'reason' => 'A registered research group is needed.'];
    }
    if (!isset(cradPanelAppDefenseTypes()[$defenseType])) {
        return ['ok' => false, 'reason' => 'Choose the defense you are applying for.'];
    }
    try {
        $done = $pdo->prepare(
            "SELECT 1 FROM `" . CRAD_PANEL_APP_TABLE . "` WHERE research_group_id = ? AND defense_type = ? AND status = 'Completed' LIMIT 1"
        );
        $done->execute([$groupId, $defenseType]);
        if ($done->fetchColumn() !== false) {
            return ['ok' => false, 'reason' => 'Your group already completed the ' . $defenseType . '.'];
        }
        if ($defenseType === 'Proposal Defense') {
            require_once ROOT_PATH . '/modules/crad/includes/chapter-evaluation-workflow.php';
            return chapterIsReadyForPreOral($pdo, $groupId)
                ? ['ok' => true, 'reason' => '']
                : ['ok' => false, 'reason' => 'Chapters 1 to 3 must all be approved before you can apply for the Proposal Defense.'];
        }
        require_once ROOT_PATH . '/modules/crad/includes/final-phase-helpers.php';
        return fpIsRecommendedForFinalDefense($pdo, $groupId)
            ? ['ok' => true, 'reason' => '']
            : ['ok' => false, 'reason' => 'Your adviser must recommend your group for the Final Defense before you can apply.'];
    } catch (Throwable $e) {
        error_log('Defense application eligibility check failed: ' . $e->getMessage());
        return ['ok' => false, 'reason' => 'Eligibility could not be checked right now. Try again later.'];
    }
}

/**
 * Returns the group's open application, creating a draft from the group's title and adviser if the latest
 * application is finished (Completed) or the group has none yet.
 * @return array<string, mixed>
 */
function cradPanelAppDraftForGroup(PDO $pdo, array $group, int $actorId, string $actorName): array
{
    cradPanelAppEnsureSchema($pdo);
    $groupId = (int) $group['id'];
    $latest = cradPanelAppLatestForGroup($pdo, $groupId);
    if ($latest !== null && $latest['status'] !== 'Completed') {
        return $latest;
    }
    // After a completed Proposal Defense, the next application is for the Final Defense.
    $defenseType = $latest !== null && (string) ($latest['defense_type'] ?? '') === 'Proposal Defense' ? 'Final Defense' : 'Proposal Defense';
    $ref = 'PA-' . date('Y') . '-' . strtoupper(bin2hex(random_bytes(4)));
    $pdo->prepare(
        "INSERT INTO `" . CRAD_PANEL_APP_TABLE . "`
            (application_ref, research_group_id, group_number, student_id, research_title, adviser_name, members_text, status, created_by_user_id, defense_type)
         VALUES (?, ?, ?, ?, ?, ?, '', 'Draft', ?, ?)"
    )->execute([
        $ref,
        $groupId,
        (string) ($group['group_number'] ?? ''),
        (string) ($group['leader_id'] ?? ''),
        mb_substr((string) ($group['research_title'] ?? ''), 0, 255),
        mb_substr((string) ($group['adviser'] ?? ''), 0, 160),
        $actorId > 0 ? $actorId : null,
        $defenseType,
    ]);
    $id = (int) $pdo->lastInsertId();
    cradPanelAppWriteHistory($pdo, $id, null, 'Draft', $actorId, $actorName, 'Application started.');
    return cradPanelAppFind($pdo, $id) ?? [];
}

function cradPanelAppWriteHistory(PDO $pdo, int $appId, ?string $from, string $to, int $actorId, string $actorName, ?string $remarks): void
{
    $pdo->prepare(
        "INSERT INTO `" . CRAD_PANEL_APP_HISTORY_TABLE . "` (application_id, from_status, to_status, actor_user_id, actor_name, remarks)
         VALUES (?, ?, ?, ?, ?, ?)"
    )->execute([$appId, $from, $to, $actorId > 0 ? $actorId : null, mb_substr($actorName, 0, 160), $remarks !== null && $remarks !== '' ? mb_substr($remarks, 0, 2000) : null]);
}

/** @return array{ok: bool, error?: string, message?: string} */
function cradPanelAppSaveDetails(PDO $pdo, int $appId, array $input): array
{
    $app = cradPanelAppFind($pdo, $appId);
    if (!$app) {
        return ['ok' => false, 'error' => 'That application no longer exists.'];
    }
    if (!in_array($app['status'], cradPanelAppEditableStatuses(), true)) {
        return ['ok' => false, 'error' => 'This application can only be edited while it is a draft or after a rejection.'];
    }
    $title = trim((string) ($input['research_title'] ?? ''));
    $adviser = trim((string) ($input['adviser_name'] ?? ''));
    $members = array_values(array_filter(array_map('trim', preg_split('/\R/', (string) ($input['members_text'] ?? '')) ?: [])));
    // Older clients do not send a defense type: keep the current one.
    $defenseType = trim((string) ($input['defense_type'] ?? ''));
    if ($defenseType === '') {
        $defenseType = (string) ($app['defense_type'] ?? 'Final Defense');
    }
    if (!isset(cradPanelAppDefenseTypes()[$defenseType])) {
        return ['ok' => false, 'error' => 'Choose the defense you are applying for.'];
    }
    if ($title === '' || mb_strlen($title) > 255) {
        return ['ok' => false, 'error' => 'Enter the research title (up to 255 characters).'];
    }
    if ($adviser === '' || mb_strlen($adviser) > 160) {
        return ['ok' => false, 'error' => 'Enter the adviser name (up to 160 characters).'];
    }
    if (count($members) < 1) {
        return ['ok' => false, 'error' => 'List at least one group member, one name per line.'];
    }
    if (count($members) > CRAD_PANEL_APP_MAX_MEMBERS) {
        return ['ok' => false, 'error' => 'A defense application can list up to ' . CRAD_PANEL_APP_MAX_MEMBERS . ' members.'];
    }
    $pdo->prepare(
        "UPDATE `" . CRAD_PANEL_APP_TABLE . "` SET research_title = ?, adviser_name = ?, members_text = ?, defense_type = ?, updated_at = NOW() WHERE id = ?"
    )->execute([$title, $adviser, implode("\n", array_map(static fn($m) => mb_substr($m, 0, 160), $members)), $defenseType, $appId]);
    return ['ok' => true, 'message' => 'Details saved.'];
}

function cradPanelAppUploadDir(): string
{
    return ROOT_PATH . '/storage/uploads/panel_applications';
}

/** @return array{ok: bool, error?: string, message?: string} */
function cradPanelAppStoreDocument(PDO $pdo, int $appId, string $docType, array $file): array
{
    $app = cradPanelAppFind($pdo, $appId);
    if (!$app) {
        return ['ok' => false, 'error' => 'That application no longer exists.'];
    }
    if (!in_array($app['status'], cradPanelAppEditableStatuses(), true)) {
        return ['ok' => false, 'error' => 'Documents can only be changed while the application is a draft or after a rejection.'];
    }
    $types = cradPanelAppDocTypes();
    if (!isset($types[$docType])) {
        return ['ok' => false, 'error' => 'Choose a valid document type.'];
    }
    $code = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($code !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'error' => $code === UPLOAD_ERR_NO_FILE ? 'Choose a file to upload.' : 'The upload failed. Try a smaller file.'];
    }
    $tmp = (string) ($file['tmp_name'] ?? '');
    $original = mb_substr(basename((string) ($file['name'] ?? 'document')), 0, 255);
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        return ['ok' => false, 'error' => 'Invalid upload.'];
    }
    $size = (int) ($file['size'] ?? 0);
    if ($size <= 0 || $size > CRAD_PANEL_APP_MAX_BYTES) {
        return ['ok' => false, 'error' => 'Each file must be 10 MB or smaller.'];
    }
    $detected = cradPanelAppDetectFileType($tmp);
    if ($detected === null) {
        return ['ok' => false, 'error' => 'Upload a PDF, PNG, or JPG file.'];
    }
    [$ext, $mime] = $detected;
    if ($docType === 'manuscript' && $ext !== 'pdf') {
        return ['ok' => false, 'error' => 'The manuscript must be a PDF.'];
    }

    $dir = cradPanelAppUploadDir();
    if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
        return ['ok' => false, 'error' => 'The upload folder could not be created.'];
    }
    $stored = 'pa-' . $appId . '-' . bin2hex(random_bytes(8)) . '.' . $ext;
    if (!move_uploaded_file($tmp, $dir . '/' . $stored)) {
        return ['ok' => false, 'error' => 'The file could not be saved.'];
    }

    return cradPanelAppRecordDocument($pdo, $appId, $docType, $original, $stored, $mime, $size);
}

/**
 * Records a stored file as the current document of its type. The previous file stays as an older version,
 * so CRAD can still see what was rejected.
 * @return array{ok: bool, message: string}
 */
function cradPanelAppRecordDocument(PDO $pdo, int $appId, string $docType, string $original, string $stored, string $mime, int $size): array
{
    $pdo->prepare(
        "UPDATE `" . CRAD_PANEL_APP_DOC_TABLE . "` SET superseded_at = NOW() WHERE application_id = ? AND doc_type = ? AND superseded_at IS NULL"
    )->execute([$appId, $docType]);
    $pdo->prepare(
        "INSERT INTO `" . CRAD_PANEL_APP_DOC_TABLE . "` (application_id, doc_type, original_name, stored_name, mime, size_bytes)
         VALUES (?, ?, ?, ?, ?, ?)"
    )->execute([$appId, $docType, $original, $stored, $mime, $size]);

    return ['ok' => true, 'message' => (cradPanelAppDocTypes()[$docType] ?? 'Document') . ' uploaded.'];
}

/** @return array{0: string, 1: string}|null [extension, mime] from the file contents, or null when not allowed */
function cradPanelAppDetectFileType(string $path): ?array
{
    $data = (string) file_get_contents($path, false, null, 0, 8192);
    if (strncmp($data, '%PDF-', 5) === 0) {
        return ['pdf', 'application/pdf'];
    }
    $info = @getimagesize($path);
    $imageMime = strtolower((string) ($info['mime'] ?? ''));
    return match ($imageMime) {
        'image/png' => ['png', 'image/png'],
        'image/jpeg' => ['jpg', 'image/jpeg'],
        default => null,
    };
}

/** Current documents (one per type). @return list<array<string, mixed>> */
function cradPanelAppDocuments(PDO $pdo, int $appId): array
{
    $stmt = $pdo->prepare("SELECT * FROM `" . CRAD_PANEL_APP_DOC_TABLE . "` WHERE application_id = ? AND superseded_at IS NULL ORDER BY id ASC");
    $stmt->execute([$appId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/** Older versions replaced by a newer upload, newest first. @return list<array<string, mixed>> */
function cradPanelAppDocumentVersions(PDO $pdo, int $appId): array
{
    $stmt = $pdo->prepare("SELECT * FROM `" . CRAD_PANEL_APP_DOC_TABLE . "` WHERE application_id = ? AND superseded_at IS NOT NULL ORDER BY id DESC");
    $stmt->execute([$appId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/** @return list<array<string, mixed>> */
function cradPanelAppHistory(PDO $pdo, int $appId): array
{
    $stmt = $pdo->prepare("SELECT * FROM `" . CRAD_PANEL_APP_HISTORY_TABLE . "` WHERE application_id = ? ORDER BY id ASC");
    $stmt->execute([$appId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/** The defense schedule linked to the application, if any. */
function cradPanelAppSchedule(PDO $pdo, array $app): ?array
{
    $scheduleId = (int) ($app['defense_schedule_id'] ?? 0);
    if ($scheduleId <= 0) {
        return null;
    }
    try {
        $stmt = $pdo->prepare(
            "SELECT id, venue, defense_datetime, defense_end_datetime, status, panel_chair, panel_members
               FROM `crad_research_defense_schedules` WHERE id = ? LIMIT 1"
        );
        $stmt->execute([$scheduleId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

/** Student submit: needs the details, every required document, and the group must be ready for the defense. */
function cradPanelAppSubmit(PDO $pdo, int $appId, int $actorId, string $actorName): array
{
    $app = cradPanelAppFind($pdo, $appId);
    if (!$app) {
        return ['ok' => false, 'error' => 'That application no longer exists.'];
    }
    if (!in_array($app['status'], cradPanelAppEditableStatuses(), true)) {
        return ['ok' => false, 'error' => 'This application has already been submitted.'];
    }
    $missing = [];
    if (trim((string) $app['research_title']) === '' || trim((string) $app['adviser_name']) === '' || trim((string) $app['members_text']) === '') {
        $missing[] = 'the research details';
    }
    $have = [];
    foreach (cradPanelAppDocuments($pdo, $appId) as $doc) {
        $have[$doc['doc_type']] = true;
    }
    foreach (cradPanelAppDocTypes() as $type => $label) {
        if (empty($have[$type])) {
            $missing[] = $label;
        }
    }
    if ($missing !== []) {
        return ['ok' => false, 'error' => 'Before submitting, complete: ' . implode('; ', $missing) . '.'];
    }
    $eligibility = cradPanelAppEligibility($pdo, (int) $app['research_group_id'], (string) ($app['defense_type'] ?? ''));
    if (!$eligibility['ok']) {
        return ['ok' => false, 'error' => $eligibility['reason']];
    }
    $moved = cradPanelAppTransitionTo($pdo, $appId, 'Submitted', $actorId, $actorName, null, true, (string) $app['status']);
    if (!$moved) {
        return ['ok' => false, 'error' => 'This application changed in the meantime. Reload and try again.'];
    }
    return ['ok' => true, 'message' => 'Application submitted. CRAD will review it.'];
}

/**
 * Statuses CRAD can move this application to by hand right now (used to show only valid buttons).
 * @return list<string>
 */
function cradPanelAppManualNextStatuses(PDO $pdo, array $app): array
{
    $next = array_values(array_intersect(CRAD_PANEL_APP_TRANSITIONS[(string) $app['status']] ?? [], CRAD_PANEL_APP_MANUAL_STATUSES));
    if (in_array('Completed', $next, true) && !cradPanelAppDefenseHasEnded($pdo, $app)) {
        $next = array_values(array_diff($next, ['Completed']));
    }
    return $next;
}

function cradPanelAppDefenseHasEnded(PDO $pdo, array $app): bool
{
    $schedule = cradPanelAppSchedule($pdo, $app);
    if ($schedule === null || empty($schedule['defense_datetime'])) {
        return false;
    }
    $end = !empty($schedule['defense_end_datetime'])
        ? strtotime((string) $schedule['defense_end_datetime'])
        : strtotime((string) $schedule['defense_datetime']) + 2 * 3600;

    return $end !== false && $end <= time();
}

/**
 * CRAD moves an application by hand. Rejection needs remarks; approval re-checks eligibility;
 * "Scheduled" is refused (it comes from confirming the schedule); "Completed" needs the defense to be over.
 * @return array{ok: bool, error?: string, message?: string}
 */
function cradPanelAppTransition(PDO $pdo, int $appId, string $toStatus, int $actorId, string $actorName, ?string $remarks): array
{
    $app = cradPanelAppFind($pdo, $appId);
    if (!$app) {
        return ['ok' => false, 'error' => 'That application no longer exists.'];
    }
    $from = (string) $app['status'];
    $allowed = CRAD_PANEL_APP_TRANSITIONS[$from] ?? [];
    if (!in_array($toStatus, $allowed, true)) {
        return ['ok' => false, 'error' => 'A ' . $from . ' application cannot move to ' . $toStatus . '.'];
    }
    if ($toStatus === 'Scheduled') {
        return ['ok' => false, 'error' => 'An application becomes Scheduled when you confirm its defense schedule in Panel Configuration.'];
    }
    if ($toStatus === 'Rejected' && mb_strlen(trim((string) $remarks)) < 5) {
        return ['ok' => false, 'error' => 'Write the reason for rejecting (at least 5 characters).'];
    }
    if ($toStatus === 'Approved') {
        $eligibility = cradPanelAppEligibility($pdo, (int) $app['research_group_id'], (string) ($app['defense_type'] ?? ''));
        if (!$eligibility['ok']) {
            return ['ok' => false, 'error' => 'Cannot approve yet: ' . $eligibility['reason']];
        }
    }
    if ($toStatus === 'Completed' && !cradPanelAppDefenseHasEnded($pdo, $app)) {
        return ['ok' => false, 'error' => 'Mark the application completed after its scheduled defense has ended.'];
    }
    if (!cradPanelAppTransitionTo($pdo, $appId, $toStatus, $actorId, $actorName, $remarks, false, $from)) {
        return ['ok' => false, 'error' => 'This application changed in the meantime. Reload and try again.'];
    }
    return ['ok' => true, 'message' => 'Application is now ' . $toStatus . '.'];
}

/**
 * Writes the status change and its history row. The row is locked and must still be in $expectedFrom,
 * so a double click or two officers at once cannot apply the same change twice.
 */
function cradPanelAppTransitionTo(PDO $pdo, int $appId, string $toStatus, int $actorId, string $actorName, ?string $remarks, bool $studentSubmit, ?string $expectedFrom = null, ?int $scheduleId = null): bool
{
    $ownTransaction = !$pdo->inTransaction();
    if ($ownTransaction) {
        $pdo->beginTransaction();
    }
    try {
        $lock = $pdo->prepare("SELECT status FROM `" . CRAD_PANEL_APP_TABLE . "` WHERE id = ? FOR UPDATE");
        $lock->execute([$appId]);
        $from = $lock->fetchColumn();
        if ($from === false || ($expectedFrom !== null && (string) $from !== $expectedFrom)) {
            if ($ownTransaction) {
                $pdo->rollBack();
            }
            return false;
        }
        $sets = 'status = ?, updated_at = NOW()';
        $params = [$toStatus];
        if ($studentSubmit) {
            $sets .= ', submitted_at = NOW(), review_remarks = NULL';
        }
        if (in_array($toStatus, ['Under Review', 'Approved', 'Rejected', 'Scheduled', 'Completed'], true)) {
            $sets .= ', reviewed_at = NOW()';
        }
        if ($remarks !== null && $remarks !== '' && !$studentSubmit) {
            $sets .= ', review_remarks = ?';
            $params[] = mb_substr($remarks, 0, 2000);
        }
        if ($scheduleId !== null) {
            $sets .= ', defense_schedule_id = ?';
            $params[] = $scheduleId;
        }
        $params[] = $appId;
        $pdo->prepare("UPDATE `" . CRAD_PANEL_APP_TABLE . "` SET {$sets} WHERE id = ?")->execute($params);
        cradPanelAppWriteHistory($pdo, $appId, (string) $from, $toStatus, $actorId, $actorName, $remarks);
        if ($ownTransaction) {
            $pdo->commit();
        }
        return true;
    } catch (Throwable $e) {
        if ($ownTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Panel application transition failed: ' . $e->getMessage());
        throw $e;
    }
}

/**
 * Called when CRAD confirms (or moves) a defense schedule: the group's approved application for that
 * defense becomes Scheduled and keeps the schedule. A rescheduled defense adds a history note.
 * @return string|null the application reference that was updated, or null when there is none
 */
function cradPanelAppMarkScheduled(PDO $pdo, int $groupId, string $defenseType, int $scheduleId, string $venue, string $startsAt, int $actorId, string $actorName): ?string
{
    if ($groupId <= 0 || $scheduleId <= 0) {
        return null;
    }
    try {
        cradPanelAppEnsureSchema($pdo);
        $stmt = $pdo->prepare(
            "SELECT * FROM `" . CRAD_PANEL_APP_TABLE . "`
              WHERE research_group_id = ? AND defense_type = ? AND status IN ('Approved', 'Scheduled')
              ORDER BY id DESC LIMIT 1"
        );
        $stmt->execute([$groupId, $defenseType]);
        $app = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$app) {
            return null;
        }
        $when = date('M j, Y g:i A', strtotime($startsAt) ?: time());
        $note = 'Defense set for ' . $when . ($venue !== '' ? ' at ' . $venue : '') . '.';
        if ((string) $app['status'] === 'Approved') {
            cradPanelAppTransitionTo($pdo, (int) $app['id'], 'Scheduled', $actorId, $actorName, $note, false, 'Approved', $scheduleId);
        } else {
            $pdo->prepare("UPDATE `" . CRAD_PANEL_APP_TABLE . "` SET defense_schedule_id = ?, updated_at = NOW() WHERE id = ?")
                ->execute([$scheduleId, (int) $app['id']]);
            cradPanelAppWriteHistory($pdo, (int) $app['id'], 'Scheduled', 'Scheduled', $actorId, $actorName, 'Rescheduled. ' . $note);
        }
        return (string) $app['application_ref'];
    } catch (Throwable $e) {
        error_log('Defense application schedule link failed: ' . $e->getMessage());
        return null;
    }
}

/** Adds a history note to the scheduled application linked to a defense schedule that was moved. */
function cradPanelAppNoteReschedule(PDO $pdo, int $scheduleId, string $startsAt, string $venue, string $reason, int $actorId, string $actorName): void
{
    if ($scheduleId <= 0) {
        return;
    }
    try {
        $stmt = $pdo->prepare("SELECT id FROM `" . CRAD_PANEL_APP_TABLE . "` WHERE defense_schedule_id = ? AND status = 'Scheduled' LIMIT 1");
        $stmt->execute([$scheduleId]);
        $appId = (int) ($stmt->fetchColumn() ?: 0);
        if ($appId > 0) {
            $when = date('M j, Y g:i A', strtotime($startsAt) ?: time());
            cradPanelAppWriteHistory($pdo, $appId, 'Scheduled', 'Scheduled', $actorId, $actorName,
                'Rescheduled to ' . $when . ($venue !== '' ? ' at ' . $venue : '') . '. Reason: ' . $reason);
        }
    } catch (Throwable $e) {
        error_log('Defense application reschedule note failed: ' . $e->getMessage());
    }
}

/**
 * Who may download an application document: CRAD officers, a student of the group, and the group's assigned adviser.
 */
function cradPanelAppCanDownload(PDO $pdo, array $docRow, string $role, int $userId, string $studentId): bool
{
    if ($role === 'crad_officer') {
        return true;
    }
    $groupId = (int) ($docRow['research_group_id'] ?? 0);
    if ($role === 'student') {
        if ($studentId !== '' && strcasecmp((string) ($docRow['student_id'] ?? ''), $studentId) === 0) {
            return true;
        }
        try {
            require_once ROOT_PATH . '/modules/crad/includes/chapter-evaluation-workflow.php';
            $group = chapterRegisteredStudentGroup($pdo);
            return $group && (int) $group['id'] === $groupId;
        } catch (Throwable $e) {
            return false;
        }
    }
    if ($role === 'adviser' && $userId > 0 && $groupId > 0) {
        $stmt = $pdo->prepare(
            "SELECT 1 FROM `crad_research_adviser_assignments`
              WHERE research_group_id = ? AND adviser_user_id = ? AND assignment_status IN ('Assigned', 'Confirmed') LIMIT 1"
        );
        $stmt->execute([$groupId, $userId]);
        return $stmt->fetchColumn() !== false;
    }

    return false;
}
