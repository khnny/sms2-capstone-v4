<?php
/**
 * SMS 2 - Home summary: the profile card, a role card and the announcements card, shown on top of each
 * role's home page (smsRoleHomeUrl), in the same layout as the school SMS dashboard.
 *
 * Everything is live data: the account, smsDashStatCards() for the role card and the published
 * announcements for the role's audience. Turn it off with the setting home_summary_enabled = 0.
 */
declare(strict_types=1);

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) { http_response_code(404); exit; } // include-only file

require_once __DIR__ . '/announcements.php';

/** True when the page being rendered is the signed-in user's home page. */
function smsIsRoleHomePage(string $roleKey): bool
{
    if ($roleKey === '' || !function_exists('smsRoleHomeUrl')) {
        return false;
    }
    $home = (string) smsRoleHomeUrl($roleKey);
    $homePath = (string) parse_url($home, PHP_URL_PATH);
    $current = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
    if ($homePath === '' || $current === '' || rtrim($homePath, '/') !== rtrim($current, '/')) {
        return false;
    }
    // A home with a fixed view (research director: ?view=overview) counts only on that view.
    parse_str((string) parse_url($home, PHP_URL_QUERY), $homeQuery);
    foreach ($homeQuery as $key => $value) {
        $now = $_GET[$key] ?? null;
        if ($now !== null && (string) $now !== (string) $value) {
            return false;
        }
    }

    return true;
}

/** Renders the summary when the current page is the user's home page. Called from layout-start.php. */
function smsRenderHomeSummaryIfHome(): void
{
    if (!function_exists('getCurrentUserRoleKey') || !function_exists('getCurrentUserId')) {
        return;
    }
    $role = getCurrentUserRoleKey();
    if (function_exists('smsNormalizeRoleKey')) {
        $role = smsNormalizeRoleKey($role);
    }
    if (smsSetting('home_summary_enabled', '1') !== '1' || !smsIsRoleHomePage($role)) {
        return;
    }
    try {
        smsRenderHomeSummary($role, (int) (getCurrentUserId() ?? 0));
    } catch (Throwable $e) {
        // The summary is extra: never break the home page itself.
        error_log('Home summary failed: ' . $e->getMessage());
    }
}

function smsRenderHomeSummary(string $roleKey, int $userId): void
{
    $account = smsHomeAccount($userId);
    if ($account === null) {
        return;
    }
    $profile = smsHomeProfileCard($account);
    $roleCard = smsHomeRoleCard($account);
    $announcements = smsHomeAnnouncements($roleKey);
    // The page's own compact announcements list (communication/dashboard-announcements.php) is skipped after this.
    $GLOBALS['sms_home_summary_rendered'] = true;
    ?>
    <section class="sms-hs" aria-label="Your summary">
        <div class="sms-hs-row">
            <article class="sms-hs-card sms-hs-profile">
                <div class="sms-hs-card-body">
                    <h2 class="sms-hs-title"><?= smsIcon('user', ['aria-hidden' => 'true']) ?><?= e($profile['title']) ?></h2>
                    <dl class="sms-hs-facts">
                        <?php foreach ($profile['facts'] as $label => $value): ?>
                            <?php if ($label === ''): ?>
                                <div><dd><?= e($value) ?></dd></div>
                            <?php else: ?>
                                <div><dt><?= e($label) ?>:</dt> <dd><?= e($value !== '' ? $value : '—') ?></dd></div>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </dl>
                </div>
                <span class="sms-hs-avatar" aria-hidden="true"><?= e($profile['initials']) ?></span>
            </article>
            <article class="sms-hs-card sms-hs-role">
                <div class="sms-hs-card-body">
                    <h2 class="sms-hs-title"><?= smsIcon($roleCard['icon'], ['aria-hidden' => 'true']) ?><?= e($roleCard['title']) ?></h2>
                    <dl class="sms-hs-facts">
                        <?php foreach ($roleCard['facts'] as $label => $value): ?>
                            <div><dt><?= e($label) ?>:</dt> <dd><?= e($value !== '' ? $value : '—') ?></dd></div>
                        <?php endforeach; ?>
                    </dl>
                </div>
            </article>
        </div>
        <article class="sms-hs-card sms-hs-ann" aria-labelledby="smsHsAnnTitle">
            <div class="sms-hs-ann-head">
                <h2 class="sms-hs-title" id="smsHsAnnTitle"><?= smsIcon('bullhorn', ['aria-hidden' => 'true']) ?>Announcements</h2>
                <a class="sms-hs-more" href="<?= e(BASE_URL . '/communication/announcements.php') ?>">View all <span aria-hidden="true">→</span></a>
            </div>
            <?php if ($announcements['featured'] === null): ?>
                <p class="sms-hs-empty">No announcements for you right now.</p>
            <?php else: $featured = $announcements['featured']; ?>
                <?php if ($featured['image_url'] !== ''): ?>
                    <figure class="sms-hs-banner">
                        <img src="<?= e($featured['image_url']) ?>" alt="<?= e($featured['title']) ?>" loading="lazy" decoding="async">
                    </figure>
                <?php else: ?>
                    <div class="sms-hs-banner sms-hs-banner-text">
                        <span class="sms-hs-banner-kicker"><?= e(defined('INSTITUTION') ? (string) INSTITUTION : 'Bestlink College of the Philippines') ?></span>
                        <strong><?= e($featured['title']) ?></strong>
                    </div>
                <?php endif; ?>
                <div class="sms-hs-featured-meta">
                    <span class="sms-hs-chip"><?= e($featured['category']) ?></span>
                    <strong><?= e($featured['title']) ?></strong>
                    <time><?= e($featured['posted_at']) ?></time>
                    <?php if (trim($featured['body']) !== ''): ?><p><?= e(smsHomeExcerpt($featured['body'], 220)) ?></p><?php endif; ?>
                </div>
                <?php if ($announcements['more']): ?>
                    <ul class="sms-hs-list">
                        <?php foreach ($announcements['more'] as $item): ?>
                            <li>
                                <span class="sms-hs-chip"><?= e($item['category']) ?></span>
                                <span class="sms-hs-list-text"><strong><?= e($item['title']) ?></strong><small><?= e(smsHomeExcerpt($item['body'], 120)) ?></small></span>
                                <time><?= e($item['posted_at']) ?></time>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            <?php endif; ?>
        </article>
    </section>
    <?php
}

/** @return array<string, mixed>|null the account with its role label */
function smsHomeAccount(int $userId): ?array
{
    $pdo = db();
    if (!$pdo || $userId <= 0) {
        return null;
    }
    $stmt = $pdo->prepare(
        'SELECT u.id, u.username, u.email, u.full_name, u.role_key, u.student_id, COALESCE(NULLIF(r.label, \'\'), u.role_key) AS role_label
           FROM `sms2_users` u LEFT JOIN `sms2_roles` r ON r.role_key = u.role_key
          WHERE u.id = ? LIMIT 1'
    );
    $stmt->execute([$userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row ?: null;
}

function smsHomeInitials(string $name): string
{
    $parts = preg_split('/\s+/', trim(preg_replace('/^(dr|mr|mrs|ms|prof|engr)\.?\s+/i', '', $name) ?? $name)) ?: [];
    $first = $parts[0] ?? '';
    $last = count($parts) > 1 ? $parts[count($parts) - 1] : '';

    return strtoupper(mb_substr($first, 0, 1) . mb_substr($last, 0, 1)) ?: '?';
}

function smsHomeExcerpt(string $text, int $width): string
{
    $text = trim(preg_replace('/\s+/', ' ', $text) ?? $text);
    return function_exists('mb_strimwidth') ? mb_strimwidth($text, 0, $width, '…') : substr($text, 0, $width);
}

/** @return array{title: string, initials: string, facts: array<string, string>} */
function smsHomeProfileCard(array $account): array
{
    $name = trim((string) $account['full_name']) !== '' ? (string) $account['full_name'] : (string) $account['username'];
    $base = ['title' => $name, 'initials' => smsHomeInitials($name)];

    if ((string) $account['role_key'] === 'student') {
        require_once ROOT_PATH . '/modules/student-portal/includes/student-profile.php';
        $p = studentPortalLoadProfile(db(), (int) $account['id'], (string) ($account['student_id'] ?? ''), $name, (string) $account['email']);
        return $base + ['facts' => [
            'Course' => (string) ($p['program'] ?? ''),
            'Admission Type' => (string) ($p['standing'] ?? ''),
            'Student ID' => (string) ($p['student_id'] ?? $account['student_id'] ?? ''),
            '' => trim((string) ($p['year_level'] ?? '') . ' College'),
        ]];
    }

    $facts = ['Role' => (string) $account['role_label']];
    require_once ROOT_PATH . '/includes/faculty-directory.php';
    if (smsFacultyIsFacultyRole((string) $account['role_key'])) {
        $faculty = smsFacultyProfileForUser(db(), (int) $account['id']);
        $department = trim((string) ($faculty['department'] ?? '')) ?: trim((string) ($faculty['college'] ?? ''));
        if ($department !== '') {
            $facts['Department'] = $department;
        }
        if (trim((string) ($faculty['degree_title'] ?? '')) !== '') {
            $facts['Degree'] = (string) $faculty['degree_title'];
        }
    }
    $facts['Username'] = (string) $account['username'];
    require_once ROOT_PATH . '/includes/security-workflow.php';
    $facts['Email'] = smsMaskEmail((string) $account['email']);

    return $base + ['facts' => $facts];
}

/** @return array{title: string, icon: string, facts: array<string, string>} */
function smsHomeRoleCard(array $account): array
{
    $role = (string) $account['role_key'];
    $userId = (int) $account['id'];

    if ($role === 'student') {
        $adviser = '';
        $section = '';
        try {
            require_once ROOT_PATH . '/modules/student-portal/includes/student-profile.php';
            $p = studentPortalLoadProfile(db(), $userId, (string) ($account['student_id'] ?? ''), (string) $account['full_name'], (string) $account['email']);
            $section = (string) ($p['section'] ?? '');
            require_once ROOT_PATH . '/modules/crad/includes/chapter-evaluation-workflow.php';
            $crad = cradDb();
            $group = $crad instanceof PDO ? chapterRegisteredStudentGroup($crad) : null;
            $adviser = (string) ($group['adviser_name'] ?? $group['adviser'] ?? '');
        } catch (Throwable $e) {
            error_log('Home summary adviser lookup failed: ' . $e->getMessage());
        }
        return ['title' => 'ADVISER', 'icon' => 'user', 'facts' => ['Name' => $adviser !== '' ? $adviser : 'For assignment', 'My Section' => $section]];
    }

    $facts = [];
    $next = smsHomeNextDefense($role, $userId);
    if ($next !== null) {
        $facts['Next defense'] = $next;
    }
    require_once ROOT_PATH . '/includes/dashboard-metrics.php';
    foreach (array_slice(smsDashStatCards($role), 0, $next !== null ? 2 : 3) as $card) {
        $facts[(string) $card['label']] = (string) $card['value'];
    }
    if ($facts === []) {
        $facts['Role'] = (string) $account['role_label'];
    }

    return ['title' => strtoupper((string) $account['role_label']), 'icon' => 'id-badge', 'facts' => $facts];
}

/** "Dec 9, 2026 9:00 AM · Room 301 · RG-01" for the next defense of a panel member or adviser, or null. */
function smsHomeNextDefense(string $role, int $userId): ?string
{
    if (!in_array($role, ['panel', 'adviser', 'department_chair'], true) || $userId <= 0) {
        return null;
    }
    try {
        $crad = function_exists('cradDb') ? cradDb() : db();
        if (!$crad instanceof PDO) {
            return null;
        }
        $sql = $role === 'adviser'
            ? "SELECT rds.defense_datetime, rds.venue, rds.group_number
                 FROM `crad_research_defense_schedules` rds
                 JOIN `crad_research_adviser_assignments` aa ON aa.research_group_id = rds.research_group_id
                WHERE aa.adviser_user_id = ? AND aa.assignment_status IN ('Assigned', 'Confirmed')
                  AND rds.defense_datetime >= NOW() AND LOWER(rds.status) IN ('scheduled', 'finalized', 'final')
                ORDER BY rds.defense_datetime ASC LIMIT 1"
            : "SELECT rds.defense_datetime, rds.venue, rds.group_number
                 FROM `crad_research_panel_assignments` rpa
                 JOIN `crad_research_defense_schedules` rds ON rds.id = rpa.defense_schedule_id
                WHERE rpa.panel_user_id = ? AND rpa.assignment_status = 'Assigned'
                  AND rds.defense_datetime >= NOW() AND LOWER(rds.status) IN ('scheduled', 'finalized', 'final')
                ORDER BY rds.defense_datetime ASC LIMIT 1";
        $stmt = $crad->prepare($sql);
        $stmt->execute([$userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return 'None scheduled';
        }
        return trim(date('M j, Y g:i A', strtotime((string) $row['defense_datetime'])) . ' · ' . (string) $row['venue'] . ' · ' . (string) $row['group_number'], ' ·');
    } catch (Throwable $e) {
        return null;
    }
}

/** @return array{featured: array<string, mixed>|null, more: list<array<string, mixed>>} */
function smsHomeAnnouncements(string $roleKey): array
{
    $rows = smsAnnouncementPublicRows(smsAnnouncementFetch(true, 10, $roleKey));
    if ($rows === []) {
        return ['featured' => null, 'more' => []];
    }
    // The newest announcement with a banner leads; otherwise the newest one.
    $featuredIndex = 0;
    foreach ($rows as $i => $row) {
        if ($row['image_url'] !== '') {
            $featuredIndex = $i;
            break;
        }
    }
    $featured = $rows[$featuredIndex];
    unset($rows[$featuredIndex]);

    return ['featured' => $featured, 'more' => array_slice(array_values($rows), 0, 3)];
}
