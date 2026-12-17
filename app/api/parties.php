<?php
declare(strict_types=1);

/**
 * Vendors and customers through the application API: one upsert each, keyed by the caller's `external_ref`.
 *   · a reference this application sent before → that record is changed (a field left out stays as it was);
 *   · a new reference whose name matches a live record here → that record is adopted (the ledger keeps one vendor per name);
 *   · otherwise a new record.
 * The writes are the screens' own (save_vendor, save_customer, the archive verbs) and are logged as they log them.
 */
require_once __DIR__ . '/application.php';
require_once __DIR__ . '/present.php';
require_once dirname(__DIR__) . '/features/bills/handler.php';          // the payables' and receivables' queries and writes

const API_PARTY = [
    'vendor'   => ['right' => 'ap.write', 'table' => 'vendors', 'state' => 'vendor_state', 'log' => 'vendor_log_state', 'save' => 'save_vendor', 'archive' => 'archive_vendor', 'key' => 'vendor_id',
                   'account' => ['expense_account', 'expense_account_id', ['expense', 'asset']], 'texts' => ['legal_name' => 200, 'phone' => 60, 'remit_address' => 500, 'tax_id' => 60, 'notes' => 2000]],
    'customer' => ['right' => 'ar.write', 'table' => 'customers', 'state' => 'customer_state', 'log' => 'customer_log_state', 'save' => 'save_customer', 'archive' => 'archive_customer', 'key' => 'customer_id',
                   'account' => ['income_account', 'income_account_id', ['income']], 'texts' => ['legal_name' => 200, 'phone' => 60, 'billing_address' => 500, 'shipping_address' => 500, 'tax_id' => 60, 'notes' => 2000]],
];

/** The whole endpoint: GET one or a page, POST an upsert. */
function api_party_endpoint(string $kind): never
{
    api_cors();
    $method = api_method('GET', 'POST');
    api_application();
    $pdo = db();
    $present = 'api_' . $kind;
    if ($method === 'GET') {
        api_right('parties.view');
        $id = api_named_record($pdo, $kind);
        if ($id !== null) {
            api_json([$kind => $present($pdo, $id) ?? api_error('not_found', ucfirst($kind) . ' not found.', 404)]);
        }
        [$limit, $offset] = api_page();
        $where = [];
        $args = [];
        if (empty($_GET['include_archived'])) {
            $where[] = 'archived_at IS NULL';
        }
        if (trim((string) ($_GET['q'] ?? '')) !== '') {
            $where[] = '(name ILIKE :q OR legal_name ILIKE :q)';
            $args['q'] = '%' . str_replace(['%', '_'], ['\\%', '\\_'], mb_substr(trim((string) $_GET['q']), 0, 80)) . '%';
        }
        $st = $pdo->prepare('SELECT id FROM ' . API_PARTY[$kind]['table'] . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where)) . ' ORDER BY lower(name), id LIMIT ' . $limit . ' OFFSET ' . $offset);
        $st->execute($args);
        api_json([$kind . 's' => array_map(static fn ($id) => $present($pdo, (int) $id), $st->fetchAll(PDO::FETCH_COLUMN)), 'limit' => $limit, 'offset' => $offset]);
    }
    $r = api_party_upsert($pdo, $kind, api_input());
    api_json(['ok' => true, 'created' => $r['created'], 'matched' => $r['matched'], $kind => $present($pdo, $r['id'])] + ($r['warnings'] === [] ? [] : ['warnings' => $r['warnings']]), $r['created'] ? 201 : 200);
}

/** Answers ['id', 'created', 'matched' (null | id | external_ref | name), 'warnings' => []]. */
function api_party_upsert(PDO $pdo, string $kind, array $b): array
{
    $cfg = API_PARTY[$kind];
    api_right($cfg['right']);
    $ref = api_external_ref($b);
    $me = api_application()['member_id'];
    return api_write($pdo, static function () use ($pdo, $kind, $cfg, $b, $ref, $me): array {
        if ($ref !== null) {
            ext_ref_lock($pdo, $kind, $ref);
        }
        $id = null;
        $matched = null;
        $cur = null;
        if (($b['id'] ?? '') !== '' && ($b['id'] ?? null) !== null) {
            if (filter_var($b['id'], FILTER_VALIDATE_INT) === false) {
                throw new DomainException('The id is a whole number.');
            }
            $id = (int) $b['id'];
            $cur = $cfg['state']($pdo, $id) ?? throw new DomainException('Not found.');
            $matched = 'id';
        } elseif ($ref !== null && ($found = ext_ref_find($pdo, $kind, $ref)) !== null && ($cur = $cfg['state']($pdo, $found)) !== null) {
            $id = $found;
            $matched = 'external_ref';
        }
        $name = api_text($b, 'name', 120, $cur['name'] ?? null);
        if ($name === null) {
            throw new DomainException('Give the ' . $kind . ' a name.');
        }
        if ($cur === null) {                                    // the ledger keeps one live party per name: a new reference with a known name adopts it
            $st = $pdo->prepare('SELECT id FROM ' . $cfg['table'] . ' WHERE lower(name) = lower(:n) AND archived_at IS NULL');
            $st->execute(['n' => $name]);
            $same = $st->fetchColumn();
            if ($same !== false) {
                $other = ext_ref_of($pdo, $kind, (int) $same);
                if ($ref === null || ($other !== null && $other !== $ref)) {
                    throw new DomainException('A ' . $kind . ' named ' . $name . ' exists' . ($other !== null ? ' under your reference ' . $other : '') . '.|' . (int) $same);
                }
                $id = (int) $same;
                $cur = $cfg['state']($pdo, $id);
                $matched = 'name';
            }
        }
        $errors = [];
        $f = ['name' => $name];
        foreach ($cfg['texts'] as $k => $max) {
            $f[$k] = api_text($b, $k, $max, $cur[$k] ?? null);
        }
        $email = api_text($b, 'email', 200, $cur['email'] ?? null);
        if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors['email'] = 'That is not an email address.';
        }
        $f['email'] = $email === null ? null : strtolower($email);
        $f['terms_days'] = $cur['terms_days'] ?? null;
        if (array_key_exists('terms_days', $b)) {
            $t = $b['terms_days'];
            if ($t === null || $t === '') {
                $f['terms_days'] = null;
            } elseif (filter_var($t, FILTER_VALIDATE_INT) === false || (int) $t < 0 || (int) $t > 365) {
                $errors['terms_days'] = 'Terms is a whole number of days from 0 to 365.';
            } else {
                $f['terms_days'] = (int) $t;
            }
        }
        $f['currency'] = $cur['currency'] ?? null;
        if (array_key_exists('currency', $b)) {
            $c = strtoupper(trim((string) $b['currency']));
            if ($c !== '' && !preg_match('/^[A-Z]{3}$/', $c)) {
                $errors['currency'] = 'The currency is three letters (USD), or empty for the base.';
            } else {
                $f['currency'] = $c === '' ? null : $c;
            }
        }
        [$accKey, $accCol, $accTypes] = $cfg['account'];
        $f[$accCol] = api_account($pdo, $b, $accKey, $accTypes, $errors, $cur[$accCol] ?? null);
        $f['member_id'] = $cur['member_id'] ?? null;
        if ($kind === 'vendor') {
            $f['kind'] = $cur['kind'] ?? 'vendor';
            if (array_key_exists('kind', $b) && (string) $b['kind'] !== '' && (string) $b['kind'] !== $f['kind']) {
                if (!isset(VENDOR_FORM_KINDS[(string) $b['kind']])) {
                    $errors['kind'] = 'The kind is vendor, employee or tax_authority.';
                } else {
                    $f['kind'] = (string) $b['kind'];
                }
            }
            $f['pay_method'] = $cur['pay_method'] ?? null;
            if (array_key_exists('pay_method', $b)) {
                $p = trim((string) $b['pay_method']);
                if ($p !== '' && !isset(PAY_METHODS[$p])) {
                    $errors['pay_method'] = 'The pay method is cheque, ach, card, cash or other.';
                } else {
                    $f['pay_method'] = $p === '' ? null : $p;
                }
            }
        } else {
            $f['tax_rate_id'] = $cur['tax_rate_id'] ?? null;
        }
        if ($errors !== []) {
            $pdo->rollBack();
            api_invalid($errors);
        }
        $newId = $cfg['save']($pdo, $id, $f, $me);
        $after = $cfg['log']($cfg['state']($pdo, $newId));
        $keys = [$cfg['key'] => $newId];
        if ($cur === null) {
            api_log($pdo, $kind . '.save', $kind, $newId, $keys + ['after' => $after + ['external_ref' => $ref]]);
        } else {
            $d = gl_diff($cfg['log']($cur), $after);
            if ($d['after'] !== [] || $matched === 'name') {
                api_log($pdo, $kind . '.save', $kind, $newId, $keys + ['before' => $d['before'], 'after' => $d['after'] + ($matched === 'name' ? ['external_ref' => $ref, 'adopted' => true] : [])]);
            }
        }
        if ($ref !== null) {
            ext_ref_set($pdo, $kind, $ref, $newId);
        }
        $warnings = [];
        if (array_key_exists('archived', $b)) {
            $want = filter_var($b['archived'], FILTER_VALIDATE_BOOLEAN);
            $is = $cfg['state']($pdo, $newId)['archived_at'] !== null;
            if ($want !== $is) {
                $pdo->exec('SAVEPOINT api_archive');
                try {
                    $cfg['archive']($pdo, $newId, $want);
                    api_log($pdo, $kind . ($want ? '.archive' : '.unarchive'), $kind, $newId, $keys);
                    $pdo->exec('RELEASE SAVEPOINT api_archive');
                } catch (DomainException $e) {                  // open documents stop an archive: the save stands, the caller is told
                    $pdo->exec('ROLLBACK TO SAVEPOINT api_archive');
                    $warnings[] = 'Not ' . ($want ? 'archived' : 'restored') . ': ' . $e->getMessage();
                }
            }
        }
        return ['id' => $newId, 'created' => $cur === null, 'matched' => $matched, 'warnings' => $warnings];
    });
}
