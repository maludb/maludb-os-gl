<?php
declare(strict_types=1);
/**
 * POST /settings/applications/mint.php — mint an application token (log `application_token.mint`: the application, label and rights, never the value). The GL admin, a person at the keyboard:
 * not an action — no agent mints a door into the books. The admin who mints it is the accountable person; the value is shown once on the next screen.
 */
require_once dirname(__DIR__, 3) . '/app/bootstrap.php';
require_once dirname(__DIR__, 3) . '/app/features/settings/applications.php';
require_post();
verify_csrf();
require_admin();
require_human();
if (is_action_authed()) {
    refuse(403, 'A person mints an application token at the screen.');
}
$pdo = db();
$me = (int) current_member_id();
$expires = request_date('expires_on');
if ($expires === false) {
    refuse(422, 'The expiry is YYYY-MM-DD, or empty.');
}
$rights = request_list('rights') ?? [];
$minted = gl_guard($pdo, static fn (): array => mint_application_token($pdo, strtolower(request_string('application')), request_string('label'), $me, $rights, request_bool('drafts_only'), $expires, $me));
log_activity($pdo, 'application_token.mint', 'application_token', $minted['id'], ['after' => ['application' => $minted['application_key'], 'label' => $minted['label'], 'rights' => $rights, 'drafts_only' => request_bool('drafts_only'), 'expires_on' => $expires]]);
if (wants_json()) {
    respond_saved(['id' => $minted['id'], 'record_id' => $minted['id'], 'token' => $minted['raw'], 'location' => '/settings/applications/#application-token-row-' . $minted['id']]);   // the value, once
}
$_SESSION['minted_application_token'] = $minted;
saved_go('/settings/applications/', 'applicationTokenChanged');
