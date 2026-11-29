<?php
/**
 * Adviser AI document analysis for submitted research files.
 *
 * POST JSON {action: "analyze"|"latest", update_id, analysis_type, force?} with the CSRF token in the
 * X-CSRF-Token header (or csrf_token in the body).
 *   - The same file content with the same focus is answered from the cache unless force is true,
 *     so re-opening or re-clicking does not pay for another AI call.
 *   - Fresh analyses are limited per adviser per hour (setting crad_ai_hourly_limit), and one adviser
 *     runs one analysis at a time.
 */
declare(strict_types=1);

header('Content-Type: application/json');

require_once __DIR__ . '/../../../config/config.php';
require_once __DIR__ . '/../../../includes/authentication.php';
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/research-progress-helpers.php';
require_once __DIR__ . '/../includes/ai-document-analysis.php';

requireAuth();

$respond = static function (int $status, array $body): never {
    http_response_code($status);
    echo json_encode($body);
    exit;
};

$currentRole = getCurrentUserRoleKey();
if ($currentRole !== 'adviser') {
    $respond(403, ['success' => false, 'message' => 'Access denied. Advisers only.']);
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    $respond(405, ['success' => false, 'message' => 'Use POST.']);
}

$rawInput = file_get_contents('php://input');
$decodedInput = json_decode((string) $rawInput, true);
if (!is_array($decodedInput)) {
    $decodedInput = $_POST;
}
$csrf = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $decodedInput['csrf_token'] ?? '');
if (!csrfVerify($csrf)) {
    $respond(403, ['success' => false, 'message' => 'Security check failed. Refresh the page and try again.']);
}

@set_time_limit(150);

$action = (string) ($decodedInput['action'] ?? 'analyze');
$analysisType = (string) ($decodedInput['analysis_type'] ?? 'full');
if (!in_array($analysisType, ['summary', 'structure', 'style', 'full'], true)) {
    $analysisType = 'full';
}
$force = !empty($decodedInput['force']);
$adviserUserId = (int) ($_SESSION['user_id'] ?? 0);
$adviserEmail = rpCurrentUserEmail();
$adviserName = trim((string) ($_SESSION['full_name'] ?? $_SESSION['user_name'] ?? $_SESSION['username'] ?? ''));

try {
    $crad = cradDb();
} catch (Throwable $e) {
    $crad = null;
}
if (!$crad instanceof PDO) {
    $respond(500, ['success' => false, 'message' => 'Database connection failed.']);
}
rpAiEnsureSchema($crad);

$updateId = (int) ($decodedInput['update_id'] ?? 0);
if ($updateId <= 0) {
    $respond(400, ['success' => false, 'message' => 'Progress update is required.']);
}

$update = rpGetProgressUpdateForAdviser($crad, $updateId, $adviserUserId, $adviserEmail);
if (!$update) {
    $respond(403, ['success' => false, 'message' => 'Access denied to this submission.']);
}

if ($action === 'latest') {
    $respond(200, ['success' => true, 'analysis' => rpLatestAiAnalysisForUpdate($crad, $updateId)]);
}

$attachment = rpLatestAttachmentForUpdate($crad, $updateId);
if (!$attachment) {
    $respond(400, ['success' => false, 'message' => 'No attached research file was found for this submission.']);
}

$path = rpResolveUploadPath((string) ($attachment['file_path'] ?? ''));
if ($path === null) {
    $respond(404, ['success' => false, 'message' => 'The attached research file could not be read from storage.']);
}

$milestoneStmt = $crad->prepare('SELECT milestone_name FROM `crad_research_milestones` WHERE id = ? LIMIT 1');
$milestoneStmt->execute([(int) ($update['milestone_id'] ?? 0)]);
$milestoneName = (string) ($milestoneStmt->fetchColumn() ?: '');
$fileName = (string) ($attachment['file_name'] ?? basename($path));
$fileSha256 = (string) (hash_file('sha256', $path) ?: '');

$baseRecord = [
    'progress_update_id' => $updateId,
    'attachment_id' => (int) ($attachment['id'] ?? 0),
    'milestone_name' => $milestoneName,
    'analyzed_by' => $adviserUserId,
    'analyzed_by_name' => $adviserName,
    'file_sha256' => $fileSha256,
];
$finish = static function (array $saved, string $message, bool $cached) use ($milestoneName, $respond): never {
    $respond(200, [
        'success' => true,
        'cached' => $cached,
        'truncated' => !empty($saved['truncated']),
        'message' => $message,
        'analysis_id' => (int) ($saved['id'] ?? 0),
        'analysis' => $saved,
        'revision_text' => rpFormatAiNotesForRevision($saved + ['milestone_name' => $milestoneName]),
    ]);
};

// Same file, same focus: reuse the earlier AI result instead of paying for another call.
if (!$force) {
    $cached = rpAiCachedAnalysis($crad, $fileSha256, $analysisType);
    if ($cached !== null) {
        rpSaveAiAnalysis($crad, $baseRecord + [
            'verdict' => $cached['verdict'] ?? 'advisory_only',
            'grammar_quality' => $cached['grammar_quality'] ?? 'not_scored',
            'summary' => $cached['summary'] ?? '',
            'notes' => $cached['notes'] ?? [],
            'analysis_type' => $analysisType,
            'key_points' => $cached['key_points'] ?? [],
            'sections' => $cached['sections'] ?? [],
            'style_observations' => $cached['style_observations'] ?? [],
            'issues' => $cached['issues'] ?? [],
            'missing_information' => $cached['missing_information'] ?? [],
            'source' => $cached['source'] ?? 'openai_gpt_4_1',
            'truncated' => !empty($cached['truncated']),
            'cached_from_id' => (int) ($cached['id'] ?? 0),
        ]);
        $finish(rpLatestAiAnalysisForUpdate($crad, $updateId) ?? $cached,
            'Showing the earlier analysis of this same file (no new AI call). Use "Analyze again" for a fresh one.', true);
    }
}

$limit = rpAiRateLimitStatus($crad, $adviserUserId);
if (!$limit['ok']) {
    $respond(429, ['success' => false, 'message' => 'You reached the limit of ' . $limit['limit'] . ' document analyses per hour. Review the file yourself or try again later.']);
}

// One analysis at a time per adviser (a double click would otherwise pay twice).
$lockName = 'crad_ai_analysis_' . $adviserUserId;
$lockStmt = $crad->prepare('SELECT GET_LOCK(?, 0)');
$lockStmt->execute([$lockName]);
if ((int) $lockStmt->fetchColumn() !== 1) {
    $respond(429, ['success' => false, 'message' => 'An analysis you started is still running. Wait for it to finish.']);
}

// exit() skips "finally", so the response is sent only after the lock is released.
$result = ['ok' => false, 'message' => 'AI analysis failed.'];
try {
    $text = rpExtractDocumentText($path, $fileName, (string) ($attachment['file_type'] ?? ''));
    $result = rpAnalyzeResearchDocument($text, $milestoneName, $fileName, $analysisType);
    if (!empty($result['ok'])) {
        rpSaveAiAnalysis($crad, $baseRecord + [
        'verdict' => $result['verdict'] ?? 'advisory_only',
        'grammar_quality' => $result['grammar_quality'] ?? 'not_scored',
        'summary' => $result['summary'] ?? '',
        'notes' => $result['notes'] ?? [],
        'analysis_type' => $result['analysis_type'] ?? $analysisType,
        'key_points' => $result['key_points'] ?? [],
        'sections' => $result['sections'] ?? [],
        'style_observations' => $result['style_observations'] ?? [],
        'issues' => $result['issues'] ?? ($result['notes'] ?? []),
        'missing_information' => $result['missing_information'] ?? [],
        'source' => $result['source'] ?? 'ai',
        'truncated' => !empty($result['truncated']),
        ]);
    }
} catch (Throwable $e) {
    error_log('AI document analysis failed: ' . $e->getMessage());
    $result = ['ok' => false, 'message' => 'AI analysis could not be completed. Review the file yourself.'];
} finally {
    $crad->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
}
if (empty($result['ok'])) {
    $respond(422, ['success' => false, 'message' => (string) ($result['message'] ?? 'AI analysis failed.')]);
}

$saved = rpLatestAiAnalysisForUpdate($crad, $updateId) ?? [];
$message = ($result['source'] ?? '') === 'grammar_engine'
    ? (string) ($result['message'] ?? 'A limited writing check completed. Review the full document and make the academic decision yourself.')
    : 'GPT-4.1 advisory analysis completed. Review these observations alongside the document; the academic decision remains yours.';
if (!empty($result['truncated'])) {
    $message .= ' The document was long, so only its first part was analyzed.';
}
$finish($saved, $message, false);
