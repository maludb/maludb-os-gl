<?php
declare(strict_types=1);
/** GET /api/v1/whoami — the application token as the ledger reads it: the application, what it may do, whether it only drafts, the base currency. */
require_once dirname(__DIR__, 3) . '/app/api/application.php';
api_cors();
api_method('GET');
$app = api_application();
$pdo = db();
api_json(['application' => $app['application_key'], 'label' => $app['label'], 'rights' => array_values(array_filter($app['rights'], 'has_right')), 'drafts_only' => $app['drafts_only'],
          'ledger' => ['name' => app_name(), 'base_currency' => trim((string) $pdo->query('SELECT gl_base_currency()')->fetchColumn()), 'url' => app_url('/')]]);
