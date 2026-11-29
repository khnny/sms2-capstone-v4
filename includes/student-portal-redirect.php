<?php
/**
 * Students are not allowed in SMS 2 / CRAD: they do every research step in
 * the standalone Student Portal (STUDENT_PORTAL_URL).
 *
 * When STUDENT_PORTAL_URL is set and a student account is signed in to SMS 2
 * (password login, 2FA, SSO or an old session), the session is ended and the
 * student is shown a notice on the SMS 2 login page that the account is not
 * allowed here, with a link to the Student Portal. AJAX, JSON and POST
 * requests get a 403 instead. Officers, advisers, panels and coordinators are
 * not affected, nor is the API (the portal signs students in through it).
 * With STUDENT_PORTAL_URL empty, the old in-SMS 2 student pages keep working.
 */
declare(strict_types=1);

/** True when a student account must not use SMS 2 (the Student Portal is configured). */
function smsStudentBlockedFromSms2(string $roleKey): bool
{
    $portal = defined('STUDENT_PORTAL_URL') ? (string) STUDENT_PORTAL_URL : '';
    return $portal !== '' && $roleKey === 'student';
}

/** Notice shown to a student account in SMS 2. */
function smsStudentNotAllowedMessage(): string
{
    return 'This is a student account. Student accounts are not allowed in CRAD. Please sign in to the Student Portal instead.';
}

/** Called on every signed-in SMS 2 page (requireLogin). Ends a student session with a notice. */
function smsBlockStudentFromSms2(): void
{
    if (!smsStudentBlockedFromSms2(getCurrentUserRoleKey())) {
        return;
    }
    $isApiRequest = ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET'
        || strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest'
        || str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');

    logout();

    if ($isApiRequest) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'success' => false,
            'error' => 'student_not_allowed',
            'message' => smsStudentNotAllowedMessage(),
            'portal_url' => (string) STUDENT_PORTAL_URL,
        ]);
        exit;
    }
    header('Location: ' . BASE_URL . '/login/login.php?student_portal=1');
    exit;
}
