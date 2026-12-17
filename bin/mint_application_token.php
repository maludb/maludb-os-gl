<?php
declare(strict_types=1);

/**
 * Mint an application token (db/021; the Applications screen under Settings does the same).
 *   php bin/mint_application_token.php --application cidery --member 1 [--label "Cidery"] [--rights journal.write,ap.write,…] [--drafts-only] [--expires YYYY-MM-DD]
 * --member is the accountable person: the application's writes are theirs, and it can do no more than they may. Prints the raw token ONCE.
 */
if (PHP_SAPI !== 'cli') { fwrite(STDERR, "CLI only.\n"); exit(1); }
require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/app/features/settings/applications.php';

$opts = getopt('', ['application:', 'member:', 'label:', 'rights:', 'drafts-only', 'expires:']);
$key = trim((string) ($opts['application'] ?? ''));
$memberId = (int) ($opts['member'] ?? 0);
if ($key === '' || $memberId < 1) {
    fwrite(STDERR, "Usage: php bin/mint_application_token.php --application <key> --member <id> [--label \"…\"] [--rights a,b] [--drafts-only] [--expires YYYY-MM-DD]\n  rights: " . implode(', ', APPLICATION_TOKEN_RIGHTS) . "\n  default: " . implode(', ', APPLICATION_TOKEN_DEFAULT_RIGHTS) . "\n");
    exit(1);
}
$pdo = db();
$member = find_member_by_id($pdo, $memberId);
if ($member === null || $member['member_kind'] !== 'human') { fwrite(STDERR, "Member {$memberId} is not a person in the mirror.\n"); exit(1); }
$rights = isset($opts['rights']) ? array_values(array_filter(array_map('trim', explode(',', (string) $opts['rights'])))) : APPLICATION_TOKEN_DEFAULT_RIGHTS;
try {
    $t = mint_application_token($pdo, $key, trim((string) ($opts['label'] ?? ucfirst($key))), $memberId, $rights, isset($opts['drafts-only']), isset($opts['expires']) ? (string) $opts['expires'] : null, $memberId);
} catch (DomainException $e) { fwrite(STDERR, $e->getMessage() . "\n"); exit(1); }
catch (PDOException $e) { fwrite(STDERR, db_message($e, 'The token could not be minted.') . "\n"); exit(1); }
log_activity($pdo, 'application_token.mint', 'application_token', $t['id'], ['actor_member_id' => $memberId, 'after' => ['application' => $key, 'label' => $t['label'], 'rights' => $rights, 'drafts_only' => isset($opts['drafts-only'])]]);
echo "Application token for {$key} (\"{$t['label']}\"), answering to {$member['display_name']} — shown once:\n\n  {$t['raw']}\n\n  rights: " . implode(', ', $rights) . (isset($opts['drafts-only']) ? "\n  drafts only" : '') . "\n  " . 'http://127.0.0.1:' . env('APP_INTERNAL_PORT', '8184') . "/api/v1/\n";
