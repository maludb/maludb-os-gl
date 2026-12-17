<?php
declare(strict_types=1);
/**
 * POST /api/v1/journal-entries/reverse {id | external_ref, reason, date} — an application token with journal.write (docs/gl-application-api.md).
 * An application takes back only an entry it sent (one that carries its reference): a posted entry is reversed by a new entry (gl_entry_reverse; dated `date`, else the original's date, else today when
 * that period is closed), a draft is voided. The reference stays with the entry until the application sends it again. Logs `journal_entry.reverse` or `journal_entry.void`.
 */
require_once dirname(__DIR__, 4) . '/app/api/application.php';
require_once dirname(__DIR__, 4) . '/app/api/present.php';
require_once dirname(__DIR__, 4) . '/app/features/journal/handler.php';
api_cors();
api_method('POST');
$app = api_application();
api_right('journal.write');
$pdo = db();
$b = api_input();
$id = api_named_record($pdo, 'journal_entry', $b) ?? api_invalid(['id' => 'Say which entry: id or external_ref.']);
if (ext_ref_of($pdo, 'journal_entry', $id) === null) {
    api_error('forbidden', 'An application reverses only the entries it sent.', 403);
}
$errors = [];
$reason = api_text($b, 'reason', 500);
if ($reason === null) {
    $errors['reason'] = 'Say why it is taken back.';
}
$date = api_date($b, 'date', $errors);
if ($errors !== []) {
    api_invalid($errors);
}
$me = $app['member_id'];
$r = api_write($pdo, static function () use ($pdo, $id, $reason, $date, $me): array {
    $st = $pdo->prepare('SELECT e.status, e.number, e.total_debit, e.currency, p.status AS period_status FROM journal_entries e LEFT JOIN fiscal_periods p ON p.id = e.period_id WHERE e.id = :id FOR UPDATE OF e');
    $st->execute(['id' => $id]);
    $e = $st->fetch() ?: throw new DomainException('Not found.');
    if ($e['status'] === 'draft') {
        $v = void_entry($pdo, $id, $me, $reason);
        api_log($pdo, 'journal_entry.void', 'journal_entry', $id, ['journal_entry_id' => $id, 'after' => ['reason' => $reason, 'memo' => $v['memo']]]);
        return ['did' => 'voided', 'reversal' => null];
    }
    if ($e['status'] !== 'posted') {
        throw new DomainException('Entry ' . ($e['number'] ?? '#' . $id) . ' is already ' . $e['status'] . '.');
    }
    if ($date === null && $e['period_status'] === 'closed') {
        $date = date('Y-m-d');
    }
    $rev = reverse_entry($pdo, $id, $me, $reason, $date);
    api_log($pdo, 'journal_entry.reverse', 'journal_entry', $id, ['journal_entry_id' => $id, 'period_id' => $rev['period_id'],
        'after' => ['reversal_id' => $rev['journal_entry_id'], 'reversal_number' => $rev['number'], 'reason' => $reason, 'amount' => $rev['total'], 'currency' => $rev['currency']]]);
    return ['did' => 'reversed', 'reversal' => $rev['journal_entry_id']];
});
api_json(['ok' => true, 'did' => $r['did'], 'journal_entry' => api_journal_entry($pdo, $id), 'reversal' => $r['reversal'] === null ? null : api_journal_entry($pdo, $r['reversal'])]);
