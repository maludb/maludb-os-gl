<?php
declare(strict_types=1);

/** Application tokens (db/021): the GL admin mints one per application of the suite that writes the books; shown once, stored hashed, revoked not deleted. */

/** The rights a token may carry, in the catalogue's order (the guard in db/021 refuses the ones that run the ledger). */
const APPLICATION_TOKEN_RIGHTS = ['parties.view', 'documents.view', 'reports.view', 'journal.write', 'ap.write', 'ap.approve', 'ar.write', 'attachments.write', 'bank.write', 'exports.download'];
/** What a new token is given unless the admin chooses: vendors, customers, bills, invoices and the journal; never bill approval. */
const APPLICATION_TOKEN_DEFAULT_RIGHTS = ['parties.view', 'documents.view', 'journal.write', 'ap.write', 'ar.write'];

function find_application_tokens(PDO $pdo): array
{
    return array_map('application_token_cast', $pdo->query('SELECT t.id, t.application_key, t.label, t.token_hint, t.member_id, m.display_name AS member_name, t.rights, t.drafts_only, t.last_used_at, t.last_used_ip, t.use_count, t.expires_at, t.revoked_at, t.created_at,
                                (SELECT count(*) FROM external_refs r WHERE r.application_key = t.application_key) AS records
                           FROM application_tokens t JOIN members m ON m.id = t.member_id ORDER BY t.revoked_at NULLS FIRST, t.application_key, t.created_at DESC')->fetchAll());
}

function find_application_token(PDO $pdo, int $id): ?array
{
    $st = $pdo->prepare('SELECT t.id, t.application_key, t.label, t.token_hint, t.member_id, m.display_name AS member_name, t.rights, t.drafts_only, t.last_used_at, t.last_used_ip, t.use_count, t.expires_at, t.revoked_at, t.created_at, 0 AS records
                           FROM application_tokens t JOIN members m ON m.id = t.member_id WHERE t.id = :id');
    $st->execute(['id' => $id]);
    $r = $st->fetch();
    return $r === false ? null : application_token_cast($r);
}

function application_token_cast(array $t): array
{
    foreach (['id', 'member_id', 'use_count', 'records'] as $k) {
        $t[$k] = (int) $t[$k];
    }
    $t['rights'] = pg_text_array((string) $t['rights']);
    $t['drafts_only'] = (bool) $t['drafts_only'];
    return $t;
}

/**
 * Mint: `glapp_` + 48 hex, stored hashed. $memberId is the accountable person (the writes are theirs). Answers ['id', 'raw', 'label', 'application_key'] — the raw value's only appearance.
 * Throws DomainException in words; the database's guard refuses an unknown right or one that runs the ledger.
 */
function mint_application_token(PDO $pdo, string $applicationKey, string $label, int $memberId, array $rights, bool $draftsOnly, ?string $expiresOn, int $by): array
{
    if (!preg_match('/^[a-z][a-z0-9_]{1,39}$/', $applicationKey)) {
        throw new DomainException('The application is its key in the suite: lower-case letters, digits and _ (cidery, hr, reservations).');
    }
    $label = trim($label);
    if ($label === '' || mb_strlen($label) > 80) {
        throw new DomainException('A label is required (up to 80 characters) — what will use this token.');
    }
    $rights = array_values(array_unique($rights));
    if ($rights === []) {
        throw new DomainException('Choose at least one thing the application may do.');
    }
    foreach ($rights as $r) {
        if (!in_array($r, APPLICATION_TOKEN_RIGHTS, true)) {
            throw new DomainException('An application token cannot carry ' . $r . '.');
        }
    }
    if ($expiresOn !== null && $expiresOn <= date('Y-m-d')) {
        throw new DomainException('The expiry is a date after today, or empty for a token that lasts until it is revoked.');
    }
    $raw = 'glapp_' . bin2hex(random_bytes(24));
    $st = $pdo->prepare('INSERT INTO application_tokens (application_key, label, token_hash, token_hint, member_id, rights, drafts_only, expires_at, created_by) VALUES (:a, :l, :h, :hint, :m, :r, :d, :x, :by) RETURNING id');
    $st->execute(['a' => $applicationKey, 'l' => $label, 'h' => hash('sha256', $raw), 'hint' => substr($raw, -4), 'm' => $memberId, 'r' => pg_array_literal($rights), 'd' => $draftsOnly ? 't' : 'f',
                  'x' => $expiresOn === null ? null : $expiresOn . ' 23:59:59+00', 'by' => $by]);
    return ['id' => (int) $st->fetchColumn(), 'raw' => $raw, 'label' => $label, 'application_key' => $applicationKey];
}

/** Revoke a live token. False when there is none such. */
function revoke_application_token(PDO $pdo, int $id, int $by): bool
{
    $st = $pdo->prepare('UPDATE application_tokens SET revoked_at = now(), revoked_by = :by WHERE id = :id AND revoked_at IS NULL RETURNING id');
    $st->execute(['id' => $id, 'by' => $by]);
    return $st->fetchColumn() !== false;
}
