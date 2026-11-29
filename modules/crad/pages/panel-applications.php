<?php
/**
 * SMS 2 - Defense Applications (CRAD review). P1.1.
 * CRAD starts the review, approves (the group must be ready) or rejects with a reason, then assigns the panel
 * and confirms the schedule in Panel Configuration, which marks the application Scheduled.
 * After the defense has ended, CRAD marks it Completed.
 */
require_once __DIR__ . '/../../../config/config.php';
require_once __DIR__ . '/../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once ROOT_PATH . '/includes/breadcrumbs.php';
require_once ROOT_PATH . '/modules/crad/includes/panel-applications.php';

requireAuth();
if (!smsRoleAllowedForModule(['crad_officer'], 'crad')) {
    http_response_code(403);
    exit('Forbidden');
}

$pageTitle = 'Defense Applications';
$activeModule = 'crad';
$activePage = 'panel-applications';
$pdo = cradDb();
$notice = null;
$error = null;
$actions = [
    'start_review' => ['to' => 'Under Review', 'label' => 'Start review', 'class' => 'btn-outline-primary'],
    'approve' => ['to' => 'Approved', 'label' => 'Approve', 'class' => 'btn-success'],
    'reject' => ['to' => 'Rejected', 'label' => 'Reject', 'class' => 'btn-outline-danger'],
    'complete' => ['to' => 'Completed', 'label' => 'Mark defense completed', 'class' => 'btn-dark'],
];

if ($pdo instanceof PDO) {
    cradPanelAppEnsureSchema($pdo);
}
if ($pdo instanceof PDO && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $action = (string) ($_POST['panel_action'] ?? '');
    if (!csrfVerify()) {
        $error = 'Security token expired. Refresh the page and try again.';
    } elseif (!isset($actions[$action])) {
        $error = 'Unknown action.';
    } else {
        $result = cradPanelAppTransition($pdo, (int) ($_POST['application_id'] ?? 0), $actions[$action]['to'], (int) getCurrentUserId(), (string) getCurrentUserName(), trim((string) ($_POST['remarks'] ?? '')));
        if ($result['ok']) {
            $notice = $result['message'];
            logActivity('defense_application_review', 'Defense application ' . (int) ($_POST['application_id'] ?? 0) . ' moved to ' . $actions[$action]['to'], 'crad');
        } else {
            $error = $result['error'];
        }
    }
}

$statusFilter = (string) ($_GET['status'] ?? 'open');
$typeFilter = (string) ($_GET['type'] ?? '');
$search = trim((string) ($_GET['q'] ?? ''));
$statusTabs = [
    'open' => ['label' => 'Needs action', 'statuses' => ['Submitted', 'Under Review', 'Approved']],
    'Scheduled' => ['label' => 'Scheduled', 'statuses' => ['Scheduled']],
    'Rejected' => ['label' => 'Returned', 'statuses' => ['Rejected']],
    'Completed' => ['label' => 'Completed', 'statuses' => ['Completed']],
    'all' => ['label' => 'All', 'statuses' => ['Submitted', 'Under Review', 'Approved', 'Scheduled', 'Rejected', 'Completed']],
];
if (!isset($statusTabs[$statusFilter])) {
    $statusFilter = 'open';
}

$selectedId = (int) ($_GET['id'] ?? $_POST['application_id'] ?? 0);
$list = [];
$counts = [];
$selected = null;
if ($pdo instanceof PDO) {
    foreach ($pdo->query("SELECT status, COUNT(*) AS n FROM `" . CRAD_PANEL_APP_TABLE . "` WHERE status <> 'Draft' GROUP BY status")->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
        $counts[(string) $row['status']] = (int) $row['n'];
    }
    $statuses = $statusTabs[$statusFilter]['statuses'];
    $sql = "SELECT id, application_ref, group_number, research_title, status, submitted_at, defense_type
              FROM `" . CRAD_PANEL_APP_TABLE . "`
             WHERE status IN (" . implode(',', array_fill(0, count($statuses), '?')) . ")";
    $params = $statuses;
    if (isset(cradPanelAppDefenseTypes()[$typeFilter])) {
        $sql .= ' AND defense_type = ?';
        $params[] = $typeFilter;
    }
    if ($search !== '') {
        $sql .= ' AND (application_ref LIKE ? OR group_number LIKE ? OR research_title LIKE ?)';
        $like = '%' . addcslashes($search, '%_\\') . '%';
        array_push($params, $like, $like, $like);
    }
    $sql .= " ORDER BY FIELD(status, 'Submitted', 'Under Review', 'Approved', 'Scheduled', 'Rejected', 'Completed'), submitted_at DESC, id DESC LIMIT 200";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $list = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    if ($selectedId > 0) {
        $selected = cradPanelAppFind($pdo, $selectedId);
        if ($selected && (string) $selected['status'] === 'Draft') {
            $selected = null; // drafts are the student's until submitted
        }
    }
}
$documents = $selected ? cradPanelAppDocuments($pdo, (int) $selected['id']) : [];
$olderVersions = $selected ? cradPanelAppDocumentVersions($pdo, (int) $selected['id']) : [];
$history = $selected ? cradPanelAppHistory($pdo, (int) $selected['id']) : [];
$schedule = $selected ? cradPanelAppSchedule($pdo, $selected) : null;
$nextStatuses = $selected ? cradPanelAppManualNextStatuses($pdo, $selected) : [];
$eligibility = $selected && in_array((string) $selected['status'], ['Submitted', 'Under Review', 'Approved'], true)
    ? cradPanelAppEligibility($pdo, (int) $selected['research_group_id'], (string) ($selected['defense_type'] ?? ''))
    : null;
$docLabels = cradPanelAppDocTypes();
$filterQuery = static fn(array $overrides = []): string => '?' . http_build_query(array_filter(array_merge(
    ['status' => $statusFilter, 'type' => $typeFilter, 'q' => $search],
    $overrides
), static fn($v): bool => $v !== '' && $v !== null && $v !== 0));
$fileUrl = static fn(array $doc): string => BASE_URL . '/modules/crad/panel-application-file.php?doc=' . (int) $doc['id'];
$breadcrumbs = [['label' => 'CRAD', 'href' => BASE_URL . '/modules/crad/pages/research-defense-scheduling.php'], ['label' => 'Defense Applications']];
require_once ROOT_PATH . '/includes/layout-start.php';
?>
<?php renderBreadcrumbs($breadcrumbs); ?>
<div class="d-flex flex-wrap align-items-end justify-content-between gap-2 mb-3">
    <div>
        <h1 class="h4 mb-1">Defense Applications</h1>
        <p class="text-muted small mb-0">Review each group's request. Approve only groups that are ready, then assign the panel and confirm the schedule: the application becomes Scheduled on its own.</p>
    </div>
    <a class="btn btn-outline-secondary btn-sm" href="<?= e(BASE_URL . '/modules/crad/pages/panel-configuration.php') ?>">Panel configuration</a>
</div>
<?php if ($notice): ?><div class="alert alert-success"><?= e($notice) ?></div><?php endif; ?>
<?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>

<ul class="nav nav-pills small mb-3">
    <?php foreach ($statusTabs as $key => $tab):
        $n = array_sum(array_map(static fn(string $s): int => $counts[$s] ?? 0, $tab['statuses'])); ?>
        <li class="nav-item"><a class="nav-link py-1 <?= $statusFilter === $key ? 'active' : '' ?>" href="<?= e($filterQuery(['status' => $key, 'id' => null])) ?>"><?= e($tab['label']) ?> <span class="badge <?= $statusFilter === $key ? 'text-bg-light' : 'text-bg-secondary' ?>"><?= $n ?></span></a></li>
    <?php endforeach; ?>
</ul>

<div class="row g-3">
<section class="col-xl-5">
    <div class="card border-0 shadow-sm">
        <div class="card-body pb-2">
            <form method="get" class="row g-2">
                <input type="hidden" name="status" value="<?= e($statusFilter) ?>">
                <div class="col-sm-6"><input class="form-control form-control-sm" type="search" name="q" value="<?= e($search) ?>" placeholder="Search reference, group or title" aria-label="Search"></div>
                <div class="col-sm-4">
                    <select class="form-select form-select-sm" name="type" aria-label="Defense type">
                        <option value="">All defenses</option>
                        <?php foreach (cradPanelAppDefenseTypes() as $type => $label): ?><option value="<?= e($type) ?>" <?= $typeFilter === $type ? 'selected' : '' ?>><?= e($type) ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div class="col-sm-2"><button class="btn btn-sm btn-outline-primary w-100" type="submit">Filter</button></div>
            </form>
        </div>
        <div class="list-group list-group-flush">
            <?php foreach ($list as $row): $active = (int) $row['id'] === $selectedId; ?>
                <a class="list-group-item list-group-item-action <?= $active ? 'active' : '' ?>" href="<?= e($filterQuery(['id' => (int) $row['id']])) ?>">
                    <div class="d-flex justify-content-between gap-2">
                        <strong><?= e((string) $row['group_number']) ?></strong>
                        <span class="badge text-bg-<?= e(cradPanelAppStatusTone((string) $row['status'])) ?>"><?= e((string) $row['status']) ?></span>
                    </div>
                    <div class="small text-truncate"><?= e((string) $row['research_title']) ?></div>
                    <small class="<?= $active ? 'text-white-50' : 'text-muted' ?>"><?= e((string) $row['application_ref']) ?> · <?= e((string) ($row['defense_type'] ?? '')) ?> · <?= e($row['submitted_at'] ? date('M j, Y', strtotime((string) $row['submitted_at'])) : '—') ?></small>
                </a>
            <?php endforeach; ?>
            <?php if (!$list): ?><div class="list-group-item text-muted small">No applications in this view.</div><?php endif; ?>
        </div>
    </div>
</section>

<section class="col-xl-7">
<?php if ($selected): ?>
    <article class="card border-0 shadow-sm mb-3" aria-labelledby="reviewTitle">
        <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div>
                <span class="small text-muted"><?= e((string) $selected['application_ref']) ?> · <?= e((string) ($selected['defense_type'] ?? '')) ?></span>
                <h2 class="h5 mb-0" id="reviewTitle"><?= e((string) $selected['group_number']) ?></h2>
            </div>
            <span class="badge fs-6 text-bg-<?= e(cradPanelAppStatusTone((string) $selected['status'])) ?>" id="reviewStatus"><?= e((string) $selected['status']) ?></span>
        </div>
        <div class="card-body">
            <dl class="row mb-3">
                <dt class="col-sm-3 text-muted fw-normal">Title</dt><dd class="col-sm-9"><?= e((string) $selected['research_title']) ?></dd>
                <dt class="col-sm-3 text-muted fw-normal">Adviser</dt><dd class="col-sm-9"><?= e((string) $selected['adviser_name']) ?></dd>
                <dt class="col-sm-3 text-muted fw-normal">Members</dt><dd class="col-sm-9"><?= nl2br(e((string) $selected['members_text'])) ?></dd>
                <?php if (!empty($selected['review_remarks'])): ?><dt class="col-sm-3 text-muted fw-normal">Last remarks</dt><dd class="col-sm-9"><?= e((string) $selected['review_remarks']) ?></dd><?php endif; ?>
            </dl>

            <?php if ($eligibility !== null): ?>
                <div class="alert <?= $eligibility['ok'] ? 'alert-success' : 'alert-warning' ?> py-2 small">
                    <?= $eligibility['ok']
                        ? '<strong>Ready:</strong> the group meets the requirement for the ' . e((string) $selected['defense_type']) . '.'
                        : '<strong>Not ready:</strong> ' . e($eligibility['reason']) . ' It cannot be approved until this is met.' ?>
                </div>
            <?php endif; ?>

            <?php if ($schedule): ?>
                <div class="alert alert-info py-2 small">
                    <strong>Defense schedule:</strong>
                    <?= e(date('M j, Y g:i A', strtotime((string) $schedule['defense_datetime']))) ?><?= !empty($schedule['defense_end_datetime']) ? '–' . e(date('g:i A', strtotime((string) $schedule['defense_end_datetime']))) : '' ?>
                    · <?= e((string) $schedule['venue']) ?> · Chair: <?= e((string) $schedule['panel_chair']) ?>
                </div>
            <?php endif; ?>

            <h3 class="h6 mt-3">Documents</h3>
            <?php foreach ($documents as $doc): ?>
                <div class="small mb-1"><a href="<?= e($fileUrl($doc)) ?>" target="_blank" rel="noopener"><?= e((string) $doc['original_name']) ?></a> · <?= e($docLabels[$doc['doc_type']] ?? (string) $doc['doc_type']) ?> · <?= e(date('M j, Y', strtotime((string) $doc['uploaded_at']))) ?></div>
            <?php endforeach; ?>
            <?php if (!$documents): ?><p class="small text-muted">No documents.</p><?php endif; ?>
            <?php if ($olderVersions): ?>
                <details class="small mt-2"><summary>Older versions (<?= count($olderVersions) ?>)</summary>
                    <?php foreach ($olderVersions as $doc): ?>
                        <div class="mt-1"><a href="<?= e($fileUrl($doc)) ?>" target="_blank" rel="noopener"><?= e((string) $doc['original_name']) ?></a> · <?= e($docLabels[$doc['doc_type']] ?? (string) $doc['doc_type']) ?> · replaced <?= e(date('M j, Y', strtotime((string) $doc['superseded_at']))) ?></div>
                    <?php endforeach; ?>
                </details>
            <?php endif; ?>

            <div class="d-flex flex-wrap gap-2 mt-4 align-items-start">
                <?php foreach ($actions as $key => $action):
                    if (!in_array($action['to'], $nextStatuses, true)) {
                        continue;
                    }
                    $blocked = $action['to'] === 'Approved' && $eligibility !== null && !$eligibility['ok']; ?>
                    <form method="post" class="d-flex gap-1 align-items-center">
                        <?= csrfField() ?>
                        <input type="hidden" name="panel_action" value="<?= e($key) ?>">
                        <input type="hidden" name="application_id" value="<?= (int) $selected['id'] ?>">
                        <?php if ($key === 'reject'): ?><input class="form-control form-control-sm" name="remarks" placeholder="Reason (required)" minlength="5" required style="min-width:240px"><?php endif; ?>
                        <?php if ($key === 'approve'): ?><input class="form-control form-control-sm" name="remarks" placeholder="Note (optional)" style="min-width:180px"><?php endif; ?>
                        <button class="btn btn-sm <?= e($action['class']) ?>" type="submit" <?= $blocked ? 'disabled title="The group is not ready yet"' : '' ?>><?= e($action['label']) ?></button>
                    </form>
                <?php endforeach; ?>
                <?php if ((string) $selected['status'] === 'Approved'): ?>
                    <a class="btn btn-sm btn-primary" href="<?= e(BASE_URL . '/modules/crad/pages/panel-configuration.php?' . http_build_query(['research_group_id' => (int) $selected['research_group_id'], 'defense_type' => (string) $selected['defense_type']])) ?>">Assign panel &amp; schedule</a>
                <?php elseif ((string) $selected['status'] === 'Scheduled' && !in_array('Completed', $nextStatuses, true)): ?>
                    <span class="small text-muted">You can mark it completed after the defense has ended.</span>
                <?php endif; ?>
            </div>
        </div>
    </article>
    <article class="card border-0 shadow-sm">
        <div class="card-header bg-white py-3"><strong>History</strong></div>
        <div class="card-body table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead><tr><th>When</th><th>From</th><th>To</th><th>By</th><th>Remarks</th></tr></thead>
                <tbody>
                <?php foreach ($history as $h): ?>
                    <tr><td class="text-nowrap"><?= e(date('M j, Y g:i A', strtotime((string) $h['created_at']))) ?></td><td><?= e((string) ($h['from_status'] ?: '—')) ?></td><td><?= e((string) $h['to_status']) ?></td><td><?= e((string) ($h['actor_name'] ?: '—')) ?></td><td><?= e((string) ($h['remarks'] ?: '')) ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </article>
<?php else: ?>
    <div class="card border-0 shadow-sm p-5 text-center text-muted">Select an application to review it.</div>
<?php endif; ?>
</section>
</div>
<?php require_once ROOT_PATH . '/includes/layout-end.php'; ?>
