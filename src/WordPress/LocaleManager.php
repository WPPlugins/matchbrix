<?php

declare(strict_types=1);

namespace SupplierMatch\WordPress;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Built-in English (LTR) and Arabic (RTL) localization and Light/Dark theme state.
 */
final class LocaleManager
{
    public const LANG_EN = 'en';
    public const LANG_AR = 'ar';
    public const THEME_LIGHT = 'light';
    public const THEME_DARK = 'dark';

    /** @var string */
    private $lang;

    /** @var string */
    private $theme;

    public function __construct(int $userId)
    {
        $lang = '';
        $theme = '';
        if ($userId > 0 && function_exists('get_user_meta')) {
            $lang = (string) get_user_meta($userId, 'smatch_ui_language', true);
            $theme = (string) get_user_meta($userId, 'smatch_ui_theme', true);
        }
        if ($lang === '' && function_exists('get_option')) {
            $lang = (string) get_option('smatch_ui_language', '');
        }
        if ($lang === '') {
            $wpLocale = '';
            if (function_exists('get_user_locale')) {
                $wpLocale = (string) get_user_locale();
            } elseif (function_exists('get_locale')) {
                $wpLocale = (string) get_locale();
            }
            $lang = strpos(strtolower($wpLocale), 'ar') === 0 ? self::LANG_AR : self::LANG_EN;
        }
        if ($theme === '' && function_exists('get_option')) {
            $theme = (string) get_option('smatch_ui_theme', self::THEME_LIGHT);
        }

        $this->lang = $lang === self::LANG_AR ? self::LANG_AR : self::LANG_EN;
        $this->theme = $theme === self::THEME_DARK ? self::THEME_DARK : self::THEME_LIGHT;
    }

    public function getLang(): string
    {
        return $this->lang;
    }

    public function isRtl(): bool
    {
        return $this->lang === self::LANG_AR;
    }

    public function getDir(): string
    {
        return $this->isRtl() ? 'rtl' : 'ltr';
    }

    public function getTheme(): string
    {
        return $this->theme;
    }

    public function t(string $key): string
    {
        $dict = $this->lang === self::LANG_AR ? self::arStrings() : self::enStrings();
        if (isset($dict[$key])) {
            return $dict[$key];
        }
        $fallback = self::enStrings();
        return isset($fallback[$key]) ? $fallback[$key] : $key;
    }

    public function formatStatus(string $status): string
    {
        $map = [
            'PENDING' => 'status_pending',
            'MATCHED' => 'status_matched',
            'MATCHED_WITH_ROUNDING' => 'status_matched_rounding',
            'HOLD' => 'status_hold',
            'OPEN' => 'status_open',
            'PARTIALLY_MATCHED' => 'status_partial',
            'CLOSED' => 'status_closed',
            'CANCELLED' => 'status_cancelled',
            'RECEIPT' => 'event_receipt',
            'RETURN' => 'event_return',
            'REVERSAL' => 'event_reversal',
            'NEW' => 'preview_action_new',
            'WARNING' => 'preview_action_warning',
            'IDEMPOTENT_SKIP' => 'preview_action_skip',
            'CONFLICT' => 'preview_action_conflict',
        ];
        return isset($map[$status]) ? $this->t($map[$status]) : $status;
    }

    public function formatReasonCode(string $code): string
    {
        $map = [
            'DUPLICATE_BUSINESS_FINGERPRINT' => 'reason_DUPLICATE_BUSINESS_FINGERPRINT',
            'DUPLICATE_INVOICE_EXACT' => 'reason_DUPLICATE_INVOICE_EXACT',
            'DUPLICATE_INVOICE_REF_CONFLICT' => 'reason_DUPLICATE_INVOICE_REF_CONFLICT',
            'HEADER_TOTAL_MISMATCH' => 'reason_HEADER_TOTAL_MISMATCH',
            'HEADER_SUBTOTAL_MISMATCH' => 'reason_HEADER_SUBTOTAL_MISMATCH',
            'HEADER_SUBTOTAL_ROUNDING_APPLIED' => 'reason_HEADER_SUBTOTAL_ROUNDING_APPLIED',
            'NON_LINE_TAX_PRESENT' => 'reason_NON_LINE_TAX_PRESENT',
            'NON_LINE_SHIPPING_PRESENT' => 'reason_NON_LINE_SHIPPING_PRESENT',
            'INVOICE_LINE_MATH_MISMATCH' => 'reason_INVOICE_LINE_MATH_MISMATCH',
            'PO_LINE_NOT_FOUND' => 'reason_PO_LINE_NOT_FOUND',
            'PO_CANCELLED' => 'reason_PO_CANCELLED',
            'CURRENCY_MISMATCH' => 'reason_CURRENCY_MISMATCH',
            'LINE_VARIANCE_EXCEEDS_CAP' => 'reason_LINE_VARIANCE_EXCEEDS_CAP',
            'LINE_ROUNDING_APPLIED' => 'reason_LINE_ROUNDING_APPLIED',
            'SKU_MISMATCH' => 'reason_SKU_MISMATCH',
            'PACK_FACTOR_UOM_MISMATCH' => 'reason_PACK_FACTOR_UOM_MISMATCH',
            'NO_RECEIPTS_FOUND' => 'reason_NO_RECEIPTS_FOUND',
            'QTY_EXCEEDS_PO_ORDERED' => 'reason_QTY_EXCEEDS_PO_ORDERED',
            'RECEIPT_DEFICIT_AFTER_REVERSAL' => 'reason_RECEIPT_DEFICIT_AFTER_REVERSAL',
            'QTY_EXCEEDS_AVAILABLE_RECEIPT' => 'reason_QTY_EXCEEDS_AVAILABLE_RECEIPT',
            'INVOICE_ROUNDING_CAP_EXCEEDED' => 'reason_INVOICE_ROUNDING_CAP_EXCEEDED',
            'INVOICE_NET_ROUNDING_APPLIED' => 'reason_INVOICE_NET_ROUNDING_APPLIED',
        ];
        if (isset($map[$code])) {
            return $this->t($map[$code]);
        }
        if (strpos($code, 'PO_LINE_NOT_FOUND:') === 0) {
            return $this->t('reason_PO_LINE_NOT_FOUND');
        }
        return $code;
    }

    /**
     * @return array<string, string>
     */
    private static function enStrings(): array
    {
        return [
            'plugin_title' => 'Matchbrix — 3-Way Invoice Matching',
            'safety_badge' => 'Read-Only toward WooCommerce • No Payments • No Stock Edits • No Tax Certification',
            'tab_overview' => 'Overview & Sample',
            'tab_pos' => 'Purchase Orders',
            'tab_receipts' => 'Receipts Ledger',
            'tab_invoices' => 'Invoices & 3-Way Match',
            'tab_settings' => 'Settings',
            'kpi_pos' => 'Purchase Orders',
            'kpi_receipts' => 'Receipt Ledger Events',
            'kpi_pending' => 'Pending Invoices',
            'kpi_matched' => 'Matched',
            'kpi_rounding' => 'Matched (Rounding)',
            'kpi_hold' => 'On Hold',
            'quick_sample_title' => 'Quick Start: Load Realistic Sample Case',
            'quick_sample_desc' => 'Creates 1 sample supplier (SUP-SAMPLE), 2 Purchase Orders, 2 partial shipments plus line receipts, 1 rounding-matched invoice, and 1 held discrepancy invoice so you can inspect the full 3-way workflow immediately.',
            'btn_load_sample' => 'Load Sample Case',
            'btn_remove_sample' => 'Remove Sample Data',
            'confirm_load_sample' => 'Load the SUP-SAMPLE test case into the Matchbrix tables? Existing non-sample data will not be modified.',
            'confirm_remove_sample' => 'Permanently remove all Purchase Orders, Goods Receipts, Invoices, Allocations, and Match Runs belonging to supplier code SUP-SAMPLE? Your live data will remain untouched.',
            'confirm_commit_po' => 'Commit these Purchase Order lines to the database?',
            'confirm_commit_receipt' => 'Append these Goods Receipt events permanently? The receipt ledger is immutable once recorded.',
            'confirm_post_receipt' => 'Append this Goods Receipt ledger event permanently? Ledger entries cannot be edited or deleted later.',
            'confirm_purge_uninstall' => 'WARNING: Purge on uninstall is checked. Deleting the plugin will permanently destroy all 8 Matchbrix tables and reconciliation records. Save these settings?',
            'workflow_title' => 'How 3-Way Matching Works',
            'workflow_step_1' => 'Import Purchase Orders (po_lines.csv) with explicit pack factors (e.g. CTN -> PCS).',
            'workflow_step_2' => 'Append Goods Receipts, Returns, or Reversals (receipt_events.csv or manual ledger entry).',
            'workflow_step_3' => 'Upload paired Invoice Headers + Lines CSVs for mandatory Dry-Run Preview, confirm commit, then Reconcile.',
            'workflow_step_4' => 'Review plain-language HOLD explanations and export CWE-1236-safe Exception CSVs.',
            'csv_format_note' => "CSV format: UTF-8 (BOM optional), schema_version=1.0, dates YYYY-MM-DD, '.' decimals, max 5 MiB / 5,000 data rows. Replace the template example row (SUP-01) with your own data before live import.",
            'po_import_title' => 'Import Purchase Order Lines (po_lines.csv)',
            'po_list_title' => 'Purchase Orders',
            'po_lines_recent' => 'Recent PO Lines',
            'btn_preview_po' => 'Preview PO CSV',
            'btn_commit_po' => 'Import & Commit PO CSV',
            'btn_template_po' => 'Download Template CSV (po_lines.csv)',
            'receipt_import_title' => 'Import Receipt Events (receipt_events.csv)',
            'receipt_manual_title' => 'Append Single Ledger Event (Immutable)',
            'receipt_list_title' => 'Immutable Goods Receipt Ledger',
            'btn_dry_run' => 'Dry-Run Preview',
            'btn_import_receipt' => 'Append Receipt CSV',
            'btn_post_receipt' => 'Post Ledger Event',
            'btn_template_receipt' => 'Download Template CSV (receipt_events.csv)',
            'field_supplier_code' => 'Supplier Code',
            'field_receipt_ref' => 'Receipt Ref',
            'field_receipt_line' => 'Receipt Line',
            'field_po_ref' => 'PO Ref',
            'field_po_line' => 'PO Line Ref',
            'field_receipt_date' => 'Date (YYYY-MM-DD)',
            'field_event_type' => 'Event Type',
            'field_uom' => 'UOM',
            'field_pack_factor' => 'Pack Factor',
            'field_qty_signed' => 'Qty (negative for RETURN/REVERSAL)',
            'field_rev_receipt_ref' => 'Reverses Receipt Ref',
            'field_rev_line_ref' => 'Reverses Line Ref',
            'inv_upload_title' => 'Upload Paired Supplier Invoices (Dry-Run Preview Required)',
            'inv_headers_file' => 'invoice_headers.csv',
            'inv_lines_file' => 'invoice_lines.csv',
            'btn_preview_invoices' => 'Run Dry-Run Preview',
            'btn_template_inv_headers' => 'Template: invoice_headers.csv',
            'btn_template_inv_lines' => 'Template: invoice_lines.csv',
            'preview_title' => 'Dry-Run Import Preview',
            'preview_expiry_note' => 'Preview confirmation token remains valid for 15 minutes.',
            'preview_no_commit_conflict' => 'Commit is disabled because one or more rows have reference conflicts. Fix the conflicting invoice_ref payloads and re-run preview.',
            'preview_no_commit_skip' => '0 new rows to commit: every invoice in this upload is already stored identically (idempotent skip).',
            'btn_confirm_commit' => 'Confirm & Commit Batch',
            'btn_export_exceptions' => 'Export Exceptions CSV (Latest 500)',
            'inv_list_title' => 'Supplier Invoices & Reconciliation Results',
            'btn_reconcile' => 'Reconcile',
            'view_evidence' => 'Inspect Evidence',
            'evidence_reasons_heading' => 'Explanation & Recommended Next Step',
            'evidence_abs_sum' => 'Sum |Line Delta|',
            'evidence_billed_sub' => 'Billed Subtotal',
            'evidence_expected_sub' => 'Expected Net',
            'evidence_net_delta' => 'Header vs Expected Delta',
            'evidence_hdr_rows' => 'Header vs Row Sum Delta',
            'evidence_line_prefix' => 'Line',
            'evidence_billed' => 'billed',
            'evidence_expected' => 'expected',
            'evidence_delta' => 'delta',
            'settings_title' => 'Display & Data Retention Settings',
            'setting_language' => 'Personal Interface Language',
            'setting_theme' => 'Personal Color Theme',
            'theme_light' => 'Light',
            'theme_dark' => 'Dark',
            'setting_site_admin_section' => 'Site-Wide Defaults & Data Retention (Administrators Only)',
            'setting_apply_site_defaults' => 'Save selected language and theme as default for new or unset users across this site',
            'setting_purge' => 'Purge all plugin tables, settings, and capabilities when deleting the plugin',
            'setting_purge_help' => 'Unchecked by default. Warning: enabling this permanently deletes all 8 smatch_* database tables, settings, and custom capabilities when you delete the plugin. Deactivating always keeps your data.',
            'btn_save_settings' => 'Save Settings',
            'col_id' => '#ID',
            'col_supplier' => 'Supplier',
            'col_po' => 'PO Ref',
            'col_line' => 'Line',
            'col_sku' => 'SKU',
            'col_uom_pack' => 'UOM / Pack',
            'col_date' => 'Date',
            'col_currency' => 'Currency',
            'col_status' => 'Status',
            'col_qty' => 'Qty (Canon)',
            'col_total' => 'Total',
            'col_actions' => 'Actions',
            'col_receipt' => 'Receipt Ref',
            'col_type' => 'Event Type',
            'col_invoice' => 'Invoice Ref',
            'col_evidence' => 'Evidence',
            'col_preview_action' => 'Action',
            'col_notices' => 'Notices',
            'no_records' => 'No records yet. Use Load Sample Case on Overview or import a CSV batch.',
            'pagination_showing' => 'Showing %1$d–%2$d of %3$d',
            'btn_prev' => 'Previous',
            'btn_next' => 'Next',
            'status_pending' => 'PENDING',
            'status_matched' => 'MATCHED',
            'status_matched_rounding' => 'MATCHED (ROUNDING)',
            'status_hold' => 'HOLD',
            'status_open' => 'OPEN',
            'status_partial' => 'PARTIALLY MATCHED',
            'status_closed' => 'CLOSED',
            'status_cancelled' => 'CANCELLED',
            'event_receipt' => 'RECEIPT',
            'event_return' => 'RETURN',
            'event_reversal' => 'REVERSAL',
            'preview_action_new' => 'NEW',
            'preview_action_warning' => 'WARNING',
            'preview_action_skip' => 'IDEMPOTENT SKIP',
            'preview_action_conflict' => 'CONFLICT',
            'msg_sample_loaded' => 'Sample loaded: %1$d new PO lines, %2$d new receipts, %3$d new invoices.',
            'msg_sample_already_loaded' => 'Sample data is already loaded.',
            'msg_sample_removed' => 'Sample data removed (SUP-SAMPLE): %1$d PO(s), %2$d receipt(s), %3$d invoice(s).',
            'msg_sample_none_to_remove' => 'No sample data (SUP-SAMPLE) found to remove.',
            'msg_po_preview' => 'PO Dry-Run Preview: %1$d total rows (%2$d new, %3$d idempotent skipped).',
            'msg_po_committed' => 'PO Import Committed: %1$d total rows (%2$d new, %3$d idempotent skipped).',
            'msg_receipt_preview' => 'Receipt Dry-Run Preview: %1$d total rows (%2$d new, %3$d idempotent skipped).',
            'msg_receipt_committed' => 'Receipts Appended: %1$d total rows (%2$d new, %3$d idempotent skipped).',
            'msg_receipt_manual' => 'Ledger event recorded (%1$d new, %2$d skipped).',
            'msg_preview_blocked' => 'Preview blocked: %1$d conflict(s) detected (%2$d new, %3$d warnings, %4$d skipped).',
            'msg_preview_ready' => 'Dry-Run Preview ready: %1$d new, %2$d warnings, %3$d idempotent skipped.',
            'msg_invoices_committed' => 'Invoices committed: %1$d inserted, %2$d skipped.',
            'msg_invalid_invoice_id' => 'Invalid invoice ID.',
            'msg_invoice_evaluated' => 'Invoice %1$s evaluated: %2$s.',
            'msg_settings_saved' => 'Settings saved.',
            'msg_csv_too_large_js' => 'CSV exceeds 5 MiB safety limit.',
            'reason_DUPLICATE_BUSINESS_FINGERPRINT' => 'Duplicate invoice content: another invoice with identical supplier, date, currency, totals, and lines already exists. Verify for duplicate billing.',
            'reason_DUPLICATE_INVOICE_EXACT' => 'Exact duplicate of an already stored invoice (same invoice_ref and payload); safely skipped.',
            'reason_DUPLICATE_INVOICE_REF_CONFLICT' => 'An invoice with this invoice_ref already exists with different amounts or lines; resolve conflict before committing.',
            'reason_HEADER_TOTAL_MISMATCH' => 'Header math mismatch: subtotal + tax + shipping does not equal total_amount. Request a corrected invoice CSV.',
            'reason_HEADER_SUBTOTAL_MISMATCH' => 'Header subtotal differs from the sum of invoice lines by more than 1 minor unit. Re-check header and line totals.',
            'reason_HEADER_SUBTOTAL_ROUNDING_APPLIED' => 'Header subtotal differs from the sum of invoice lines by 1 minor unit (within rounding tolerance).',
            'reason_NON_LINE_TAX_PRESENT' => 'Non-zero tax_amount recorded on header as pass-through metadata (no tax compliance certification).',
            'reason_NON_LINE_SHIPPING_PRESENT' => 'Non-zero shipping_amount recorded on header as pass-through metadata.',
            'reason_INVOICE_LINE_MATH_MISMATCH' => 'Line calculation mismatch: qty * unit_price does not equal line_amount. Ask supplier to correct the line.',
            'reason_PO_LINE_NOT_FOUND' => 'Referenced PO line does not exist for this supplier. Import the missing PO line first or fix po_ref / po_line_ref.',
            'reason_PO_CANCELLED' => 'Purchase Order is marked CANCELLED and cannot accept invoices.',
            'reason_CURRENCY_MISMATCH' => 'Invoice currency does not match the Purchase Order currency. Re-issue invoice in the PO currency.',
            'reason_LINE_VARIANCE_EXCEEDS_CAP' => 'Billed line amount differs from expected (qty * PO unit price) by more than 1 minor unit. Check unit price, pack factor, or invoice amount.',
            'reason_LINE_ROUNDING_APPLIED' => 'Line amount includes a 1-minor-unit rounding variance (within tolerance).',
            'reason_SKU_MISMATCH' => 'Invoice SKU does not match the Purchase Order line SKU. Verify the billed item.',
            'reason_PACK_FACTOR_UOM_MISMATCH' => 'UOM or pack_factor conflicts with the Purchase Order line definition. Align uom and pack_factor with the PO.',
            'reason_NO_RECEIPTS_FOUND' => 'No positive goods receipt exists yet for this PO line. Append a RECEIPT in the Receipts Ledger and re-reconcile.',
            'reason_QTY_EXCEEDS_PO_ORDERED' => 'Cumulative billed quantity (prior allocations + this invoice) exceeds the PO ordered quantity.',
            'reason_RECEIPT_DEFICIT_AFTER_REVERSAL' => 'Available received quantity is zero or negative after RETURN/REVERSAL events. Post replacement receipts before reconciling.',
            'reason_QTY_EXCEEDS_AVAILABLE_RECEIPT' => 'Billed quantity exceeds unallocated received quantity. Wait for remaining shipments or reduce billed quantity.',
            'reason_INVOICE_ROUNDING_CAP_EXCEEDED' => 'Total rounding variance (sum of absolute line deltas > 1 minor unit or header net delta > 1 minor unit) exceeds cap; offsetting +0.01/-0.01 rows are blocked.',
            'reason_INVOICE_NET_ROUNDING_APPLIED' => 'Invoice header subtotal is within the strict 1-minor-unit net rounding tolerance.',
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function arStrings(): array
    {
        return [
            'plugin_title' => 'Matchbrix — المطابقة الثلاثية للفواتير',
            'safety_badge' => 'للقراءة فقط مع ووكومرس • بدون مدفوعات • بدون تعديل المخزون • بدون اعتماد ضريبي',
            'tab_overview' => 'نظرة عامة وعينة سريعة',
            'tab_pos' => 'أوامر الشراء',
            'tab_receipts' => 'سجل الاستلام',
            'tab_invoices' => 'الفواتير والمطابقة الثلاثية',
            'tab_settings' => 'الإعدادات',
            'kpi_pos' => 'أوامر الشراء',
            'kpi_receipts' => 'حركات الاستلام',
            'kpi_pending' => 'فواتير قيد الانتظار',
            'kpi_matched' => 'مطابقة تامة',
            'kpi_rounding' => 'مطابقة مع تقريب',
            'kpi_hold' => 'معلقة للمراجعة',
            'quick_sample_title' => 'بدء سريع: تحميل حالة تجريبية واقعية',
            'quick_sample_desc' => 'ينشئ مورداً تجريبياً (SUP-SAMPLE)، وأمري شراء، وشحنتين جزئيتين، وفاتورة مطابقة مع تقريب، وفاتورة معلقة بفروقات لتجربة دورة المطابقة الثلاثية فوراً.',
            'btn_load_sample' => 'تحميل العينة التجريبية',
            'btn_remove_sample' => 'إزالة بيانات العينة',
            'confirm_load_sample' => 'هل تريد تحميل بيانات العينة SUP-SAMPLE؟ لن تتأثر بياناتك الحقيقية.',
            'confirm_remove_sample' => 'هل تريد حذف جميع السجلات (أوامر الشراء، الاستلامات، الفواتير، التخصيصات، ونتائج المطابقة) التابعة لرمز المورد SUP-SAMPLE نهائياً؟ ستبقى بياناتك الحقيقية دون مساس.',
            'confirm_commit_po' => 'هل تريد اعتماد وحفظ بنود أمر الشراء هذه في قاعدة البيانات؟',
            'confirm_commit_receipt' => 'هل تريد تسجيل حركات الاستلام هذه نهائياً؟ سجل الاستلام غير قابل للتعديل أو الحذف.',
            'confirm_post_receipt' => 'هل تريد ترحيل حركة الاستلام نهائياً؟ لا يمكن تعديل أو حذف القيود لاحقاً.',
            'confirm_purge_uninstall' => 'تحذير: خيار حذف جميع الجداول عند إزالة الإضافة مفعل. سيؤدي حذف الإضافة إلى مسح 8 جداول وسجلات المطابقة نهائياً. هل تريد الحفظ؟',
            'workflow_title' => 'آلية عمل المطابقة الثلاثية',
            'workflow_step_1' => 'استيراد أوامر الشراء (po_lines.csv) مع معامل التحويل الصريح للوحدات.',
            'workflow_step_2' => 'تسجيل حركات الاستلام أو المرتجعات أو القيود العكسية في سجل غير قابل للتعديل.',
            'workflow_step_3' => 'رفع ملفي رؤوس وبنود الفواتير للمعاينة التجريبية الإلزامية ثم الاعتماد والمطابقة.',
            'workflow_step_4' => 'مراجعة شرح أسباب التعليق بلغة واضحة وتصدير تقرير CSV محمي من حقن الصيغ.',
            'csv_format_note' => "تنسيق CSV: ترميز UTF-8 (مع أو بدون BOM)، schema_version=1.0، التاريخ YYYY-MM-DD، الفاصل العشري '.'، بحد أقصى 5 ميجابايت / 5,000 سطر. استبدل صف المثال (SUP-01) ببياناتك الحقيقية قبل الاستيراد الفعلي.",
            'po_import_title' => 'استيراد بنود أوامر الشراء (po_lines.csv)',
            'po_list_title' => 'أوامر الشراء',
            'po_lines_recent' => 'أحدث بنود أوامر الشراء',
            'btn_preview_po' => 'معاينة CSV لأوامر الشراء',
            'btn_commit_po' => 'استيراد واعتماد أوامر الشراء',
            'btn_template_po' => 'تنزيل قالب CSV (po_lines.csv)',
            'receipt_import_title' => 'استيراد حركات الاستلام (receipt_events.csv)',
            'receipt_manual_title' => 'إضافة حركة استلام مفردة (سجل ثابت)',
            'receipt_list_title' => 'سجل استلام البضائع الثابت',
            'btn_dry_run' => 'معاينة تجريبية',
            'btn_import_receipt' => 'إضافة ملف الاستلام CSV',
            'btn_post_receipt' => 'ترحيل حركة الاستلام',
            'btn_template_receipt' => 'تنزيل قالب CSV (receipt_events.csv)',
            'field_supplier_code' => 'رمز المورد',
            'field_receipt_ref' => 'مرجع الاستلام',
            'field_receipt_line' => 'سطر الاستلام',
            'field_po_ref' => 'مرجع أمر الشراء',
            'field_po_line' => 'سطر أمر الشراء',
            'field_receipt_date' => 'التاريخ (YYYY-MM-DD)',
            'field_event_type' => 'نوع الحركة',
            'field_uom' => 'وحدة القياس',
            'field_pack_factor' => 'معامل التحويل',
            'field_qty_signed' => 'الكمية (سالبة للمرتجع/العكسي)',
            'field_rev_receipt_ref' => 'يعكس مرجع الاستلام',
            'field_rev_line_ref' => 'يعكس سطر الاستلام',
            'inv_upload_title' => 'رفع فواتير الموردين المقترنة (المعاينة التجريبية إلزامية)',
            'inv_headers_file' => 'invoice_headers.csv',
            'inv_lines_file' => 'invoice_lines.csv',
            'btn_preview_invoices' => 'تشغيل المعاينة التجريبية',
            'btn_template_inv_headers' => 'قالب: invoice_headers.csv',
            'btn_template_inv_lines' => 'قالب: invoice_lines.csv',
            'preview_title' => 'نتائج المعاينة التجريبية قبل الاعتماد',
            'preview_expiry_note' => 'تبقى صلاحية رمز تأكيد المعاينة لمدة 15 دقيقة.',
            'preview_no_commit_conflict' => 'الاعتماد معطل لوجود تعارضات في مرجع الفاتورة. صحح التعارضات وأعد المعاينة.',
            'preview_no_commit_skip' => 'لا توجد صفوف جديدة للاعتماد: جميع الفواتير المرفوعة مطابقة تماماً لسجلات محفوظة مسبقاً.',
            'btn_confirm_commit' => 'تأكيد وحفظ الدفعة',
            'btn_export_exceptions' => 'تصدير الفواتير المعلقة CSV (أحدث 500)',
            'inv_list_title' => 'فواتير الموردين ونتائج المطابقة',
            'btn_reconcile' => 'مطابقة الآن',
            'view_evidence' => 'عرض تفاصيل الفروقات',
            'evidence_reasons_heading' => 'التفسير والخطوة التالية المقترحة',
            'evidence_abs_sum' => 'مجموع القيم المطلقة لفروق الأسطر',
            'evidence_billed_sub' => 'المجموع الفرعي المفوتر',
            'evidence_expected_sub' => 'الصافي المتوقع',
            'evidence_net_delta' => 'فرق الترويسة عن المتوقع',
            'evidence_hdr_rows' => 'فرق الترويسة عن مجموع الأسطر',
            'evidence_line_prefix' => 'سطر',
            'evidence_billed' => 'المفوتر',
            'evidence_expected' => 'المتوقع',
            'evidence_delta' => 'الفرق',
            'settings_title' => 'إعدادات العرض والاحتفاظ بالبيانات',
            'setting_language' => 'لغة الواجهة الشخصية',
            'setting_theme' => 'المظهر الشخصي',
            'theme_light' => 'فاتح',
            'theme_dark' => 'داكن',
            'setting_site_admin_section' => 'الإعدادات الافتراضية للموقع والاحتفاظ بالبيانات (للمسؤولين فقط)',
            'setting_apply_site_defaults' => 'تطبيق اللغة والمظهر المحددين كإعداد افتراضي لجميع المستخدمين الجدد في الموقع',
            'setting_purge' => 'حذف جميع الجداول الثمانية والإعدادات والصلاحيات نهائياً عند حذف الإضافة',
            'setting_purge_help' => 'غير مفعل افتراضياً. تحذير: تفعيل هذا الخيار يحذف نهائياً جميع جداول smatch_* الثمانية وإعدادات الإضافة وصلاحياتها عند حذف الإضافة. تعطيل الإضافة يحتفظ دائماً ببياناتك.',
            'btn_save_settings' => 'حفظ الإعدادات',
            'col_id' => 'المعرف',
            'col_supplier' => 'المورد',
            'col_po' => 'أمر الشراء',
            'col_line' => 'البند',
            'col_sku' => 'رمز الصنف',
            'col_uom_pack' => 'الوحدة / التحويل',
            'col_date' => 'التاريخ',
            'col_currency' => 'العملة',
            'col_status' => 'الحالة',
            'col_qty' => 'الكمية القياسية',
            'col_total' => 'الإجمالي',
            'col_actions' => 'الإجراءات',
            'col_receipt' => 'إشعار الاستلام',
            'col_type' => 'نوع الحركة',
            'col_invoice' => 'رقم الفاتورة',
            'col_evidence' => 'الأدلة',
            'col_preview_action' => 'الإجراء',
            'col_notices' => 'التنبيهات',
            'no_records' => 'لا توجد سجلات بعد. استخدم زر تحميل العينة التجريبية أو استورد ملف CSV.',
            'pagination_showing' => 'عرض %1$d–%2$d من %3$d',
            'btn_prev' => 'السابق',
            'btn_next' => 'التالي',
            'status_pending' => 'قيد الانتظار',
            'status_matched' => 'مطابقة تامة',
            'status_matched_rounding' => 'مطابقة مع تقريب',
            'status_hold' => 'معلقة',
            'status_open' => 'مفتوح',
            'status_partial' => 'مطابق جزئياً',
            'status_closed' => 'مغلق',
            'status_cancelled' => 'ملغى',
            'event_receipt' => 'استلام',
            'event_return' => 'مرتجع',
            'event_reversal' => 'قيد عكسي',
            'preview_action_new' => 'جديد',
            'preview_action_warning' => 'تحذير',
            'preview_action_skip' => 'تجاوز متطابق',
            'preview_action_conflict' => 'تعارض',
            'msg_sample_loaded' => 'تم تحميل العينة: %1$d بنود شراء جديدة، %2$d حركات استلام، %3$d فواتير جديدة.',
            'msg_sample_already_loaded' => 'بيانات العينة محملة بالفعل.',
            'msg_sample_removed' => 'تمت إزالة بيانات العينة (SUP-SAMPLE): %1$d أمر شراء، %2$d استلام، %3$d فاتورة.',
            'msg_sample_none_to_remove' => 'لا توجد بيانات عينة (SUP-SAMPLE) لإزالتها.',
            'msg_po_preview' => 'معاينة أوامر الشراء: %1$d صف (%2$d جديد، %3$d متطابق تم تجاوزه).',
            'msg_po_committed' => 'تم اعتماد أوامر الشراء: %1$d صف (%2$d جديد، %3$d متطابق تم تجاوزه).',
            'msg_receipt_preview' => 'معاينة حركات الاستلام: %1$d صف (%2$d جديد، %3$d متطابق تم تجاوزه).',
            'msg_receipt_committed' => 'تم ترحيل الاستلامات: %1$d صف (%2$d جديد، %3$d متطابق تم تجاوزه).',
            'msg_receipt_manual' => 'تم تسجيل حركة المخزون الثابتة (%1$d جديد، %2$d تم تجاوزه).',
            'msg_preview_blocked' => 'تم إيقاف المعاينة: %1$d تعارض (%2$d جديد، %3$d تحذير، %4$d تم تجاوزه).',
            'msg_preview_ready' => 'المعاينة جاهزة للاعتماد: %1$d جديد، %2$d تحذير، %3$d تم تجاوزه.',
            'msg_invoices_committed' => 'تم حفظ الفواتير: %1$d مضافة، %2$d تم تجاوزها.',
            'msg_invalid_invoice_id' => 'معرف الفاتورة غير صالح.',
            'msg_invoice_evaluated' => 'تم تقييم الفاتورة %1$s: %2$s.',
            'msg_settings_saved' => 'تم حفظ الإعدادات.',
            'msg_csv_too_large_js' => 'حجم ملف CSV يتجاوز الحد الأقصى المسموح (5 ميجابايت).',
            'reason_DUPLICATE_BUSINESS_FINGERPRINT' => 'محتوى فاتورة مكرر: توجد فاتورة أخرى مطابقة تماماً في المورد والتاريخ والعملة والإجماليات والأسطر. تحقق من عدم تكرار المطالبة.',
            'reason_DUPLICATE_INVOICE_EXACT' => 'نسخة مطابقة تماماً لفاتورة محفوظة مسبقاً؛ تم تجاوزها بأمان.',
            'reason_DUPLICATE_INVOICE_REF_CONFLICT' => 'يوجد مرجع فاتورة مطابق ببيانات أو مبالغ مختلفة؛ عالج التعارض قبل الاعتماد.',
            'reason_HEADER_TOTAL_MISMATCH' => 'خطأ في إجمالي الترويسة: المجموع الفرعي + الضريبة + الشحن لا يساوي الإجمالي الكلي. اطلب ملف فاتورة مصحح.',
            'reason_HEADER_SUBTOTAL_MISMATCH' => 'المجموع الفرعي في الترويسة يختلف عن مجموع مبالغ الأسطر بأكثر من وحدة فرعية واحدة. راجع الترويسة والأسطر.',
            'reason_HEADER_SUBTOTAL_ROUNDING_APPLIED' => 'فرق وحدة فرعية واحدة بين إجمالي الترويسة ومجموع الأسطر (ضمن حد التقريب).',
            'reason_NON_LINE_TAX_PRESENT' => 'تم تسجيل الضريبة في الترويسة كبيانات إضافية دون اعتماد ضريبي.',
            'reason_NON_LINE_SHIPPING_PRESENT' => 'تم تسجيل تكلفة الشحن في الترويسة كبيانات إضافية.',
            'reason_INVOICE_LINE_MATH_MISMATCH' => 'خطأ حسابي في السطر: الكمية × سعر الوحدة لا يطابق مبلغ السطر المفوتر. اطلب من المورد تصحيح السطر.',
            'reason_PO_LINE_NOT_FOUND' => 'بند أمر الشراء المرجعي غير موجود لهذا المورد. استورد بند أمر الشراء أولاً أو صحح رقم الأمر والبند.',
            'reason_PO_CANCELLED' => 'أمر الشراء ملغى ولا يمكن مطابقة فواتير عليه.',
            'reason_CURRENCY_MISMATCH' => 'عملة الفاتورة لا تطابق عملة أمر الشراء.',
            'reason_LINE_VARIANCE_EXCEEDS_CAP' => 'مبلغ السطر المفوتر يختلف عن المتوقع بأكثر من وحدة فرعية واحدة. راجع سعر الوحدة أو معامل التحويل.',
            'reason_LINE_ROUNDING_APPLIED' => 'يحتوي السطر على فرق تقريب بمقدار وحدة فرعية واحدة (ضمن السماح).',
            'reason_SKU_MISMATCH' => 'رمز الصنف (SKU) في الفاتورة لا يطابق رمز الصنف في أمر الشراء.',
            'reason_PACK_FACTOR_UOM_MISMATCH' => 'وحدة القياس أو معامل التحويل لا يطابق تعريف بند أمر الشراء.',
            'reason_NO_RECEIPTS_FOUND' => 'لا توجد حركات استلام موجبة لهذا البند بعد. سجّل حركة استلام أولاً ثم أعد المطابقة.',
            'reason_QTY_EXCEEDS_PO_ORDERED' => 'الكمية التراكمية المفوترة تتجاوز الكمية المطلوبة في أمر الشراء.',
            'reason_RECEIPT_DEFICIT_AFTER_REVERSAL' => 'الرصيد المتاح للاستلام يساوي صفراً أو سالباً بسبب حركات مرتجع أو قيود عكسية.',
            'reason_QTY_EXCEEDS_AVAILABLE_RECEIPT' => 'الكمية المفوترة تتجاوز الكمية المستلمة المتاحة غير المخصصة حالياً.',
            'reason_INVOICE_ROUNDING_CAP_EXCEEDED' => 'مجموع القيم المطلقة لفروق الأسطر أو فرق الصافي يتجاوز وحدة فرعية واحدة (لا يُسمح بتعويض الفروق المتعاكسة).',
            'reason_INVOICE_NET_ROUNDING_APPLIED' => 'صافي الفاتورة يقع ضمن حد التقريب الصارم (وحدة فرعية واحدة).',
        ];
    }
}
