<?php
declare(strict_types=1);
/** GET /api/v1/accounts — the chart, so an application can check the codes it posts to: ?code= (one) | ?type=asset|liability|equity|income|expense. Any application token. */
require_once dirname(__DIR__, 4) . '/app/api/application.php';
api_cors();
api_method('GET');
api_application();
$pdo = db();
$where = ['archived_at IS NULL'];
$args = [];
if (($_GET['code'] ?? '') !== '') {
    $where[] = 'code = :code';
    $args['code'] = (string) $_GET['code'];
}
if (in_array($_GET['type'] ?? '', ['asset', 'liability', 'equity', 'income', 'expense'], true)) {
    $where[] = 'account_type = :type';
    $args['type'] = (string) $_GET['type'];
}
$st = $pdo->prepare('SELECT code, name, account_type AS type, subtype, is_control, is_bank FROM accounts WHERE ' . implode(' AND ', $where) . ' ORDER BY code');
$st->execute($args);
$rows = array_map(static function (array $a): array { $a['is_control'] = (bool) $a['is_control']; $a['is_bank'] = (bool) $a['is_bank']; return $a; }, $st->fetchAll());
if (isset($args['code'])) {
    api_json(['account' => $rows[0] ?? api_error('not_found', 'There is no account ' . $args['code'] . '.', 404)]);
}
api_json(['accounts' => $rows]);
