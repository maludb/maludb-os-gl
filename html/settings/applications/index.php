<?php
declare(strict_types=1);
/** /settings/applications/ — the application tokens (screen `applications`; db/021): which applications of the suite write the books, what each may do, when it last called. The GL admin, people only. */
require_once dirname(__DIR__, 3) . '/app/bootstrap.php';
require_once dirname(__DIR__, 3) . '/app/features/settings/applications.php';
require_admin();
require_human();
$pdo = db();
$rows = find_application_tokens($pdo);
log_screen_view($pdo, 'applications');
if (wants_json()) {
    respond_screen(['tokens' => array_map(static fn (array $t): array => ['id' => $t['id'], 'application' => $t['application_key'], 'label' => $t['label'], 'ends_with' => $t['token_hint'], 'answers_to' => $t['member_name'], 'rights' => $t['rights'],
        'drafts_only' => $t['drafts_only'], 'last_used_at' => json_ts($t['last_used_at']), 'calls' => $t['use_count'], 'expires_at' => json_ts($t['expires_at']), 'revoked_at' => json_ts($t['revoked_at']), 'records' => $t['records']], $rows),
        'api_url' => 'http://127.0.0.1:' . env('APP_INTERNAL_PORT', '8184') . '/api/v1/']);
}
$raw = $_SESSION['minted_application_token'] ?? null;
unset($_SESSION['minted_application_token']);
$rights = $pdo->query('SELECT right_key, description FROM gl_rights ORDER BY sort_order')->fetchAll(PDO::FETCH_KEY_PAIR);
render_screen('Applications', view('settings/applications.php', ['rows' => $rows, 'raw' => $raw, 'tz' => member_timezone(), 'rights' => array_intersect_key($rights, array_flip(APPLICATION_TOKEN_RIGHTS)),
    'me' => current_member(), 'apiUrl' => 'http://127.0.0.1:' . env('APP_INTERNAL_PORT', '8184') . '/api/v1/']),
    ['activeNav' => 'applications', 'screen' => 'applications', 'entity' => 'application_token']);
