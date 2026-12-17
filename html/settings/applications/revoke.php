<?php
declare(strict_types=1);
/** POST /settings/applications/revoke.php — revoke an application token (log `application_token.revoke`; confirm). The GL admin, a person at the keyboard: not an action. The application's next call answers 401. */
require_once dirname(__DIR__, 3) . '/app/bootstrap.php';
require_once dirname(__DIR__, 3) . '/app/features/settings/applications.php';
require_post();
verify_csrf();
require_admin();
require_human();
if (is_action_authed()) {
    refuse(403, 'A person revokes an application token at the screen.');
}
$pdo = db();
$id = request_integer('token') ?? request_integer('id');
$row = $id === null ? null : find_application_token($pdo, $id);
if ($row === null || $row['revoked_at'] !== null || !revoke_application_token($pdo, $id, (int) current_member_id())) {
    refuse(404, 'Token not found.');
}
log_activity($pdo, 'application_token.revoke', 'application_token', $id, ['before' => ['application' => $row['application_key'], 'label' => $row['label']]]);
if (wants_json()) {
    respond_saved(['id' => $id, 'record_id' => $id, 'location' => '/settings/applications/']);
}
saved_go('/settings/applications/', 'applicationTokenChanged');
