<?php
/**
 * SMS 2 – Serve an announcement PNG to a signed-in user who may see that announcement.
 * Same rule as the dashboard card and the API (smsAnnouncementVisibleTo): published, scheduled, not
 * expired, and for "all" or the user's role. Admins see every image.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once ROOT_PATH . '/includes/announcements.php';
require_once ROOT_PATH . '/includes/uploads.php';

requireAuth();

$id = (int) ($_GET['id'] ?? 0);
if ($id < 1) {
    http_response_code(400);
    exit('Invalid request.');
}

$role = getCurrentUserRoleKey();
if (function_exists('smsNormalizeRoleKey')) {
    $role = smsNormalizeRoleKey($role);
}
$image = smsAnnouncementVisibleImage($id, $role, smsIsGrantedAdminRole($role));
if ($image === null) {
    http_response_code(404);
    exit('Image not found.');
}

header('ETag: ' . $image['etag']);
header('Cache-Control: private, max-age=300');
header('X-Content-Type-Options: nosniff');
if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $image['etag']) {
    http_response_code(304);
    exit;
}
header('Content-Type: image/png');
header('Content-Length: ' . (string) filesize($image['path']));
header('Content-Disposition: inline; filename="announcement.png"');
readfile($image['path']);
exit;
