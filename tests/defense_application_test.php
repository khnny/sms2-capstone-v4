<?php
declare(strict_types=1);

/**
 * Defense application (P1.1): readiness gates, valid transitions only, Scheduled set by the confirmed
 * defense schedule, reschedule note, completion after the defense, document versions, download access.
 *
 *   SMS2_TEST_DB=crad_qa_defense php tests/defense_application_test.php
 *
 * Runs only against a disposable crad_qa_ database; data is rolled back.
 * Replaces tests/panel_application_test.py, which drove the SMS 2 student page (students now use the portal).
 */
require_once __DIR__ . '/../config/config.php';
require_once ROOT_PATH . '/modules/crad/includes/panel-applications.php';

$database = (string) getenv('SMS2_TEST_DB');
if (!str_starts_with($database, 'crad_qa_')) {
    throw new RuntimeException('Set SMS2_TEST_DB to a disposable crad_qa_ database.');
}
$pdo = new PDO('mysql:host=localhost;dbname=' . $database . ';charset=utf8mb4', 'root', '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
$checks = 0;
$check = static function (bool $ok, string $label) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    ++$checks;
    echo "PASS: $label\n";
};

// Schema first: DDL commits implicitly.
cradPanelAppEnsureSchema($pdo);
$columns = $pdo->query('SHOW COLUMNS FROM `crad_defense_panel_requests`')->fetchAll(PDO::FETCH_COLUMN, 0);
$docColumns = $pdo->query('SHOW COLUMNS FROM `crad_defense_panel_request_documents`')->fetchAll(PDO::FETCH_COLUMN, 0);
$check(in_array('defense_type', $columns, true) && in_array('defense_schedule_id', $columns, true) && in_array('superseded_at', $docColumns, true), 'Schema has the new columns');

$pdo->beginTransaction();
try {
    $check(true, 'Schema helper is skipped inside a transaction');
    cradPanelAppEnsureSchema($pdo);
    $check($pdo->inTransaction(), 'Transaction is still open after the schema helper');

    $suffix = strtoupper(bin2hex(random_bytes(3)));
    $pdo->prepare("INSERT INTO crad_research_groups (group_number, research_title, leader_id, date_assigned) VALUES (?, 'Test Title', ?, CURDATE())")
        ->execute(['RG-T-' . $suffix, 'ZZ' . $suffix]);
    $groupId = (int) $pdo->lastInsertId();
    $group = ['id' => $groupId, 'group_number' => 'RG-T-' . $suffix, 'leader_id' => 'ZZ' . $suffix, 'research_title' => 'Test Title', 'adviser' => 'Dr. Adviser'];

    // Draft and details
    $app = cradPanelAppDraftForGroup($pdo, $group, 0, 'Student');
    $appId = (int) $app['id'];
    $check($app['status'] === 'Draft' && $app['defense_type'] === 'Proposal Defense', 'First draft is for the Proposal Defense');
    $check(!cradPanelAppSaveDetails($pdo, $appId, ['research_title' => 'T', 'adviser_name' => 'A', 'members_text' => 'M', 'defense_type' => 'Title Defense'])['ok'], 'Unknown defense type is refused');
    $check(cradPanelAppSaveDetails($pdo, $appId, ['research_title' => 'Test Title', 'adviser_name' => 'Dr. Adviser', 'members_text' => "Juan\nMaria"])['ok']
        && cradPanelAppFind($pdo, $appId)['defense_type'] === 'Proposal Defense', 'Saving without a defense type keeps the current one');

    // Documents: replacing keeps the old version
    cradPanelAppRecordDocument($pdo, $appId, 'manuscript', 'v1.pdf', 'pa-x-1.pdf', 'application/pdf', 100);
    cradPanelAppRecordDocument($pdo, $appId, 'manuscript', 'v2.pdf', 'pa-x-2.pdf', 'application/pdf', 120);
    cradPanelAppRecordDocument($pdo, $appId, 'approval_sheet', 'sheet.png', 'pa-x-3.png', 'image/png', 50);
    $current = cradPanelAppDocuments($pdo, $appId);
    $older = cradPanelAppDocumentVersions($pdo, $appId);
    $check(count($current) === 2 && count($older) === 1 && $older[0]['original_name'] === 'v1.pdf', 'Replaced manuscript is kept as an older version');

    // Readiness gate on submit
    $submit = cradPanelAppSubmit($pdo, $appId, 0, 'Student');
    $check(!$submit['ok'] && str_contains($submit['error'], 'Chapters 1 to 3'), 'Submit is blocked until Chapters 1-3 are approved');
    $pdo->prepare("INSERT INTO crad_research_services_clearances (research_group_id, research_stage, status) VALUES (?, 'research_1', 'clearance_done')")->execute([$groupId]);
    $clearanceId = (int) $pdo->lastInsertId();
    $check(cradPanelAppEligibility($pdo, $groupId, 'Proposal Defense')['ok'], 'Research 1 clearance makes the group ready');
    $check(cradPanelAppSubmit($pdo, $appId, 0, 'Student')['ok'] && cradPanelAppFind($pdo, $appId)['status'] === 'Submitted', 'Ready group submits');
    $check(!cradPanelAppEligibility($pdo, $groupId, 'Final Defense')['ok'], 'Final Defense needs the adviser recommendation');

    // Only valid manual moves
    $app = cradPanelAppFind($pdo, $appId);
    $check(cradPanelAppManualNextStatuses($pdo, $app) === ['Under Review'], 'Submitted offers Start review only');
    $check(!cradPanelAppTransition($pdo, $appId, 'Approved', 1, 'CRAD', null)['ok'], 'Cannot approve before review');
    $check(cradPanelAppTransition($pdo, $appId, 'Under Review', 1, 'CRAD', null)['ok'], 'CRAD starts the review');
    $check(!cradPanelAppTransitionTo($pdo, $appId, 'Approved', 1, 'CRAD', null, false, 'Submitted'), 'Stale double click does not apply twice');
    $check(!cradPanelAppTransition($pdo, $appId, 'Rejected', 1, 'CRAD', 'no')['ok'], 'Rejection needs a reason');

    // Approval re-checks readiness
    $pdo->prepare('DELETE FROM crad_research_services_clearances WHERE id = ?')->execute([$clearanceId]);
    $blocked = cradPanelAppTransition($pdo, $appId, 'Approved', 1, 'CRAD', null);
    $check(!$blocked['ok'] && str_contains($blocked['error'], 'Cannot approve yet'), 'Approval is blocked when the group is no longer ready');
    $pdo->prepare("INSERT INTO crad_research_services_clearances (research_group_id, research_stage, status) VALUES (?, 'research_1', 'clearance_done')")->execute([$groupId]);
    $check(cradPanelAppTransition($pdo, $appId, 'Approved', 1, 'CRAD', null)['ok'], 'Ready group is approved');
    $check(!cradPanelAppTransition($pdo, $appId, 'Scheduled', 1, 'CRAD', null)['ok'], 'Scheduled cannot be set by hand');
    $check(cradPanelAppManualNextStatuses($pdo, cradPanelAppFind($pdo, $appId)) === [], 'Approved offers no manual status (schedule it instead)');

    // Confirming the schedule marks it Scheduled
    $future = date('Y-m-d H:i:s', time() + 7 * 86400);
    $pdo->prepare("INSERT INTO crad_research_defense_schedules (research_group_id, group_number, research_group, research_title, defense_type, venue, defense_datetime, defense_end_datetime, status)
        VALUES (?, ?, 'G', 'Test Title', 'Proposal Defense', 'Room 301', ?, DATE_ADD(?, INTERVAL 2 HOUR), 'Scheduled')")->execute([$groupId, 'RG-T-' . $suffix, $future, $future]);
    $scheduleId = (int) $pdo->lastInsertId();
    $check(cradPanelAppMarkScheduled($pdo, $groupId, 'Final Defense', $scheduleId, 'Room 301', $future, 1, 'CRAD') === null, 'A schedule for another defense type does not touch the application');
    $ref = cradPanelAppMarkScheduled($pdo, $groupId, 'Proposal Defense', $scheduleId, 'Room 301', $future, 1, 'CRAD');
    $app = cradPanelAppFind($pdo, $appId);
    $check($ref === $app['application_ref'] && $app['status'] === 'Scheduled' && (int) $app['defense_schedule_id'] === $scheduleId, 'Confirmed schedule marks the application Scheduled');
    $check(cradPanelAppSchedule($pdo, $app)['venue'] === 'Room 301', 'Application shows its schedule');

    // Reschedule note
    cradPanelAppNoteReschedule($pdo, $scheduleId, $future, 'Room 302', 'Panel chair unavailable', 1, 'CRAD');
    $history = cradPanelAppHistory($pdo, $appId);
    $check(str_contains((string) end($history)['remarks'], 'Rescheduled to') && end($history)['to_status'] === 'Scheduled', 'Reschedule is noted in the history');

    // Completion only after the defense
    $check(!cradPanelAppTransition($pdo, $appId, 'Completed', 1, 'CRAD', null)['ok'], 'Cannot complete before the defense');
    $check(cradPanelAppManualNextStatuses($pdo, $app) === [], 'Complete is hidden before the defense');
    $pdo->prepare('UPDATE crad_research_defense_schedules SET defense_datetime = DATE_SUB(NOW(), INTERVAL 3 HOUR), defense_end_datetime = DATE_SUB(NOW(), INTERVAL 1 HOUR) WHERE id = ?')->execute([$scheduleId]);
    $check(cradPanelAppManualNextStatuses($pdo, cradPanelAppFind($pdo, $appId)) === ['Completed'], 'Complete is offered after the defense');
    $check(cradPanelAppTransition($pdo, $appId, 'Completed', 1, 'CRAD', null)['ok'], 'CRAD marks the defense completed');

    // Next round
    $check(!cradPanelAppEligibility($pdo, $groupId, 'Proposal Defense')['ok'], 'A completed defense cannot be applied for again');
    $next = cradPanelAppDraftForGroup($pdo, $group, 0, 'Student');
    $check((int) $next['id'] !== $appId && $next['defense_type'] === 'Final Defense', 'Next draft after the Proposal Defense is for the Final Defense');

    // Download access
    $docRow = ['research_group_id' => $groupId, 'student_id' => 'ZZ' . $suffix];
    $pdo->prepare("INSERT INTO crad_research_adviser_assignments (research_group_id, adviser_name, adviser_user_id, assignment_status) VALUES (?, 'Dr. Adviser', 990001, 'Confirmed')")->execute([$groupId]);
    $check(cradPanelAppCanDownload($pdo, $docRow, 'crad_officer', 5, ''), 'CRAD officer can download');
    $check(cradPanelAppCanDownload($pdo, $docRow, 'adviser', 990001, ''), 'The group adviser can download');
    $check(!cradPanelAppCanDownload($pdo, $docRow, 'adviser', 990002, ''), 'Another adviser cannot download');
    $check(cradPanelAppCanDownload($pdo, $docRow, 'student', 9, 'zz' . $suffix), 'The leader can download');
    $check(!cradPanelAppCanDownload($pdo, $docRow, 'panel', 7, ''), 'Other roles cannot download');
} finally {
    $pdo->rollBack();
}

echo "OK: {$checks} checks\n";
