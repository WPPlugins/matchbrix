=== Matchbrix — 3-Way Invoice Matching for WooCommerce ===
Contributors: suppliermatch
Tags: woocommerce, accounts-payable, purchase-order, procurement, invoices
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Catch duplicate and over-billed supplier invoices before you pay: 3-way match purchase orders, goods receipts, and invoices for WooCommerce.

== Description ==

**Catch supplier invoice errors before they become payments.**

**Matchbrix** compares your Purchase Orders, immutable Goods Receipts, and Supplier Invoices inside WordPress admin and flags mismatches with **audit-ready evidence** before your team approves payment:

* **Clear outcomes on every invoice:** Every reconciled invoice becomes `MATCHED` (exact), `MATCHED (ROUNDING)` (within strict 1-minor-unit tolerance), or `HOLD` (blocked with plain-language reason codes and zero allocations).
* **Stop costly billing errors:** Catch duplicate invoice content even under a new invoice number, over-billed prices or quantities, short-shipped items, SKU/UOM mismatches, cancelled POs, and receipts offset by returns or reversals.
* **Safe and read-only toward WooCommerce:** Matchbrix stores everything in its own eight `smatch_*` InnoDB tables. It never alters WooCommerce product stock (`_stock`), product prices, or customer orders, never issues payouts, and never certifies tax compliance.
* **Try it in one minute:** Click **Load Sample Case** on the Overview tab to create a `SUP-SAMPLE` demo supplier, 2 Purchase Orders, partial shipments, one `MATCHED (ROUNDING)` invoice, and one `HOLD` exception invoice — then clean up anytime with one-click **Remove Sample Data**.

**How it works:**

1. Import Purchase Orders (`po_lines.csv`, or download the built-in template CSV) with explicit pack conversions (e.g. `CTN` -> `PCS`).
2. Append Goods Receipts, Returns, or Reversals (`receipt_events.csv` or manual single-event entry) to an append-only receipt ledger.
3. Upload paired Invoice Headers + Lines CSVs (`invoice_headers.csv` + `invoice_lines.csv`) for mandatory **Dry-Run Preview**, confirm commit, and click **Reconcile**.
4. Review plain-language `HOLD` explanations and line-by-line billed vs. expected deltas, or export up to the latest `500` exceptions to a formula-safe CSV.

**System Requirements:** WordPress `6.2+`, WooCommerce `8.0+` (HPOS `custom_order_tables` compatibility declared, not required), PHP `7.4+`, and MySQL `8.0+` or MariaDB `10.11+` with **InnoDB**.

**Matching rules for bookkeepers and auditors:**

* **Exact Rational Arithmetic (Zero Floats):** All quantities, pack factors, prices, and 0/2/3-decimal ISO 4217 currencies compute using exact integer/rational math with deterministic `ROUND_HALF_UP`.
* **Line Identity First:** Invoice lines resolve strictly by `(supplier_code, po_ref, po_line_ref)`, which prevents shared SKUs from being allocated to the wrong line.
* **Explicit Pack Factor Conversion:** Converts source quantities into canonical units (`CTN` -> `PCS`) without rounding drift across partial receipts.
* **FIFO Ledger Allocation:** Positive receipt lots are consumed strictly in ascending recorded ledger ID order; returns and reversals deduct open quantities cleanly.
* **Dual Rounding Cap & Fingerprint Duplicate Detection:** Enforces `<= 1` minor unit per line, `sum(abs(line_delta)) <= 1` minor unit (blocking offsetting `+0.01` / `-0.01` rows), `abs(header_net - expected_invoice_net) <= 1` minor unit, and `smatch:inv-fp:v1` SHA-256 content fingerprinting.
* **Local Admin UI & CWE-1236 Safe Exports:** Zero external network calls, zero telemetry, no upsell nags, formula-safe CSV exports, downloadable templates, and built-in English (LTR) / Arabic (RTL) + Light / Dark themes.

=== Sample Input Walkthrough ===

All CSV uploads use UTF-8 (BOM optional), `schema_version = 1.0`, ISO `YYYY-MM-DD` dates, and `.` decimals (max `5 MiB` / `5,000` data rows per file). Note that the walkthrough below receives two shipments — 12 PCS (1 CTN, GRN-1) and 6 PCS (GRN-2) — and bills 15 PCS (150.00), so FIFO allocates all 12 PCS from GRN-1 plus 3 of the 6 PCS from GRN-2, leaving 3 PCS received but unbilled; the downloadable template CSVs instead provide a minimal 1 CTN (120.00) starting row — always replace example rows (SUP-01) with your own supplier data before importing into a live store.

1. **Purchase Orders (`po_lines.csv`):**
   `schema_version,supplier_code,supplier_name,po_ref,po_date,currency,po_line_ref,sku,description,uom,pack_factor,canonical_uom,qty,unit_price`
   `1.0,SUP-01,Northwind Supply,PO-1001,2026-11-01,USD,L1,BOLT-12,Hex Bolts Box,CTN,12,PCS,2,120.00`

2. **Goods Receipts (`receipt_events.csv`, two partial shipments):**
   `schema_version,supplier_code,receipt_ref,receipt_line_ref,po_ref,po_line_ref,receipt_date,event_type,reverses_receipt_ref,reverses_receipt_line_ref,uom,pack_factor,qty`
   `1.0,SUP-01,GRN-1,1,PO-1001,L1,2026-11-04,RECEIPT,,,CTN,12,1`
   `1.0,SUP-01,GRN-2,1,PO-1001,L1,2026-11-07,RECEIPT,,,PCS,1,6`

3. **Paired Supplier Invoices (`invoice_headers.csv` + `invoice_lines.csv`):**
   Headers:
   `schema_version,supplier_code,invoice_ref,invoice_date,currency,subtotal_amount,tax_amount,shipping_amount,total_amount`
   `1.0,SUP-01,INV-500,2026-11-10,USD,150.00,0.00,0.00,150.00`
   Lines:
   `schema_version,supplier_code,invoice_ref,invoice_line_ref,po_ref,po_line_ref,sku,uom,pack_factor,qty,unit_price,line_amount`
   `1.0,SUP-01,INV-500,1,PO-1001,L1,BOLT-12,PCS,1,15,10.00,150.00`

4. Run Dry-Run Preview, confirm commit, and click Reconcile to get MATCHED (FIFO allocates 12 PCS from GRN-1 and 3 of the 6 PCS received on GRN-2; the remaining 3 PCS stay available for a future invoice).

=== Limitations & Non-Goals ===

* **Read-Only Toward WooCommerce:** Does not modify WooCommerce product stock levels (`_stock`), product prices, or WooCommerce orders.
* **Does Not Issue Payments:** Does not initiate bank transfers, payouts, or payment gateway transactions.
* **Does Not Certify Tax Compliance:** Header `tax_amount` and `shipping_amount` are checked only for arithmetic addition (`subtotal + tax + shipping == total`) and stored as pass-through metadata.
* **CSV Imports Only:** Imports are CSV-based. Matchbrix does not poll SFTP/EDI systems or read PDF invoices with OCR.

=== Privacy & Data Retention ===

* Matchbrix operates 100% locally inside your WordPress database (`{$wpdb->prefix}smatch_*` InnoDB tables).
* Zero external HTTP requests, zero telemetry, and zero third-party tracking scripts are included.
* Deactivating the plugin always preserves all tables and records.
* Uninstalling (deleting) the plugin preserves all data unless an Administrator (`manage_options`) explicitly enables **Purge all plugin tables, settings, and capabilities when deleting the plugin** in **Settings**.

== Installation ==

1. Ensure **WooCommerce 8.0+** is installed and activated first, and confirm your database supports **InnoDB** (MySQL `8.0+` or MariaDB `10.11+`).
2. Upload the `matchbrix` folder to `/wp-content/plugins/matchbrix/` or install the ZIP via **Plugins -> Add New -> Upload Plugin**.
3. Activate **Matchbrix** via the WordPress **Plugins** menu.
4. Click **Open Matchbrix** on the Plugins screen (or open **WooCommerce -> Matchbrix**).
5. On **Overview & Sample**, click **Load Sample Case** (or download the 4 CSV templates on the upload tabs) to start reconciling.

== Frequently Asked Questions ==

= Does Matchbrix change WooCommerce stock, product prices, or customer orders? =
No. All reconciliation data lives in eight dedicated `smatch_*` InnoDB tables, and WooCommerce order and product tables are never modified.

= Does it issue supplier payments or certify tax compliance? =
No. Matchbrix is strictly a pre-payment verification tool. Header `tax_amount` and `shipping_amount` are checked only for arithmetic header totals and stored as pass-through metadata.

= What versions and database features are required? =
WordPress `6.2+`, WooCommerce `8.0+` (HPOS `custom_order_tables` compatibility declared, not required), PHP `7.4+`, and MySQL `8.0+` or MariaDB `10.11+` with the **InnoDB** storage engine enabled.

= Which user roles and capabilities does Matchbrix use? =
On activation or plugin upgrade, `administrator` and `shop_manager` receive `view_supplier_matches`, `edit_supplier_documents`, and `reconcile_supplier_invoices` (customizable per role without being re-granted on every page load). Only Administrators with `manage_options` can change site-wide UI defaults or enable **Purge on uninstall**.

= Can I upload Excel (.xlsx) or PDF invoices directly? =
No. Save or export your spreadsheet as **UTF-8 CSV** using the downloadable CSV templates inside the plugin, replacing the example `SUP-01` row with your own supplier data.

= How can I test the full workflow without preparing CSV files first? =
Click **Load Sample Case** on the Overview tab to create `SUP-SAMPLE` demo data (2 POs, partial shipments, one `MATCHED (ROUNDING)` invoice, and one `HOLD` invoice). Remove only `SUP-SAMPLE` anytime using **Remove Sample Data**.

= Which CSV files are required, in what order, and what limits apply? =
Import `po_lines.csv` first, then `receipt_events.csv`, and finally paired `invoice_headers.csv` + `invoice_lines.csv` through mandatory **Dry-Run Preview**. Each CSV supports up to `5 MiB` and `5,000` data rows (`schema_version=1.0`, UTF-8, `YYYY-MM-DD`, `.` decimals).

= How are partial shipments and carton-to-piece pack factors handled? =
Quantities convert from source UOM to canonical stock UOM using explicit `pack_factor` values (e.g., `1 CTN x 12 -> 12 PCS`), and positive receipt lots are allocated deterministically in ascending receipt ID order (`FIFO`).

= How do I correct a wrong PO line, goods receipt, or held invoice? =
Goods receipts are append-only: post a negative `RETURN` or targeted `REVERSAL` event referencing the original receipt. Committed PO lines with existing receipts or allocations are immutable (correct via a new line or PO ref), and `HOLD` invoices can be re-reconciled after missing receipts are posted or superseded by uploading the corrected invoice under a new `invoice_ref`.

= Why does an invoice with +0.01 on one line and -0.01 on another go to HOLD? =
To prevent offsetting rounding discrepancies across multiple rows from hiding in the invoice subtotal, the engine enforces both `sum(abs(line_rounding_delta)) <= 1 minor unit` and `abs(header_net - expected_invoice_net) <= 1 minor unit`.

= How many rows are exported in Exceptions CSV? =
The **Export Exceptions CSV (Latest 500)** button downloads up to the latest `500` held reconciliation runs (`HOLD` status) with billed vs. expected decimal columns and CWE-1236 formula-injection protection.

= Which interface languages are built in? =
Built-in English (LTR) and Arabic (RTL), plus a Settings switcher. WordPress locales starting with `ar` auto-select Arabic for new users, while other locales (including non-Arabic RTL locales) default safely to English unless changed by the user or Administrator.

= Does any data leave my site, and what happens when I deactivate or delete the plugin? =
Zero data leaves your server (no external HTTP calls or telemetry). Deactivating always preserves all tables and records; uninstalling also preserves data unless an Administrator (`manage_options`) enables opt-in purge in **Settings**.

== Screenshots ==

1. Overview with the one-click Sample Case: matched and on-hold invoices at a glance.
2. Reconciliation result showing MATCHED (ROUNDING) with line-by-line quantity and price evidence.
3. HOLD exception evidence panel explaining exactly why an invoice was blocked, with CSV export.
4. Dry-run invoice preview: validate paired header and line CSVs before committing anything.
5. Arabic RTL interface with dark theme — English/Arabic and Light/Dark built in.

== Changelog ==

= 1.0.0 =
* Initial release: 8-table `smatch_*` InnoDB schema, exact rational 3-way match engine, downloadable CSV templates, paired invoice dry-run importer, plain-language `HOLD` evidence and CWE-1236-safe CSV export, HPOS compatibility declared, and English / Arabic (RTL) + Light / Dark admin UI.
