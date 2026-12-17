<?php
declare(strict_types=1);
/**
 * /api/v1/bills — payables, with an application token (docs/gl-application-api.md).
 * GET  ?id= | ?external_ref=: documents.view. The bill with its lines and the entry it posted.
 * POST {external_ref, vendor | vendor_ref, vendor_invoice (the vendor's own number), bill_date, due_date, memo, approve (default false),
 *       lines: [{description, quantity, unit_price, account (code), tax_rate, item}]}: ap.write; `approve` also needs ap.approve and a token that does not only draft.
 *      One bill per external_ref (a voided bill gives its reference up). A vendor's number entered twice answers 409 with the bill it is. A bill left unapproved tells the approvers, as the screen does.
 *      Logs `bill.draft` and `bill.approve`, source `application`.
 */
require_once dirname(__DIR__, 4) . '/app/api/documents.php';
api_cors();
$method = api_method('GET', 'POST');
$app = api_application();
$pdo = db();
if ($method === 'GET') {
    api_right('documents.view');
    $id = api_named_record($pdo, 'bill') ?? api_invalid(['id' => 'Say which bill: id or external_ref.']);
    api_json(['bill' => api_document($pdo, 'bill', $id) ?? api_error('not_found', 'Bill not found.', 404)]);
}
api_right('ap.write');
$b = api_input();
$ref = api_external_ref($b);
$approve = array_key_exists('approve', $b) && filter_var($b['approve'], FILTER_VALIDATE_BOOLEAN) && !$app['drafts_only'];
if ($approve) {
    api_right('ap.approve');
}
$errors = [];
$vendorId = api_party($pdo, 'vendor', $b, true, $errors);
$billDate = api_date($b, 'bill_date', $errors) ?? date('Y-m-d');
$due = api_date($b, 'due_date', $errors);
$rows = $b['lines'] ?? null;
if (!is_array($rows) || $rows === [] || !array_is_list($rows)) {
    $errors['lines'] = 'lines is a list of rows: description, quantity, unit_price, account.';
}
if ($vendorId !== null && $errors === []) {
    $st = $pdo->prepare('SELECT archived_at IS NOT NULL FROM vendors WHERE id = :id');
    $st->execute(['id' => $vendorId]);
    if ($st->fetchColumn()) {
        $errors['vendor'] = 'That vendor is archived.';
    }
}
if ($errors === [] && $due !== null && $due < $billDate) {
    $errors['due_date'] = 'The due date cannot be before the bill date.';
}
if ($errors !== []) {
    api_invalid($errors);
}
$me = $app['member_id'];
$r = api_write($pdo, static function () use ($pdo, $b, $ref, $vendorId, $billDate, $due, $rows, $approve, $me): array {
    $old = api_live_document($pdo, 'bill', $ref);
    if ($old !== null) {
        return ['id' => $old, 'created' => false];
    }
    $defaults = bill_defaults($pdo, $vendorId, $billDate);
    $head = ['vendor_id' => $vendorId, 'vendor_ref' => api_text($b, 'vendor_invoice', 120), 'bill_date' => $billDate, 'due_date' => $due ?? $defaults['due_date'], 'currency' => $defaults['currency'],
             'memo' => api_text($b, 'memo', 1000), 'department_id' => null, 'site_id' => null, 'source' => 'import'];
    $lines = api_doc_lines($pdo, $rows, $defaults, 'expense');
    $id = draft_bill($pdo, $head, $lines, $me);
    $s = bill_state($pdo, $id);
    api_log($pdo, 'bill.draft', 'bill', $id, ap_keys($vendorId) + ['after' => ['number' => $s['number'], 'vendor_ref' => $head['vendor_ref'], 'bill_date' => $billDate, 'due_date' => $head['due_date'], 'currency' => $head['currency'],
        'lines' => count($lines), 'amount' => $s['total'], 'has_document' => false, 'external_ref' => $ref]]);
    if ($approve) {
        $a = approve_bill($pdo, $id, $me);
        api_log($pdo, 'bill.approve', 'bill', $id, ap_keys($a['vendor_id'], $a['journal_entry_id']) + ['after' => ['number' => $a['number'], 'amount' => $a['total'], 'currency' => $a['currency'], 'journal_entry_number' => $a['journal_entry_number'], 'has_document' => false]]);
    } else {
        notify_bill_awaiting($pdo, $id, (string) $s['number'], (string) $defaults['vendor']['name'], (string) $s['total'], $head['currency']);
    }
    if ($ref !== null) {
        ext_ref_set($pdo, 'bill', $ref, $id);
    }
    return ['id' => $id, 'created' => true];
});
api_json(['ok' => true, 'created' => $r['created'], 'bill' => api_document($pdo, 'bill', $r['id'])], $r['created'] ? 201 : 200);
