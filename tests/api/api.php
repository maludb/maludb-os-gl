<?php
/**
 * The application API's proof (docs/gl-application-api.md): tokens, rights, external references, vendors, customers, journal entries, bills, invoices.
 * Run through tests/api/run.sh. Everything made is named "SMOKE …". The owner (1) is the accountable person of every token.
 */
require dirname(__DIR__) . '/phase3/slice5/lib.php';

/** A token row minted as the CLI mints it; answers the raw value. */
function mk_token(string $app, array $rights, bool $draftsOnly = false, int $member = 1, ?string $expires = null): string
{
    $raw = 'glapp_' . bin2hex(random_bytes(24));
    q('INSERT INTO application_tokens (application_key, label, token_hash, token_hint, member_id, rights, drafts_only, expires_at, created_by) VALUES (:a, :l, :h, :hint, :m, :r, :d, :x, 1)',
      ['a' => $app, 'l' => 'SMOKE ' . $app, 'h' => hash('sha256', $raw), 'hint' => substr($raw, -4), 'm' => $member, 'r' => '{' . implode(',', $rights) . '}', 'd' => $draftsOnly ? 't' : 'f', 'x' => $expires]);
    return $raw;
}
/** One API call: [status, decoded body]. */
function api(string $method, string $path, ?string $token, ?array $json = null, array $o = []): array
{
    $r = req($method, '/api/v1/' . $path, $o + ['headers' => $token === null ? [] : ['Authorization: Bearer ' . $token]] + ($json === null ? [] : ['json' => $json]));
    return [$r['code'], json_decode($r['body'], true) ?? ['_raw' => $r['body']]];
}
function err(array $b): string { return (string) ($b['error']['message'] ?? ''); }

ap_fixture();                                                                  // the fiscal year 2026, a bank, a tax rate
$full = mk_token('cidery', ['parties.view', 'documents.view', 'journal.write', 'ap.write', 'ar.write']);
$approver = mk_token('cidery', ['parties.view', 'documents.view', 'ap.write', 'ap.approve']);
$reader = mk_token('reports', ['parties.view', 'documents.view']);
$drafter = mk_token('hr', ['documents.view', 'journal.write', 'ap.write', 'ar.write', 'parties.view'], true);
$other = mk_token('reservations', ['parties.view', 'documents.view', 'journal.write', 'ap.write', 'ar.write']);

// ---- the door ---------------------------------------------------------------------------------------------------
[$c, $b] = api('GET', 'whoami', null);
ok($c === 401 && ($b['error']['code'] ?? '') === 'unauthorized', 'no token: 401');
[$c] = api('GET', 'whoami', 'glapp_' . str_repeat('0', 48));
ok($c === 401, 'an unknown token: 401');
[$c] = api('GET', 'vendors', 'mcp_' . str_repeat('0', 48));
ok($c === 401, 'a personal mcp token is not an application token: 401');
[$c, $b] = api('GET', 'whoami', $full);
ok($c === 200 && $b['application'] === 'cidery' && in_array('journal.write', $b['rights'], true) && $b['drafts_only'] === false && $b['ledger']['base_currency'] === 'USD', 'whoami names the application, its rights and the base currency');
ok((int) one("SELECT use_count FROM application_tokens WHERE token_hash = :h", ['h' => hash('sha256', $full)]) === 1 && one("SELECT last_used_at IS NOT NULL FROM application_tokens WHERE token_hash = :h", ['h' => hash('sha256', $full)]), 'the token is stamped as used');
[$j] = sign_on(27);
[$c, $b] = api('GET', 'whoami', $full, null, ['jar' => $j]);
ok($c === 400, 'a token with a browser session riding along is refused: 400');
ok(req('GET', '/', ['jar' => $j])['code'] === 200, '… and the session is left alone');
[$c, $b] = api('POST', 'whoami', $full, []);
ok($c === 405, 'the wrong method: 405');
$threw = false;
try { mk_token('cidery', ['settings.manage']); } catch (PDOException $e) { $threw = str_contains($e->getMessage(), 'never runs the ledger'); }
ok($threw, 'the database refuses a token that would run the ledger');
$threw = false;
try { mk_token('cidery', ['made.up']); } catch (PDOException $e) { $threw = str_contains($e->getMessage(), 'no right called'); }
ok($threw, 'the database refuses a right it does not know');

// ---- the chart --------------------------------------------------------------------------------------------------
[$c, $b] = api('GET', 'accounts', $full);
ok($c === 200 && count($b['accounts']) > 10 && isset($b['accounts'][0]['code'], $b['accounts'][0]['type']), 'the chart is listed');
[$c, $b] = api('GET', 'accounts?code=2000', $full);
ok($c === 200 && $b['account']['is_control'] === true && $b['account']['type'] === 'liability', 'one account by code (2000 is the payable control)');
[$c] = api('GET', 'accounts?code=9999', $full);
ok($c === 404, 'an unknown code: 404');

// ---- vendors ----------------------------------------------------------------------------------------------------
[$c, $b] = api('POST', 'vendors', $full, ['external_ref' => 'supplier:12', 'name' => 'SMOKE Orchard Supply', 'email' => 'AP@Orchard.invalid', 'phone' => '555-0100', 'terms_days' => 30, 'remit_address' => '1 Orchard Rd']);
$v1 = (int) ($b['vendor']['id'] ?? 0);
ok($c === 201 && $b['created'] === true && $v1 > 0 && $b['vendor']['external_ref'] === 'supplier:12' && $b['vendor']['email'] === 'ap@orchard.invalid' && $b['vendor']['terms_days'] === 30, 'a vendor is made (201) with its reference');
[$c, $b] = api('POST', 'vendors', $full, ['external_ref' => 'supplier:12', 'name' => 'SMOKE Orchard Supply', 'email' => 'ap@orchard.invalid', 'phone' => '555-0100', 'terms_days' => 30, 'remit_address' => '1 Orchard Rd']);
ok($c === 200 && $b['created'] === false && $b['matched'] === 'external_ref' && (int) $b['vendor']['id'] === $v1 && (int) one("SELECT count(*) FROM vendors WHERE name = 'SMOKE Orchard Supply'") === 1, 'the same call again makes nothing new (200)');
ok((int) one("SELECT count(*) FROM activity_log WHERE action = 'vendor.save' AND entity_id = :v", ['v' => $v1]) === 1, '… and logs nothing when nothing changed');
[$c, $b] = api('POST', 'vendors', $full, ['external_ref' => 'supplier:12', 'phone' => '555-0199']);
ok($c === 200 && $b['vendor']['phone'] === '555-0199' && $b['vendor']['name'] === 'SMOKE Orchard Supply' && $b['vendor']['terms_days'] === 30, 'a field sent changes; a field left out stays');                // (a contact field's change is not a log row: the log carries those by presence only)
$log = q("SELECT source, actor_member_id, after FROM activity_log WHERE action = 'vendor.save' AND entity_id = :v ORDER BY id", ['v' => $v1]);
ok(count($log) === 1 && $log[0]['source'] === 'application' && (int) $log[0]['actor_member_id'] === 1 && json_decode($log[0]['after'], true)['application'] === 'cidery', 'the log says the application did it, as its accountable person');
ok(!str_contains((string) $log[0]['after'], 'orchard.invalid'), '… and never carries the address');
$hand = mk_vendor('SMOKE Hand Entered');
[$c, $b] = api('POST', 'vendors', $full, ['external_ref' => 'supplier:13', 'name' => 'smoke hand entered', 'tax_id' => '12-345']);
ok($c === 200 && $b['matched'] === 'name' && (int) $b['vendor']['id'] === $hand && $b['created'] === false, 'a new reference with a name already here adopts that vendor');
[$c, $b] = api('POST', 'vendors', $full, ['external_ref' => 'supplier:14', 'name' => 'SMOKE Orchard Supply']);
ok($c === 409 && (int) ($b['error']['record_id'] ?? 0) === $v1, 'a second reference for a vendor already referenced: 409 naming it');
[$c, $b] = api('POST', 'vendors', $full, ['name' => 'SMOKE Orchard Supply']);
ok($c === 409, 'no reference and a taken name: 409');
[$c, $b] = api('POST', 'vendors', $full, ['external_ref' => 'supplier:15', 'name' => 'SMOKE Bad Mail', 'email' => 'nope', 'expense_account' => '4000']);
ok($c === 422 && isset($b['error']['fields']['email'], $b['error']['fields']['expense_account']) && one("SELECT count(*) FROM vendors WHERE name = 'SMOKE Bad Mail'") == 0, 'a bad address and an income account for expenses: 422 with both fields, nothing made');
[$c, $b] = api('POST', 'vendors', $full, ['external_ref' => 'bad ref!', 'name' => 'SMOKE X']);
ok($c === 422, 'a reference with spaces: 422');
[$c, $b] = api('POST', 'vendors', $full, ['external_ref' => 'supplier:16', 'name' => 'SMOKE Cannery', 'expense_account' => '6200', 'pay_method' => 'ach']);
$v2 = (int) $b['vendor']['id'];
ok($c === 201 && $b['vendor']['expense_account'] === '6200' && $b['vendor']['pay_method'] === 'ach', 'an expense account by code and a pay method');
[$c, $b] = api('GET', 'vendors?external_ref=supplier:12', $full);
ok($c === 200 && (int) $b['vendor']['id'] === $v1 && $b['vendor']['phone'] === '555-0199', 'a vendor read by the caller\'s reference');
[$c, $b] = api('GET', 'vendors?external_ref=supplier:12', $other);
ok($c === 404, 'another application\'s reference means nothing to this one: 404');
[$c, $b] = api('GET', 'vendors?id=' . $v1, $reader);
ok($c === 200 && !array_key_exists('email', $b['vendor']) && $b['vendor']['external_ref'] === null, 'a token without ap.write reads the vendor without its contact details');
[$c, $b] = api('GET', 'vendors?q=orchard', $full);
ok($c === 200 && count($b['vendors']) === 1 && (int) $b['vendors'][0]['id'] === $v1, 'the list searches by name');
[$c, $b] = api('POST', 'vendors', $reader, ['external_ref' => 'x:1', 'name' => 'SMOKE Nope']);
ok($c === 403 && ($b['error']['right'] ?? '') === 'ap.write', 'a token without ap.write cannot make a vendor: 403');
[$c, $b] = api('POST', 'vendors', $full, ['external_ref' => 'supplier:16', 'archived' => true]);
ok($c === 200 && $b['vendor']['archived'] === true, 'archived: true archives it');
[$c, $b] = api('POST', 'vendors', $full, ['external_ref' => 'supplier:16', 'archived' => false]);
ok($c === 200 && $b['vendor']['archived'] === false, 'archived: false restores it');

// ---- customers --------------------------------------------------------------------------------------------------
[$c, $b] = api('POST', 'customers', $full, ['external_ref' => 'customer:7', 'name' => 'SMOKE Tap Room', 'email' => 'pay@taproom.invalid', 'billing_address' => '9 High St', 'terms_days' => 15, 'income_account' => '4000']);
$c1 = (int) ($b['customer']['id'] ?? 0);
ok($c === 201 && $c1 > 0 && $b['customer']['income_account'] === '4000' && $b['customer']['terms_days'] === 15, 'a customer is made (201)');
[$c, $b] = api('POST', 'customers', $full, ['external_ref' => 'customer:7', 'name' => 'SMOKE Tap Room Ltd']);
ok($c === 200 && $b['customer']['name'] === 'SMOKE Tap Room Ltd' && $b['customer']['billing_address'] === '9 High St' && (int) one("SELECT count(*) FROM customers WHERE name LIKE 'SMOKE Tap Room%'") === 1, 'a rename through the same reference changes the one customer');
[$c, $b] = api('GET', 'customers?external_ref=customer:7', $full);
ok($c === 200 && (int) $b['customer']['id'] === $c1, 'a customer read by reference');
[$c, $b] = api('POST', 'customers', $approver, ['external_ref' => 'customer:8', 'name' => 'SMOKE No']);
ok($c === 403, 'a token without ar.write cannot make a customer: 403');
ok(one("SELECT source FROM activity_log WHERE action = 'customer.save' AND entity_id = :c ORDER BY id LIMIT 1", ['c' => $c1]) === 'application', 'customer.save is logged as the application\'s');

// ---- journal entries --------------------------------------------------------------------------------------------
$lines = [['account' => '1400', 'debit' => 1250.5, 'description' => 'Apples received'], ['account' => '2200', 'credit' => '1,250.50', 'description' => 'Goods received not invoiced']];
[$c, $b] = api('POST', 'journal-entries', $full, ['external_ref' => 'receipt:340', 'entry_date' => '2026-03-10', 'memo' => 'SMOKE receipt 340', 'lines' => $lines]);
$e1 = (int) ($b['journal_entry']['id'] ?? 0);
ok($c === 201 && $b['journal_entry']['status'] === 'posted' && str_starts_with((string) $b['journal_entry']['number'], 'JE-') && $b['journal_entry']['total'] === '1250.50' && count($b['journal_entry']['lines']) === 2 && $b['journal_entry']['source'] === 'import', 'an entry is made and posted (201)' . ($c === 201 ? '' : ' — ' . err($b)));
[$c, $b] = api('POST', 'journal-entries', $full, ['external_ref' => 'receipt:340', 'entry_date' => '2026-03-10', 'memo' => 'SMOKE receipt 340', 'lines' => $lines]);
ok($c === 200 && $b['created'] === false && (int) $b['journal_entry']['id'] === $e1 && (int) one("SELECT count(*) FROM journal_entries WHERE memo = 'SMOKE receipt 340'") === 1, 'the same reference again answers the first entry; nothing posts twice');
$n = (int) one('SELECT count(*) FROM journal_entries');
[$c, $b] = api('POST', 'journal-entries', $full, ['external_ref' => 'receipt:341', 'entry_date' => '2026-03-10', 'lines' => [['account' => '1400', 'debit' => 100], ['account' => '2200', 'credit' => 90]]]);
ok($c === 422 && str_contains(err($b), 'does not balance') && (int) one('SELECT count(*) FROM journal_entries') === $n && one("SELECT count(*) FROM external_refs WHERE external_ref = 'receipt:341'") == 0, 'out of balance: 422 in the ledger\'s words, nothing made');
[$c, $b] = api('POST', 'journal-entries', $full, ['external_ref' => 'receipt:341', 'entry_date' => '2026-03-10', 'lines' => [['account' => '1400', 'debit' => 100], ['account' => '8888', 'credit' => 100]]]);
ok($c === 422 && ($b['error']['fields']['row'] ?? 0) === 2, 'an unknown account: 422 naming the row');
[$c, $b] = api('POST', 'journal-entries', $full, ['external_ref' => 'receipt:341', 'entry_date' => '2031-03-10', 'lines' => [['account' => '1400', 'debit' => 100], ['account' => '2200', 'credit' => 100]]]);
ok($c === 422 && str_contains(err($b), 'No fiscal period') && (int) one('SELECT count(*) FROM journal_entries') === $n, 'a date no fiscal period covers: 422, nothing made');
[$c, $b] = api('POST', 'journal-entries', $full, ['external_ref' => 'receipt:341', 'entry_date' => '10/03/2026', 'lines' => []]);
ok($c === 422 && isset($b['error']['fields']['entry_date'], $b['error']['fields']['lines']), 'a bad date and no lines: 422 with both fields');
[$c, $b] = api('POST', 'journal-entries', $full, ['external_ref' => 'bill:9', 'entry_date' => '2026-03-11', 'lines' => [['account' => '2200', 'debit' => 50], ['account' => '2000', 'credit' => 50]]]);
ok($c === 422 && str_contains(err($b), 'control account'), 'a payable line without its vendor: 422');
[$c, $b] = api('POST', 'journal-entries', $full, ['external_ref' => 'bill:9', 'entry_date' => '2026-03-11', 'lines' => [['account' => '2200', 'debit' => 50], ['account' => '2000', 'credit' => 50, 'vendor_ref' => 'supplier:12']]]);
ok($c === 201 && (int) $b['journal_entry']['lines'][1]['vendor_id'] === $v1, 'the vendor named by the caller\'s reference');
[$c, $b] = api('POST', 'journal-entries', $full, ['external_ref' => 'bill:10', 'entry_date' => '2026-03-11', 'lines' => [['account' => '2200', 'debit' => 50], ['account' => '2000', 'credit' => 50, 'vendor_ref' => 'supplier:999']]]);
ok($c === 422 && str_contains(err($b), 'supplier:999'), 'a vendor reference never sent: 422 saying to send the vendor first');
[$c, $b] = api('POST', 'journal-entries', $full, ['external_ref' => 'draft:1', 'entry_date' => '2026-03-12', 'post' => false, 'lines' => [['account' => '1400', 'debit' => 10], ['account' => '2200', 'credit' => 10]]]);
$d1 = (int) ($b['journal_entry']['id'] ?? 0);
ok($c === 201 && $b['journal_entry']['status'] === 'draft' && $b['journal_entry']['number'] === null, 'post: false leaves a draft');
[$c, $b] = api('POST', 'journal-entries', $drafter, ['external_ref' => 'payroll:1', 'entry_date' => '2026-03-12', 'lines' => [['account' => '6200', 'debit' => 10], ['account' => '2200', 'credit' => 10]]]);
ok($c === 201 && $b['journal_entry']['status'] === 'draft', 'a drafts-only token drafts whatever it asks');
[$c, $b] = api('GET', 'journal-entries?external_ref=receipt:340', $full);
ok($c === 200 && (int) $b['journal_entry']['id'] === $e1 && $b['journal_entry']['lines'][0]['account'] === '1400', 'an entry read by reference, with its lines');
[$c, $b] = api('POST', 'journal-entries', $reader, ['entry_date' => '2026-03-12', 'lines' => $lines]);
ok($c === 403, 'a token without journal.write: 403');
ok(balance_of('1400', '2026-12-31') === '1250.50', 'the inventory balance is what was posted');

// take it back
[$c, $b] = api('POST', 'journal-entries/reverse', $full, ['external_ref' => 'receipt:340']);
ok($c === 422 && isset($b['error']['fields']['reason']), 'a reversal needs a reason: 422');
[$c, $b] = api('POST', 'journal-entries/reverse', $other, ['id' => $e1, 'reason' => 'SMOKE not mine']);
ok($c === 403, 'an application reverses only what it sent: 403');
[$c, $b] = api('POST', 'journal-entries/reverse', $full, ['external_ref' => 'receipt:340', 'reason' => 'SMOKE receipt reversed']);
ok($c === 200 && $b['did'] === 'reversed' && $b['journal_entry']['status'] === 'reversed' && $b['reversal']['status'] === 'posted' && (int) $b['reversal']['reversal_of'] === $e1, 'a posted entry is reversed by a new entry');
ok(balance_of('1400', '2026-12-31') === '0.00', '… and the balance is back to nothing');
[$c, $b] = api('POST', 'journal-entries/reverse', $full, ['external_ref' => 'receipt:340', 'reason' => 'SMOKE twice']);
ok($c === 422 && str_contains(err($b), 'already reversed'), 'reversing it twice: 422');
[$c, $b] = api('POST', 'journal-entries', $full, ['external_ref' => 'receipt:340', 'entry_date' => '2026-03-15', 'memo' => 'SMOKE receipt 340 again', 'lines' => $lines]);
ok($c === 201 && (int) $b['journal_entry']['id'] !== $e1 && $b['journal_entry']['status'] === 'posted', 'the reference of a reversed entry takes a new entry');
[$c, $b] = api('POST', 'journal-entries/reverse', $full, ['id' => $d1, 'reason' => 'SMOKE not needed']);
ok($c === 200 && $b['did'] === 'voided' && $b['journal_entry']['status'] === 'void', 'a draft is voided');
ok((int) one("SELECT count(*) FROM activity_log WHERE source = 'application' AND action IN ('journal_entry.post', 'journal_entry.reverse', 'journal_entry.void')") >= 4, 'posts, the reversal and the void are logged as the application\'s');

// ---- bills ------------------------------------------------------------------------------------------------------
$bl = [['description' => 'SMOKE apples, 10 bins', 'quantity' => 10, 'unit_price' => 125.05, 'account' => '2200'], ['description' => 'SMOKE freight', 'quantity' => 1, 'unit_price' => '80', 'account' => '6200']];
[$c, $b] = api('POST', 'bills', $full, ['external_ref' => 'vendor-invoice:55', 'vendor_ref' => 'supplier:12', 'vendor_invoice' => 'INV-881', 'bill_date' => '2026-03-12', 'memo' => 'SMOKE bill', 'lines' => $bl]);
$b1 = (int) ($b['bill']['id'] ?? 0);
ok($c === 201 && $b['bill']['status'] === 'draft' && $b['bill']['total'] === '1330.50' && $b['bill']['due_date'] === '2026-04-11' && (int) $b['bill']['vendor']['id'] === $v1 && $b['bill']['lines'][0]['account'] === '2200', 'a bill is entered awaiting approval: the vendor by reference, due by its terms, a line clearing the accrual' . ($c === 201 ? '' : ' — ' . err($b)));
[$c, $b] = api('POST', 'bills', $full, ['external_ref' => 'vendor-invoice:55', 'vendor_ref' => 'supplier:12', 'vendor_invoice' => 'INV-881', 'lines' => $bl]);
ok($c === 200 && $b['created'] === false && (int) $b['bill']['id'] === $b1, 'the same reference again answers the first bill');
[$c, $b] = api('POST', 'bills', $full, ['external_ref' => 'vendor-invoice:56', 'vendor_ref' => 'supplier:12', 'vendor_invoice' => 'inv-881', 'lines' => $bl]);
ok($c === 409 && (int) ($b['error']['record_id'] ?? 0) === $b1, 'the vendor\'s own number entered twice: 409 naming the bill');
[$c, $b] = api('POST', 'bills', $full, ['external_ref' => 'vendor-invoice:57', 'vendor_ref' => 'supplier:12', 'approve' => true, 'lines' => $bl]);
ok($c === 403 && ($b['error']['right'] ?? '') === 'ap.approve', 'approve without ap.approve: 403');
[$c, $b] = api('POST', 'bills', $approver, ['external_ref' => 'vendor-invoice:57', 'vendor' => $v2, 'vendor_invoice' => 'C-1', 'bill_date' => '2026-03-13', 'approve' => true, 'lines' => [['description' => 'SMOKE cans', 'quantity' => 2, 'unit_price' => 50]]]);
ok($c === 201 && $b['bill']['status'] === 'approved' && $b['bill']['journal_entry']['number'] !== null && $b['bill']['lines'][0]['account'] === '6200', 'a token with ap.approve enters and approves; the line takes the vendor\'s account' . ($c === 201 ? '' : ' — ' . err($b)));
[$c, $b] = api('POST', 'bills', $full, ['external_ref' => 'vendor-invoice:58', 'vendor_ref' => 'supplier:12', 'lines' => [['description' => 'SMOKE x', 'quantity' => 1, 'unit_price' => 5, 'account' => '2000']]]);
ok($c === 422, 'a line on the payable control account itself: 422');
[$c, $b] = api('GET', 'bills?external_ref=vendor-invoice:55', $full);
ok($c === 200 && $b['bill']['vendor_invoice'] === 'INV-881' && $b['bill']['vendor']['external_ref'] === 'supplier:12', 'a bill read by reference');
ok((int) one("SELECT count(*) FROM notifications WHERE kind = 'bill_awaiting' AND record_id = :b", ['b' => $b1]) > 0, 'the approvers are told a bill awaits');

// ---- invoices ---------------------------------------------------------------------------------------------------
$il = [['description' => 'SMOKE dry cider, 20 cases', 'quantity' => 20, 'unit_price' => 48, 'account' => '4000', 'tax_rate' => '']];
[$c, $b] = api('POST', 'invoices', $full, ['external_ref' => 'order:900', 'customer_ref' => 'customer:7', 'reference' => 'SO-900', 'issue_date' => '2026-03-14', 'issue' => true, 'lines' => $il]);
$i1 = (int) ($b['invoice']['id'] ?? 0);
ok($c === 201 && $b['invoice']['status'] === 'issued' && $b['invoice']['number'] !== null && $b['invoice']['total'] === '960.00' && $b['invoice']['due_date'] === '2026-03-29' && $b['invoice']['journal_entry']['number'] !== null, 'an invoice is drafted, issued and posted; due by the customer\'s terms' . ($c === 201 ? '' : ' — ' . err($b)));
[$c, $b] = api('POST', 'invoices', $full, ['external_ref' => 'order:900', 'customer_ref' => 'customer:7', 'issue' => true, 'lines' => $il]);
ok($c === 200 && (int) $b['invoice']['id'] === $i1 && (int) one("SELECT count(*) FROM invoices WHERE reference = 'SO-900'") === 1, 'the same reference again answers the first invoice');
[$c, $b] = api('POST', 'invoices', $drafter, ['external_ref' => 'order:1', 'customer' => $c1, 'issue' => true, 'lines' => $il]);
ok($c === 201 && $b['invoice']['status'] === 'draft' && $b['invoice']['number'] === null, 'a drafts-only token leaves the invoice a draft');
[$c, $b] = api('POST', 'invoices', $full, ['external_ref' => 'order:901', 'customer_ref' => 'customer:404', 'lines' => $il]);
ok($c === 422 && isset($b['error']['fields']['customer_ref']), 'a customer never sent: 422');
[$c, $b] = api('POST', 'invoices', $full, ['external_ref' => 'order:902', 'customer_ref' => 'customer:7', 'lines' => [['description' => 'SMOKE y', 'quantity' => 1, 'unit_price' => 5, 'account' => '6200']]]);
ok($c === 422, 'an expense account on an invoice line: 422');
[$c, $b] = api('GET', 'invoices?id=' . $i1, $reader);
ok($c === 200 && $b['invoice']['reference'] === 'SO-900', 'an invoice read by id with a read-only token');
ok(balance_of('1200', '2026-12-31') === '960.00', 'the receivable control carries the invoice');

// ---- the Applications screen (the GL admin, a person) -----------------------------------------------------------------
$owner = as_member(1);
$r = req('GET', '/settings/applications/', ['jar' => $owner]);
ok($r['code'] === 200 && str_contains($r['body'], 'id="application-token-form"') && str_contains($r['body'], 'SMOKE cidery') && !str_contains($r['body'], 'glapp_'), 'the admin sees the tokens and the form; no token value is on the page');
ok(req('GET', '/settings/applications/', ['jar' => as_member(27)])['code'] === 403, 'the Bookkeeper does not: 403');
[$c, $b] = act($owner, '/settings/applications/mint.php', ['application' => 'inventory', 'label' => 'SMOKE Inventory', 'rights' => ['parties.view', 'ap.write'], 'drafts_only' => '1']);
$minted = (string) ($b['token'] ?? '');
ok($c === 200 && str_starts_with($minted, 'glapp_') && strlen($minted) === 54, 'the admin mints a token; its value is answered once');
[$c, $b] = api('GET', 'whoami', $minted);
ok($c === 200 && $b['application'] === 'inventory' && $b['rights'] === ['parties.view', 'ap.write'] && $b['drafts_only'] === true, 'the minted token works and carries what was chosen');
$row = q("SELECT * FROM application_tokens WHERE application_key = 'inventory'")[0];
ok($row['token_hash'] === hash('sha256', $minted) && $row['token_hint'] === substr($minted, -4) && (int) $row['member_id'] === 1, 'only the hash is stored; the admin is the accountable person');
ok(one("SELECT after::text FROM activity_log WHERE action = 'application_token.mint' ORDER BY id DESC LIMIT 1") !== false && !str_contains((string) one("SELECT after::text FROM activity_log WHERE action = 'application_token.mint' ORDER BY id DESC LIMIT 1"), 'glapp_'), 'the mint is logged without the value');
[$c, $b] = act($owner, '/settings/applications/mint.php', ['application' => 'inventory', 'label' => 'SMOKE bad', 'rights' => ['settings.manage']]);
ok($c === 422, 'a right that runs the ledger cannot be given: 422');
[$c, $b] = act($owner, '/settings/applications/mint.php', ['application' => 'Bad Key', 'label' => 'SMOKE bad', 'rights' => ['parties.view']]);
ok($c === 422, 'an application key with spaces: 422');
[$c, $b] = act(as_member(28), '/settings/applications/mint.php', ['application' => 'inventory', 'label' => 'SMOKE Carl', 'rights' => ['parties.view']]);
ok($c === 403, 'the Controller cannot mint: 403');
[$tok, $relay] = run_token(40, 9001);
[$c, $b] = act_token('/settings/applications/mint.php', ['application' => 'inventory', 'label' => 'SMOKE agent', 'rights' => 'parties.view'], ['X-Action-Token: ' . $tok, 'X-Action-Relay: ' . $relay]);
ok($c >= 400 && (int) one("SELECT count(*) FROM application_tokens WHERE label = 'SMOKE agent'") === 0, 'an agent cannot mint');
[$c, $b] = act($owner, '/settings/applications/revoke.php', ['token' => $row['id']]);
ok($c === 200 && api('GET', 'whoami', $minted)[0] === 401, 'revoked at the screen: the token\'s next call is 401');
[$c, $b] = act($owner, '/settings/applications/revoke.php', ['token' => $row['id']]);
ok($c === 404, 'revoking it twice: 404');

// ---- a token's end ----------------------------------------------------------------------------------------------
q('UPDATE application_tokens SET revoked_at = now(), revoked_by = 1 WHERE token_hash = :h', ['h' => hash('sha256', $other)]);
[$c] = api('GET', 'whoami', $other);
ok($c === 401, 'a revoked token: 401');
$threw = false;
try { q('UPDATE application_tokens SET revoked_at = NULL WHERE token_hash = :h', ['h' => hash('sha256', $other)]); } catch (PDOException $e) { $threw = true; }
ok($threw, 'a revoked token stays revoked');
$old = mk_token('cidery', ['parties.view'], false, 1, '2020-01-01');
[$c] = api('GET', 'whoami', $old);
ok($c === 401, 'an expired token: 401');
$beas = mk_token('cidery', ['parties.view', 'ap.write', 'ap.approve'], false, 27);
[$c, $b] = api('POST', 'bills', $beas, ['external_ref' => 'vendor-invoice:60', 'vendor' => $v2, 'approve' => true, 'lines' => [['description' => 'SMOKE z', 'quantity' => 1, 'unit_price' => 5]]]);
ok($c === 403 && str_contains(err($b), 'answers to'), 'a token can do no more than its accountable person: the Bookkeeper\'s token cannot approve');
q("UPDATE members SET status = 'inactive' WHERE id = 27");
[$c] = api('GET', 'whoami', $beas);
ok($c === 401, 'the accountable person deactivated: the token is shut');
q("UPDATE members SET status = 'active' WHERE id = 27");
ok(one("SELECT count(*) FROM activity_log WHERE after::text LIKE '%glapp_%'") == 0, 'no token value is in the activity log');
finish();
