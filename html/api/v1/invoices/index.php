<?php
declare(strict_types=1);
/**
 * /api/v1/invoices — receivables, with an application token (docs/gl-application-api.md).
 * GET  ?id= | ?external_ref=: documents.view. The invoice with its lines and the entry it posted.
 * POST {external_ref, customer | customer_ref, reference (the caller's order number, shown on the invoice), issue_date, due_date, memo, terms_text, issue (default false),
 *       lines: [{description, quantity, unit_price, account (an income code), tax_rate, item}]}: ar.write; `issue` needs a token that does not only draft.
 *      One invoice per external_ref (a voided invoice gives its reference up). Issuing numbers it (gapless) and posts it; nothing is sent to the customer from here.
 *      Logs `invoice.draft` and `invoice.issue`, source `application`.
 */
require_once dirname(__DIR__, 4) . '/app/api/documents.php';
api_cors();
$method = api_method('GET', 'POST');
$app = api_application();
$pdo = db();
if ($method === 'GET') {
    api_right('documents.view');
    $id = api_named_record($pdo, 'invoice') ?? api_invalid(['id' => 'Say which invoice: id or external_ref.']);
    api_json(['invoice' => api_document($pdo, 'invoice', $id) ?? api_error('not_found', 'Invoice not found.', 404)]);
}
api_right('ar.write');
$b = api_input();
$ref = api_external_ref($b);
$issueNow = array_key_exists('issue', $b) && filter_var($b['issue'], FILTER_VALIDATE_BOOLEAN) && !$app['drafts_only'];
$errors = [];
$customerId = api_party($pdo, 'customer', $b, true, $errors);
$issueDate = api_date($b, 'issue_date', $errors) ?? date('Y-m-d');
$due = api_date($b, 'due_date', $errors);
$rows = $b['lines'] ?? null;
if (!is_array($rows) || $rows === [] || !array_is_list($rows)) {
    $errors['lines'] = 'lines is a list of rows: description, quantity, unit_price, account.';
}
if ($customerId !== null && $errors === []) {
    $st = $pdo->prepare('SELECT archived_at IS NOT NULL FROM customers WHERE id = :id');
    $st->execute(['id' => $customerId]);
    if ($st->fetchColumn()) {
        $errors['customer'] = 'That customer is archived.';
    }
}
if ($errors === [] && $due !== null && $due < $issueDate) {
    $errors['due_date'] = 'The due date cannot be before the issue date.';
}
if ($errors !== []) {
    api_invalid($errors);
}
$me = $app['member_id'];
$r = api_write($pdo, static function () use ($pdo, $b, $ref, $customerId, $issueDate, $due, $rows, $issueNow, $me): array {
    $old = api_live_document($pdo, 'invoice', $ref);
    if ($old !== null) {
        return ['id' => $old, 'created' => false];
    }
    $defaults = invoice_defaults($pdo, $customerId, $issueDate);
    $head = ['customer_id' => $customerId, 'issue_date' => $issueDate, 'due_date' => $due ?? $defaults['due_date'], 'currency' => $defaults['currency'], 'reference' => api_text($b, 'reference', 120), 'memo' => api_text($b, 'memo', 1000),
             'terms_text' => api_text($b, 'terms_text', 1000), 'department_id' => null, 'site_id' => null];
    $lines = api_doc_lines($pdo, $rows, $defaults, 'income');
    $id = draft_invoice($pdo, $head, $lines, $me);
    api_log($pdo, 'invoice.draft', 'invoice', $id, audit_keys($customerId) + ['after' => ['issue_date' => $issueDate, 'due_date' => $head['due_date'], 'currency' => $head['currency'], 'lines' => count($lines), 'customer_id' => $customerId, 'external_ref' => $ref]]);
    if ($issueNow) {
        $i = issue_invoice($pdo, $id, $me);
        api_log($pdo, 'invoice.issue', 'invoice', $id, audit_keys($i['customer_id'], $i['journal_entry_id']) + ['after' => ['number' => $i['number'], 'amount' => $i['total'], 'currency' => $i['currency'], 'journal_entry_number' => $i['journal_entry_number']]]);
    }
    if ($ref !== null) {
        ext_ref_set($pdo, 'invoice', $ref, $id);
    }
    return ['id' => $id, 'created' => true];
});
api_json(['ok' => true, 'created' => $r['created'], 'invoice' => api_document($pdo, 'invoice', $r['id'])], $r['created'] ? 201 : 200);
