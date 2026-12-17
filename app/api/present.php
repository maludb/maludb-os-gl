<?php
declare(strict_types=1);

/** What the application API answers for each record: the base row in plain keys, the caller's own reference, where a person opens it. */

function api_vendor(PDO $pdo, int $id): ?array
{
    $st = $pdo->prepare("SELECT v.id, v.name, v.legal_name, v.kind, v.email::text AS email, v.phone, v.remit_address, v.tax_id, v.terms_days, v.currency, a.code AS expense_account, v.pay_method, v.notes,
                                v.archived_at IS NOT NULL AS archived, v.created_at, v.updated_at
                           FROM vendors v LEFT JOIN accounts a ON a.id = v.expense_account_id WHERE v.id = :id");
    $st->execute(['id' => $id]);
    $r = $st->fetch();
    if ($r === false) {
        return null;
    }
    if (!api_has_right('ap.write')) {                          // contact details only to a token that keeps the payables
        foreach (['email', 'phone', 'remit_address', 'tax_id', 'notes'] as $k) {
            unset($r[$k]);
        }
    }
    return api_party_shape($pdo, 'vendor', $r);
}

function api_customer(PDO $pdo, int $id): ?array
{
    $st = $pdo->prepare("SELECT c.id, c.name, c.legal_name, c.email::text AS email, c.phone, c.billing_address, c.shipping_address, c.tax_id, c.terms_days, c.currency, a.code AS income_account, c.notes,
                                c.archived_at IS NOT NULL AS archived, c.created_at, c.updated_at
                           FROM customers c LEFT JOIN accounts a ON a.id = c.income_account_id WHERE c.id = :id");
    $st->execute(['id' => $id]);
    $r = $st->fetch();
    if ($r === false) {
        return null;
    }
    if (!api_has_right('ar.write')) {
        foreach (['email', 'phone', 'billing_address', 'shipping_address', 'tax_id', 'notes'] as $k) {
            unset($r[$k]);
        }
    }
    return api_party_shape($pdo, 'customer', $r);
}

function api_party_shape(PDO $pdo, string $kind, array $r): array
{
    $r['id'] = (int) $r['id'];
    $r['terms_days'] = $r['terms_days'] === null ? null : (int) $r['terms_days'];
    $r['currency'] = $r['currency'] === null ? null : trim((string) $r['currency']);
    $r['archived'] = (bool) $r['archived'];
    $r['created_at'] = json_ts($r['created_at']);
    $r['updated_at'] = json_ts($r['updated_at']);
    $r['external_ref'] = ext_ref_of($pdo, $kind, $r['id']);
    $r['url'] = api_record_url($kind, $r['id']);
    return $r;
}

function api_journal_entry(PDO $pdo, int $id): ?array
{
    $st = $pdo->prepare("SELECT e.id, e.number, e.status, e.entry_date, e.memo, e.source, e.currency, e.total_debit, e.total_credit, p.name AS period, e.reversal_of, e.reversed_by, e.posted_at, e.created_at,
                                (SELECT COALESCE(sum(l.debit), 0) FROM journal_lines l WHERE l.entry_id = e.id) AS debits,
                                (SELECT COALESCE(sum(l.credit), 0) FROM journal_lines l WHERE l.entry_id = e.id) AS credits
                           FROM journal_entries e LEFT JOIN fiscal_periods p ON p.id = e.period_id WHERE e.id = :id");
    $st->execute(['id' => $id]);
    $e = $st->fetch();
    if ($e === false) {
        return null;
    }
    $l = $pdo->prepare('SELECT l.line_no, a.code AS account, a.name AS account_name, l.description, l.debit, l.credit, l.vendor_id, l.customer_id, l.department_id, l.site_id
                          FROM journal_lines l JOIN accounts a ON a.id = l.account_id WHERE l.entry_id = :id ORDER BY l.line_no');
    $l->execute(['id' => $id]);
    $lines = array_map(static function (array $x): array {
        foreach (['line_no', 'vendor_id', 'customer_id', 'department_id', 'site_id'] as $k) {
            $x[$k] = $x[$k] === null ? null : (int) $x[$k];
        }
        return $x;
    }, $l->fetchAll());
    return ['id' => (int) $e['id'], 'number' => $e['number'], 'status' => $e['status'], 'entry_date' => $e['entry_date'], 'memo' => $e['memo'], 'source' => $e['source'], 'currency' => trim((string) $e['currency']),
            'total' => $e['status'] === 'draft' ? $e['debits'] : $e['total_debit'], 'debits' => $e['debits'], 'credits' => $e['credits'], 'period' => $e['period'],
            'reversal_of' => $e['reversal_of'] === null ? null : (int) $e['reversal_of'], 'reversed_by' => $e['reversed_by'] === null ? null : (int) $e['reversed_by'],
            'posted_at' => json_ts($e['posted_at']), 'created_at' => json_ts($e['created_at']), 'lines' => $lines,
            'external_ref' => ext_ref_of($pdo, 'journal_entry', (int) $e['id']), 'url' => api_record_url('journal_entry', (int) $e['id'])];
}

/** A bill or an invoice: the head, the money, the lines, the entry it posted. */
function api_document(PDO $pdo, string $type, int $id): ?array
{
    $bill = $type === 'bill';
    $st = $pdo->prepare($bill
        ? 'SELECT d.id, d.number, d.status, d.vendor_id AS party_id, v.name AS party_name, d.vendor_ref AS reference, d.bill_date AS doc_date, d.due_date, d.currency, d.memo, d.subtotal, d.tax_total, d.total, d.balance_due, d.journal_entry_id, d.created_at
             FROM bills d JOIN vendors v ON v.id = d.vendor_id WHERE d.id = :id'
        : 'SELECT d.id, d.number, d.status, d.customer_id AS party_id, c.name AS party_name, d.reference, d.issue_date AS doc_date, d.due_date, d.currency, d.memo, d.subtotal, d.tax_total, d.total, d.balance_due, d.journal_entry_id, d.created_at
             FROM invoices d JOIN customers c ON c.id = d.customer_id WHERE d.id = :id');
    $st->execute(['id' => $id]);
    $d = $st->fetch();
    if ($d === false) {
        return null;
    }
    $l = $pdo->prepare($bill
        ? 'SELECT l.sort_order AS line_no, l.description, l.quantity, l.unit_price, l.line_total, a.code AS account FROM bill_lines l LEFT JOIN accounts a ON a.id = l.expense_account_id WHERE l.bill_id = :id ORDER BY l.sort_order, l.id'
        : 'SELECT l.sort_order AS line_no, l.description, l.quantity, l.unit_price, l.line_total, a.code AS account FROM invoice_lines l LEFT JOIN accounts a ON a.id = l.income_account_id WHERE l.invoice_id = :id ORDER BY l.sort_order, l.id');
    $l->execute(['id' => $id]);
    $je = null;
    if ($d['journal_entry_id'] !== null) {
        $n = $pdo->prepare('SELECT number FROM journal_entries WHERE id = :e');
        $n->execute(['e' => $d['journal_entry_id']]);
        $je = ['id' => (int) $d['journal_entry_id'], 'number' => $n->fetchColumn() ?: null];
    }
    $party = $bill ? 'vendor' : 'customer';
    return ['id' => (int) $d['id'], 'number' => $d['number'], 'status' => $d['status'], $party => ['id' => (int) $d['party_id'], 'name' => $d['party_name'], 'external_ref' => ext_ref_of($pdo, $party, (int) $d['party_id'])],
            ($bill ? 'vendor_invoice' : 'reference') => $d['reference'], ($bill ? 'bill_date' : 'issue_date') => $d['doc_date'], 'due_date' => $d['due_date'], 'currency' => trim((string) $d['currency']), 'memo' => $d['memo'],
            'subtotal' => $d['subtotal'], 'tax_total' => $d['tax_total'], 'total' => $d['total'], 'balance_due' => $d['balance_due'], 'journal_entry' => $je,
            'lines' => array_map(static function (array $x): array { $x['line_no'] = (int) $x['line_no']; return $x; }, $l->fetchAll()),
            'created_at' => json_ts($d['created_at']), 'external_ref' => ext_ref_of($pdo, $type, (int) $d['id']), 'url' => api_record_url($type, (int) $d['id'])];
}
