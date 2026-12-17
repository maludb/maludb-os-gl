# General Ledger — the application API

How another application of the suite (the Cidery first) writes the books: vendors, customers, journal entries, bills
(payables) and invoices (receivables). Decided by the owner 2026-12-17 (D15); built the same day: `db/021`,
`app/api/`, `html/api/v1/`, the Applications screen, `tests/api/run.sh` (92 checks).

## The token

- A GL admin mints one per application under **Settings → Applications** (`/settings/applications/`), or
  `php bin/mint_application_token.php --application cidery --member 1`. The value (`glapp_` + 48 hex) is shown once;
  only its sha256 is stored. It lasts until it is revoked (an expiry date is optional).
- It carries a list of **rights** from the ledger's own catalogue (`gl_rights`) and can do nothing else:
  `parties.view`, `documents.view`, `reports.view`, `journal.write`, `ap.write`, `ap.approve`, `ar.write`,
  `attachments.write`, `bank.write`, `exports.download`. The database refuses the rights that run the ledger
  (`settings.manage`, `periods.manage`, `journal.override`, `bank.reconcile`). The default is
  `parties.view, documents.view, journal.write, ap.write, ar.write` — no bill approval.
- It answers to an **accountable person** (the admin who minted it). What the application writes is recorded as
  written by that person, `source = application`, with the application's key and the token's id in the log row. The
  token can do no more than that person may: withdraw their role, or deactivate them, and the token is shut.
- **Drafts only** (a choice per token): its journal entries, bills and invoices wait for a person to post, approve or
  issue them.

## The address

`http://127.0.0.1:{APP_INTERNAL_PORT}/api/v1/` — the loopback port (8184 on this installation). The public name
answers 404 for everything under `/api/` except `/api/v1/health`; opening it to another machine is a vhost change
(`deploy/apache-gl.conf`, "The health check: the only thing under /api").

Every call sends `Authorization: Bearer glapp_…`. JSON in, JSON out. A refusal is
`{"error": {"code", "message", …}}`: 400 a body that is not one JSON object, 401 no valid token, 403 a right the token
lacks (`error.right`), 404 not found, 405 the wrong method, 409 a record already here stands in the way
(`error.record_id`), 422 a refusal in the ledger's own words (`error.fields` names the field or the row).

## External references

Every write may carry `external_ref` — the caller's own name for its record (`supplier:12`, `receipt:340`; letters,
digits and `. _ : / # -`, up to 120). The ledger keeps one record per (application, kind, reference):

- the same reference sent again answers the record made the first time (`200`, `"created": false`) — a call repeated
  after a timeout makes nothing twice;
- a document's reference is given up when the document is voided or reversed: the next one sent takes it;
- one application's references mean nothing to another's.

A document names its party by the ledger's id (`vendor`, `customer`) or by the caller's reference (`vendor_ref`,
`customer_ref`).

## Endpoints

| Call | Right | What it does |
| --- | --- | --- |
| `GET whoami` | — | the application, its rights, drafts only, the base currency |
| `GET accounts` `?code=` `?type=` | — | the chart: code, name, type, subtype, is_control, is_bank |
| `GET vendors` `?id=` `?external_ref=` `?q=` | `parties.view` | one vendor or a page (contact details only with `ap.write`) |
| `POST vendors` | `ap.write` | make or change a vendor: `external_ref`, **name**, legal_name, kind, email, phone, remit_address, tax_id, terms_days, currency, expense_account (a code), pay_method, notes, archived. A field left out stays as it was. A new reference whose name matches a live vendor adopts that vendor (`"matched": "name"`). 201 made, 200 changed |
| `GET customers`, `POST customers` | `parties.view`, `ar.write` | the same for customers: billing_address, shipping_address, income_account |
| `GET journal-entries` `?id=` `?external_ref=` | `documents.view` | the entry with its lines |
| `POST journal-entries` | `journal.write` | `external_ref`, **entry_date**, memo, currency, `post` (default true), **lines** `[{account (code), debit or credit, description, vendor / vendor_ref, customer / customer_ref}]`. Posted at once unless `post` is false or the token only drafts. A refusal to post (out of balance, a closed period, a control-account line without its party) makes nothing |
| `POST journal-entries/reverse` | `journal.write` | `id` or `external_ref`, **reason**, date. Only an entry this application sent: a posted one is reversed by a new entry, a draft is voided |
| `GET bills` | `documents.view` | the bill with its lines and the entry it posted |
| `POST bills` | `ap.write` (+ `ap.approve` to approve) | `external_ref`, **vendor / vendor_ref**, vendor_invoice (the vendor's own number; twice is a 409), bill_date, due_date (default: the vendor's terms), memo, `approve` (default false), **lines** `[{description, quantity, unit_price, account, tax_rate, item}]`. A line's account is an expense or asset account, or a liability that is not a control account (the accrual a receipt made). Unapproved, it tells the approvers as the screen does |
| `GET invoices` | `documents.view` | the invoice with its lines and the entry it posted |
| `POST invoices` | `ar.write` | `external_ref`, **customer / customer_ref**, reference, issue_date, due_date, memo, terms_text, `issue` (default false), **lines** with an income `account`. Issuing numbers it (gapless) and posts it; nothing is sent to the customer |

The writes are the screens' own functions (`save_vendor`, `draft_entry`, `gl_entry_post`, `draft_bill`,
`gl_bill_approve`, `gl_invoice_issue`…): the database enforces the same accounting whoever asks.

## Example

```
curl -s http://127.0.0.1:8184/api/v1/journal-entries -H "Authorization: Bearer $GL_API_TOKEN" -H 'Content-Type: application/json' -d '{
  "external_ref": "receipt:340", "entry_date": "2026-12-17", "memo": "Receipt GR-000340, Carendon Flavors",
  "lines": [{"account": "1410", "debit": 1250.50, "description": "Raw materials received"},
            {"account": "2050", "credit": 1250.50, "description": "Goods received not invoiced"}]}'
```

## Not yet

Payments and receipts, credit notes and vendor credits, attachments, voiding a bill or an invoice, and lists of
documents are not in the API; they stay on the screens. Each is an endpoint over an existing writer when it is needed.
