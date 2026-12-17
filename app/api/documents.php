<?php
declare(strict_types=1);

/**
 * Bills (payables) and invoices (receivables) through the application API: the screens' own writes (draft_bill, approve_bill, draft_invoice, issue_invoice) and log rows.
 * One document per external_ref; a voided document gives its reference up to the next one sent.
 */
require_once __DIR__ . '/application.php';
require_once __DIR__ . '/present.php';
require_once dirname(__DIR__) . '/features/bills/handler.php';

/** The live document a reference already names, or null (none, or void). */
function api_live_document(PDO $pdo, string $type, ?string $ref): ?int
{
    if ($ref === null) {
        return null;
    }
    ext_ref_lock($pdo, $type, $ref);
    $old = ext_ref_find($pdo, $type, $ref);
    if ($old === null) {
        return null;
    }
    $st = $pdo->prepare('SELECT status FROM ' . ($type === 'bill' ? 'bills' : 'invoices') . ' WHERE id = :id');
    $st->execute(['id' => $old]);
    $status = $st->fetchColumn();
    return $status === false || $status === 'void' ? null : $old;
}

/**
 * A document's lines: description, quantity, unit_price, account (a code), tax_rate, item. A bill's line may also clear a liability that is not a control account
 * (goods received not invoiced): the application accrued the cost at receipt and the vendor's bill settles the accrual.
 */
function api_doc_lines(PDO $pdo, array $rows, array $defaults, string $side): array
{
    $lines = [];
    foreach ($rows as $n => $row) {
        $row = is_array($row) ? $row : [];
        foreach (['quantity', 'unit_price'] as $k) {
            if (isset($row[$k]) && (is_int($row[$k]) || is_float($row[$k]))) {
                $row[$k] = (string) $row[$k];
            }
        }
        $clearing = null;
        if ($side === 'expense' && isset($row['account']) && is_scalar($row['account']) && trim((string) $row['account']) !== '') {
            $st = $pdo->prepare("SELECT id FROM accounts WHERE code = :c AND archived_at IS NULL AND account_type = 'liability' AND NOT is_control");
            $st->execute(['c' => trim((string) $row['account'])]);
            $clearing = $st->fetchColumn();
            if ($clearing !== false) {
                unset($row['account']);
            } else {
                $clearing = null;
            }
        }
        $l = normalize_doc_line($pdo, $row, $n + 1, $defaults, $side);
        if ($clearing !== null) {
            $l['account_id'] = $l['income_account_id'] = (int) $clearing;
        }
        $lines[] = $l;
    }
    return $lines;
}
