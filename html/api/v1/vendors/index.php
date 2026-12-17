<?php
declare(strict_types=1);
/**
 * /api/v1/vendors — an application token (docs/gl-application-api.md).
 * GET  ?id= | ?external_ref= (one) | ?q=&include_archived=&limit=&offset= (a page): parties.view; contact details only to ap.write.
 * POST {external_ref, name, legal_name, kind, email, phone, remit_address, tax_id, terms_days, currency, expense_account, pay_method, notes, archived}: ap.write.
 *      An upsert on external_ref (log `vendor.save`); 201 when a vendor was made, 200 when one was changed or adopted by name.
 */
require_once dirname(__DIR__, 4) . '/app/api/parties.php';
api_party_endpoint('vendor');
