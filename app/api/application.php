<?php
declare(strict_types=1);

/**
 * The application API (docs/gl-application-api.md; db/021; D15): another application of the suite writes the books
 * with its own long-lived token — `Authorization: Bearer glapp_…`. Every endpoint under /api/v1/ but health requires
 * this file, calls api_application() and then api_right() for what it does.
 *
 *   · JSON in, JSON out, always: a refusal is {"error": {"code", "message"}} with the status that says why.
 *   · The token acts as its accountable member (the rows are theirs) and can do no more than its own rights.
 *   · `external_ref` names the caller's record: the same reference sent twice answers the record made the first time.
 */
$_SERVER['HTTP_ACCEPT'] = 'application/json';                 // the kit's refusals answer JSON here, whatever the caller sent
unset($_SERVER['HTTP_HX_REQUEST']);
require_once __DIR__ . '/bootstrap.php';

const API_RECORD_TYPES = ['vendor', 'customer', 'journal_entry', 'bill', 'invoice'];

/** Authenticate the application token. Answers the token row: token_id, application_key, label, member_id, rights[], drafts_only. */
function api_application(): array
{
    static $app = null;
    if ($app !== null) {
        return $app;
    }
    $raw = api_bearer_token();
    if ($raw === '' || !str_starts_with($raw, 'glapp_')) {
        api_error('unauthorized', 'A valid application token is required.', 401);
    }
    if (is_logged_in()) {                                      // a browser session never rides along with an application's token
        api_error('bad_request', 'Send the application token without a session cookie.', 400);
    }
    $pdo = db();
    $st = $pdo->prepare('SELECT token_id, application_key, label, member_id, rights, drafts_only FROM gl_application_token_use(:h, :ip)');
    $ip = client_ip();
    $st->execute(['h' => hash('sha256', $raw), 'ip' => filter_var($ip, FILTER_VALIDATE_IP) ? $ip : null]);
    $row = $st->fetch();
    if ($row === false) {
        api_error('unauthorized', 'A valid application token is required.', 401);
    }
    $app = ['token_id' => (int) $row['token_id'], 'application_key' => (string) $row['application_key'], 'label' => (string) $row['label'], 'member_id' => (int) $row['member_id'],
            'rights' => pg_text_array((string) $row['rights']), 'drafts_only' => (bool) $row['drafts_only']];
    $_SESSION['member_id'] = $app['member_id'];
    $GLOBALS['__api_app'] = $app;
    header_remove('Set-Cookie');
    register_shutdown_function(static function (): void {
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            session_destroy();
        }
    });
    db_apply_context($pdo);
    return $app;
}

/** The token carries the right AND its accountable member still holds it; else 403 in words. */
function api_right(string $right): void
{
    $app = api_application();
    if (!in_array($right, $app['rights'], true)) {
        api_error('forbidden', 'This token may not ' . (RIGHT_WORDS[$right] ?? $right) . ' (it lacks ' . $right . ').', 403, ['right' => $right]);
    }
    if (!has_right($right)) {
        api_error('forbidden', 'The person this token answers to may no longer ' . (RIGHT_WORDS[$right] ?? $right) . '.', 403, ['right' => $right]);
    }
}

function api_has_right(string $right): bool
{
    return in_array($right, api_application()['rights'], true) && has_right($right);
}

function api_method(string ...$allowed): string
{
    $m = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if (!in_array($m, $allowed, true)) {
        header('Allow: ' . implode(', ', $allowed));
        api_error('method_not_allowed', 'Use ' . implode(' or ', $allowed) . ' here.', 405);
    }
    return $m;
}

/** The request's JSON object (a form post is read too, for a quick curl). */
function api_input(): array
{
    $raw = (string) file_get_contents('php://input');
    if (trim($raw) === '') {
        return $_POST;
    }
    $body = json_decode($raw, true);
    if (!is_array($body) || array_is_list($body) && $body !== []) {
        api_error('bad_request', 'The body is one JSON object.', 400);
    }
    return $body;
}

/** A refusal with field errors: 422 {error: {code: invalid, message, errors[], fields{}}}. */
function api_invalid(array $fields): never
{
    respond_invalid(array_values($fields), $fields);
}

/** An optional text field: absent keeps $keep, empty clears, longer than $max is cut. */
function api_text(array $b, string $key, int $max, ?string $keep = null): ?string
{
    if (!array_key_exists($key, $b)) {
        return $keep;
    }
    $v = is_scalar($b[$key]) ? trim((string) $b[$key]) : '';
    return $v === '' ? null : mb_substr($v, 0, $max);
}

function api_date(array $b, string $key, array &$errors, ?string $keep = null): ?string
{
    if (!array_key_exists($key, $b) || $b[$key] === null || $b[$key] === '') {
        return $keep;
    }
    $v = (string) $b[$key];
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $v);
    if ($d === false || $d->format('Y-m-d') !== $v) {
        $errors[$key] = str_replace('_', ' ', ucfirst($key)) . ' is a date as YYYY-MM-DD.';
        return $keep;
    }
    return $v;
}

/** An account by code (or id), of the allowed types; absent keeps $keep, empty clears. */
function api_account(PDO $pdo, array $b, string $key, array $types, array &$errors, ?int $keep = null): ?int
{
    if (!array_key_exists($key, $b)) {
        return $keep;
    }
    $v = is_scalar($b[$key]) ? trim((string) $b[$key]) : '';
    if ($v === '') {
        return null;
    }
    $st = $pdo->prepare('SELECT id, account_type FROM accounts WHERE archived_at IS NULL AND (code = :c OR (:c ~ \'^[0-9]+$\' AND id = (CASE WHEN :c ~ \'^[0-9]{1,15}$\' THEN :c ELSE \'0\' END)::bigint)) ORDER BY (code = :c) DESC LIMIT 1');
    $st->execute(['c' => $v]);
    $a = $st->fetch();
    if ($a === false) {
        $errors[$key] = 'There is no account ' . $v . '.';
        return $keep;
    }
    if (!in_array($a['account_type'], $types, true)) {
        $errors[$key] = 'Account ' . $v . ' is ' . $a['account_type'] . '; this takes ' . implode(' or ', $types) . '.';
        return $keep;
    }
    return (int) $a['id'];
}

/** A caller's reference for its own record, or null; refused when it is not a plain token of up to 120 characters. */
function api_external_ref(array $b, string $key = 'external_ref'): ?string
{
    $v = $b[$key] ?? ($_GET[$key] ?? null);
    if ($v === null || $v === '') {
        return null;
    }
    $v = trim((string) $v);
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._:\/#-]{0,119}$/', $v)) {
        api_invalid([$key => 'The reference is letters, digits and . _ : / # - , up to 120 characters (like receipt:340).']);
    }
    return $v;
}

/** One at a time per (application, kind, reference): held to the end of the transaction. */
function ext_ref_lock(PDO $pdo, string $type, string $ref): void
{
    $st = $pdo->prepare('SELECT pg_advisory_xact_lock(hashtextextended(:k, 21))');
    $st->execute(['k' => api_application()['application_key'] . '|' . $type . '|' . $ref]);
}

function ext_ref_find(PDO $pdo, string $type, string $ref): ?int
{
    $st = $pdo->prepare('SELECT record_id FROM external_refs WHERE application_key = :a AND record_type = :t AND external_ref = :r');
    $st->execute(['a' => api_application()['application_key'], 't' => $type, 'r' => $ref]);
    $id = $st->fetchColumn();
    return $id === false ? null : (int) $id;
}

/** Point the reference at a record (a reference whose record was voided or reversed is re-aimed at its replacement). */
function ext_ref_set(PDO $pdo, string $type, string $ref, int $recordId): void
{
    $app = api_application();
    $pdo->prepare('INSERT INTO external_refs (application_key, record_type, external_ref, record_id, token_id) VALUES (:a, :t, :r, :id, :tok)
                   ON CONFLICT (application_key, record_type, external_ref) DO UPDATE SET record_id = EXCLUDED.record_id, token_id = EXCLUDED.token_id')
        ->execute(['a' => $app['application_key'], 't' => $type, 'r' => $ref, 'id' => $recordId, 'tok' => $app['token_id']]);
}

/** This application's reference for a record, or null. */
function ext_ref_of(PDO $pdo, string $type, int $recordId): ?string
{
    $st = $pdo->prepare('SELECT external_ref FROM external_refs WHERE application_key = :a AND record_type = :t AND record_id = :id ORDER BY updated_at DESC LIMIT 1');
    $st->execute(['a' => api_application()['application_key'], 't' => $type, 'id' => $recordId]);
    $r = $st->fetchColumn();
    return $r === false ? null : (string) $r;
}

/**
 * The record a request names: `id`, or this application's `external_ref` (GET parameters or the body). Null when neither is given;
 * 404 when a reference is given that this application never sent.
 */
function api_named_record(PDO $pdo, string $type, array $b = []): ?int
{
    $id = $b['id'] ?? ($_GET['id'] ?? null);
    if ($id !== null && $id !== '') {
        if (filter_var($id, FILTER_VALIDATE_INT) === false) {
            api_invalid(['id' => 'The id is a whole number.']);
        }
        return (int) $id;
    }
    $ref = api_external_ref($b);
    if ($ref === null) {
        return null;
    }
    return ext_ref_find($pdo, $type, $ref) ?? api_error('not_found', 'Nothing here carries the reference ' . $ref . '.', 404);
}

/** A party on a document: `vendor` / `customer` (the ledger's id) or `vendor_ref` / `customer_ref` (this application's reference). */
function api_party(PDO $pdo, string $kind, array $b, bool $required, array &$errors): ?int
{
    $id = $b[$kind] ?? ($b[$kind . '_id'] ?? null);
    $ref = $b[$kind . '_ref'] ?? null;
    if (($id === null || $id === '') && ($ref === null || $ref === '')) {
        if ($required) {
            $errors[$kind] = 'Name the ' . $kind . ': ' . $kind . ' (its id here) or ' . $kind . '_ref (your reference for it).';
        }
        return null;
    }
    if ($id === null || $id === '') {
        $found = ext_ref_find($pdo, $kind, trim((string) $ref));
        if ($found === null) {
            $errors[$kind . '_ref'] = 'No ' . $kind . ' here carries your reference ' . trim((string) $ref) . '; send the ' . $kind . ' first.';
        }
        return $found;
    }
    if (filter_var($id, FILTER_VALIDATE_INT) === false) {
        $errors[$kind] = 'The ' . $kind . ' is its id here, a whole number.';
        return null;
    }
    $st = $pdo->prepare('SELECT 1 FROM ' . ($kind === 'vendor' ? 'vendors' : 'customers') . ' WHERE id = :id');
    $st->execute(['id' => (int) $id]);
    if ($st->fetchColumn() === false) {
        $errors[$kind] = 'There is no ' . $kind . ' ' . (int) $id . ' here.';
        return null;
    }
    return (int) $id;
}

/**
 * Run a write in one transaction. Our own sentence (DomainException) and the database's RAISE answer 422 in their words ("Not found." 404);
 * a duplicate vendor reference answers 409 with the bill it is. Anything else is a 500, logged.
 */
function api_write(PDO $pdo, callable $step): mixed
{
    try {
        $pdo->beginTransaction();
        $out = $step();
        $pdo->commit();
        return $out;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if (class_exists('DuplicateBillRef', false) && $e instanceof DuplicateBillRef) {
            api_error('conflict', $e->getMessage(), 409, ['record_id' => $e->billId]);
        }
        if ($e instanceof DomainException) {
            $m = $e->getMessage();
            if ($m === 'Not found.') {
                api_error('not_found', $m, 404);
            }
            if (preg_match('/^(.+)\|(\d+)$/s', $m, $mm)) {           // "sentence|id": a record already here stands in the way
                api_error('conflict', $mm[1], 409, ['record_id' => (int) $mm[2]]);
            }
            $fields = preg_match('/^Row (\d+): /', $m, $mm) ? ['lines' => $m, 'row' => (int) $mm[1]] : [];
            respond_invalid([$m], $fields);
        }
        if ($e instanceof PDOException && (string) $e->getCode() === 'P0001') {
            respond_invalid([db_message($e, 'That could not be done.')]);
        }
        if ($e instanceof PDOException && (string) $e->getCode() === '23514') {
            respond_invalid(['A number is out of range, or a line is neither a debit nor a credit.']);
        }
        throw $e;
    }
}

/** log_activity() for a write an application made: the row says which application and which token. */
function api_log(PDO $pdo, string $action, string $type, int $id, array $opts = []): void
{
    $app = api_application();
    $opts['after'] = ($opts['after'] ?? []) + ['application' => $app['application_key'], 'application_token_id' => $app['token_id']];
    log_activity($pdo, $action, $type, $id, $opts);
}

/** Where a person opens the record. */
function api_record_url(string $type, int $id): string
{
    $base = ['vendor' => '/vendors/', 'customer' => '/customers/', 'journal_entry' => '/journal/', 'bill' => '/bills/', 'invoice' => '/invoices/'][$type];
    return app_url($base . $id);
}

/** The page of a list: limit (1–200, default 50) and offset from the query string. */
function api_page(): array
{
    $limit = filter_var($_GET['limit'] ?? 50, FILTER_VALIDATE_INT);
    $offset = filter_var($_GET['offset'] ?? 0, FILTER_VALIDATE_INT);
    return [max(1, min(200, $limit === false ? 50 : $limit)), max(0, $offset === false ? 0 : $offset)];
}
