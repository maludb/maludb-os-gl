<?php
declare(strict_types=1);
/**
 * /api/v1/journal-entries — an application token (docs/gl-application-api.md).
 * GET  ?id= | ?external_ref=: documents.view. The entry with its lines.
 * POST {external_ref, entry_date, memo, currency, post (default true), lines: [{account (code), debit | credit, description, vendor | vendor_ref, customer | customer_ref, department, site}]}: journal.write.
 *      One entry per external_ref: the same reference again answers the entry made the first time (200, created false) — unless that entry was voided or reversed, when a new one takes the reference.
 *      Posted at once unless `post` is false or the token only drafts; a refusal to post (out of balance, a closed period, a control account without its party) makes nothing — the 422 carries the ledger's sentence.
 *      Logs `journal_entry.draft` and `journal_entry.post`, source `application`.
 */
require_once dirname(__DIR__, 4) . '/app/api/application.php';
require_once dirname(__DIR__, 4) . '/app/api/present.php';
require_once dirname(__DIR__, 4) . '/app/features/journal/handler.php';
api_cors();
$method = api_method('GET', 'POST');
$app = api_application();
$pdo = db();
if ($method === 'GET') {
    api_right('documents.view');
    $id = api_named_record($pdo, 'journal_entry') ?? api_invalid(['id' => 'Say which entry: id or external_ref.']);
    api_json(['journal_entry' => api_journal_entry($pdo, $id) ?? api_error('not_found', 'Entry not found.', 404)]);
}
api_right('journal.write');
$b = api_input();
$ref = api_external_ref($b);
$errors = [];
$date = api_date($b, 'entry_date', $errors);
if ($date === null && !isset($errors['entry_date'])) {
    $errors['entry_date'] = 'Entry date is required, as YYYY-MM-DD.';
}
$currency = strtoupper(trim((string) ($b['currency'] ?? '')));
if ($currency !== '' && !preg_match('/^[A-Z]{3}$/', $currency)) {
    $errors['currency'] = 'The currency is three letters, or left out for the base.';
}
$rows = $b['lines'] ?? null;
if (!is_array($rows) || $rows === [] || !array_is_list($rows)) {
    $errors['lines'] = 'lines is a list of rows: account, debit or credit, description.';
}
if ($errors !== []) {
    api_invalid($errors);
}
$wantPost = (!array_key_exists('post', $b) || filter_var($b['post'], FILTER_VALIDATE_BOOLEAN)) && !$app['drafts_only'];
$me = $app['member_id'];
$r = api_write($pdo, static function () use ($pdo, $b, $ref, $date, $currency, $rows, $wantPost, $me): array {
    if ($ref !== null) {
        ext_ref_lock($pdo, 'journal_entry', $ref);
        $old = ext_ref_find($pdo, 'journal_entry', $ref);
        if ($old !== null) {
            $st = $pdo->prepare('SELECT status FROM journal_entries WHERE id = :id');
            $st->execute(['id' => $old]);
            $status = $st->fetchColumn();
            if ($status !== false && !in_array($status, ['void', 'reversed'], true)) {
                return ['id' => $old, 'created' => false];
            }
        }
    }
    $lines = [];
    foreach ($rows as $i => $row) {
        $row = is_array($row) ? $row : [];
        $perr = [];
        foreach (['vendor', 'customer'] as $kind) {
            $pid = api_party($pdo, $kind, $row, false, $perr);
            unset($row[$kind . '_ref'], $row[$kind . '_id']);
            if ($pid !== null) {
                $row[$kind] = $pid;
            }
        }
        if ($perr !== []) {
            throw new DomainException('Row ' . ($i + 1) . ': ' . lcfirst((string) array_values($perr)[0]));
        }
        foreach (['debit', 'credit'] as $side) {
            if (isset($row[$side]) && (is_int($row[$side]) || is_float($row[$side]))) {
                $row[$side] = number_format((float) $row[$side], 2, '.', '');
            }
        }
        $lines[] = normalize_line($pdo, $row, $i + 1);
    }
    $head = ['entry_date' => $date, 'memo' => api_text($b, 'memo', 300), 'source' => 'import'] + ($currency === '' ? [] : ['currency' => $currency]);
    $id = draft_entry($pdo, $head, $lines, $me);
    api_log($pdo, 'journal_entry.draft', 'journal_entry', $id, ['journal_entry_id' => $id, 'after' => ['entry_date' => $date, 'source' => 'import', 'lines' => count($lines), 'memo' => $head['memo'], 'external_ref' => $ref]]);
    if ($wantPost) {
        $p = post_entry($pdo, $id, $me);
        $period = $p['period_id'] === null ? null : $pdo->query('SELECT name, reopen_count FROM fiscal_periods WHERE id = ' . (int) $p['period_id'])->fetch();
        api_log($pdo, 'journal_entry.post', 'journal_entry', $id, ['journal_entry_id' => $id, 'period_id' => $p['period_id'],
            'after' => ['number' => $p['number'], 'amount' => $p['total'], 'currency' => $p['currency'], 'period' => $period['name'] ?? null, 'reopened_period' => (int) ($period['reopen_count'] ?? 0) > 0, 'entry_date' => $p['entry_date'], 'source' => 'import']]);
    }
    if ($ref !== null) {
        ext_ref_set($pdo, 'journal_entry', $ref, $id);
    }
    return ['id' => $id, 'created' => true];
});
api_json(['ok' => true, 'created' => $r['created'], 'journal_entry' => api_journal_entry($pdo, $r['id'])], $r['created'] ? 201 : 200);
