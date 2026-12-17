<?php
declare(strict_types=1);
/**
 * /api/v1/customers — an application token (docs/gl-application-api.md).
 * GET  ?id= | ?external_ref= (one) | ?q=&include_archived=&limit=&offset= (a page): parties.view; contact details only to ar.write.
 * POST {external_ref, name, legal_name, email, phone, billing_address, shipping_address, tax_id, terms_days, currency, income_account, notes, archived}: ar.write.
 *      An upsert on external_ref (log `customer.save`); 201 when a customer was made, 200 when one was changed or adopted by name.
 */
require_once dirname(__DIR__, 4) . '/app/api/parties.php';
api_party_endpoint('customer');
