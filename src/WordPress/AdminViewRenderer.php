<?php

declare(strict_types=1);

namespace SupplierMatch\WordPress;

if (!defined('ABSPATH')) {
    exit;
}

use SupplierMatch\Domain\CurrencyRegistry;
use SupplierMatch\Domain\Math\BigInt;
use SupplierMatch\Domain\Math\Rational;
use Throwable;

/**
 * Escaped, RTL-capable, keyboard-accessible HTML renderer for Matchbrix admin tabs.
 */
final class AdminViewRenderer
{
    /** @var LocaleManager */
    private $locale;

    public function __construct(LocaleManager $locale)
    {
        $this->locale = $locale;
    }

    /**
     * @param array<string, mixed> $vm
     */
    public function render(array $vm): void
    {
        $tab = (string) $vm['active_tab'];
        $dir = $this->locale->getDir();
        $lang = $this->locale->getLang();
        $theme = $this->locale->getTheme();
        $counts = $vm['counts'];
        $adminPostUrl = admin_url('admin-post.php');

        echo '<div class="wrap smatch-app" data-smatch-theme="' . esc_attr($theme) . '" dir="' . esc_attr($dir) . '" lang="' . esc_attr($lang) . '">';
        echo '<header class="smatch-header">';
        echo '<div class="smatch-header-main">';
        echo '<h1 class="smatch-title">' . esc_html($this->locale->t('plugin_title')) . '</h1>';
        echo '<p class="smatch-safety-badge">' . esc_html($this->locale->t('safety_badge')) . '</p>';
        echo '</div>';
        echo '</header>';

        if (is_array($vm['flash'])) {
            $flashType = (string) $vm['flash']['type'];
            $flashClass = $flashType === 'error'
                ? 'smatch-alert-error'
                : ($flashType === 'warning' ? 'smatch-alert-warning' : ($flashType === 'info' ? 'smatch-alert-info' : 'smatch-alert-success'));
            echo '<div class="smatch-alert ' . esc_attr($flashClass) . '" role="status" aria-live="polite">';
            echo '<p>' . esc_html((string) $vm['flash']['message']) . '</p>';
            echo '</div>';
        }

        $tabs = [
            'overview' => $this->locale->t('tab_overview'),
            'purchase-orders' => $this->locale->t('tab_pos'),
            'receipts' => $this->locale->t('tab_receipts'),
            'invoices' => $this->locale->t('tab_invoices'),
            'settings' => $this->locale->t('tab_settings'),
        ];

        echo '<nav class="smatch-tabs" role="tablist" aria-label="' . esc_attr($this->locale->t('plugin_title')) . '">';
        foreach ($tabs as $slug => $label) {
            $url = add_query_arg(['page' => AdminController::PAGE_SLUG, 'tab' => $slug], admin_url('admin.php'));
            $isActive = $slug === $tab;
            echo '<a class="smatch-tab' . ($isActive ? ' is-active' : '') . '" role="tab" aria-selected="' . ($isActive ? 'true' : 'false') . '" href="' . esc_url($url) . '">';
            echo esc_html($label);
            echo '</a>';
        }
        echo '</nav>';

        echo '<main class="smatch-panel" role="tabpanel">';
        if ($tab === 'overview') {
            $this->renderOverview(
                $counts,
                $adminPostUrl,
                (bool) $vm['can_edit'] && (bool) $vm['can_reconcile'],
                !empty($vm['has_sample_data'])
            );
        } elseif ($tab === 'purchase-orders') {
            $this->renderPurchaseOrders(
                $vm['pos'],
                $vm['po_lines'],
                $vm['po_pagination'],
                $adminPostUrl,
                (bool) $vm['can_edit']
            );
        } elseif ($tab === 'receipts') {
            $this->renderReceipts(
                $vm['receipts'],
                $vm['receipt_pagination'],
                $adminPostUrl,
                (bool) $vm['can_edit']
            );
        } elseif ($tab === 'invoices') {
            $this->renderInvoices(
                $vm['invoices'],
                $vm['invoice_pagination'],
                $vm['invoice_preview'],
                $adminPostUrl,
                (bool) $vm['can_edit'],
                (bool) $vm['can_reconcile']
            );
        } elseif ($tab === 'settings') {
            $this->renderSettings((bool) $vm['purge_on_uninstall'], $adminPostUrl, (bool) $vm['can_manage_settings']);
        }
        echo '</main>';
        echo '</div>';
    }

    private function renderOverview(array $counts, string $adminPostUrl, bool $canManageSample, bool $hasSampleData): void
    {
        $cards = [
            ['label' => $this->locale->t('kpi_pos'), 'val' => (int) $counts['po_count'], 'tone' => 'neutral'],
            ['label' => $this->locale->t('kpi_receipts'), 'val' => (int) $counts['receipt_count'], 'tone' => 'neutral'],
            ['label' => $this->locale->t('kpi_pending'), 'val' => (int) $counts['pending'], 'tone' => 'neutral'],
            ['label' => $this->locale->t('kpi_matched'), 'val' => (int) $counts['matched'], 'tone' => 'ok'],
            ['label' => $this->locale->t('kpi_rounding'), 'val' => (int) $counts['matched_with_rounding'], 'tone' => 'ok'],
            ['label' => $this->locale->t('kpi_hold'), 'val' => (int) $counts['hold'], 'tone' => 'warn'],
        ];

        echo '<div class="smatch-kpi-grid">';
        foreach ($cards as $card) {
            echo '<div class="smatch-kpi-card smatch-tone-' . esc_attr($card['tone']) . '">';
            echo '<span class="smatch-kpi-val">' . esc_html((string) $card['val']) . '</span>';
            echo '<span class="smatch-kpi-label">' . esc_html($card['label']) . '</span>';
            echo '</div>';
        }
        echo '</div>';

        echo '<div class="smatch-grid-two">';
        echo '<section class="smatch-card">';
        echo '<h2>' . esc_html($this->locale->t('quick_sample_title')) . '</h2>';
        echo '<p>' . esc_html($this->locale->t('quick_sample_desc')) . '</p>';
        if ($canManageSample) {
            echo '<div class="smatch-form-inline smatch-mt">';
            echo '<form method="post" action="' . esc_url($adminPostUrl) . '">';
            wp_nonce_field('smatch_load_sample');
            echo '<input type="hidden" name="action" value="smatch_load_sample" />';
            echo '<button type="submit" class="button button-primary smatch-btn" data-smatch-confirm="' . esc_attr($this->locale->t('confirm_load_sample')) . '">'
                . esc_html($this->locale->t('btn_load_sample')) . '</button>';
            echo '</form>';

            if ($hasSampleData) {
                echo '<form method="post" action="' . esc_url($adminPostUrl) . '">';
                wp_nonce_field('smatch_remove_sample');
                echo '<input type="hidden" name="action" value="smatch_remove_sample" />';
                echo '<button type="submit" class="button smatch-btn-danger" data-smatch-confirm="' . esc_attr($this->locale->t('confirm_remove_sample')) . '">'
                    . esc_html($this->locale->t('btn_remove_sample')) . '</button>';
                echo '</form>';
            }
            echo '</div>';
        }
        echo '</section>';

        echo '<section class="smatch-card">';
        echo '<h2>' . esc_html($this->locale->t('workflow_title')) . '</h2>';
        echo '<ol class="smatch-steps">';
        echo '<li>' . esc_html($this->locale->t('workflow_step_1')) . '</li>';
        echo '<li>' . esc_html($this->locale->t('workflow_step_2')) . '</li>';
        echo '<li>' . esc_html($this->locale->t('workflow_step_3')) . '</li>';
        echo '<li>' . esc_html($this->locale->t('workflow_step_4')) . '</li>';
        echo '</ol>';
        echo '</section>';
        echo '</div>';
    }

    private function renderPurchaseOrders(
        array $pos,
        array $poLines,
        array $pagination,
        string $adminPostUrl,
        bool $canEdit
    ): void {
        if ($canEdit) {
            echo '<section class="smatch-card">';
            echo '<div class="smatch-card-head">';
            echo '<h2>' . esc_html($this->locale->t('po_import_title')) . '</h2>';
            $this->renderTemplateButton($adminPostUrl, 'po_lines', $this->locale->t('btn_template_po'));
            echo '</div>';
            echo '<form method="post" enctype="multipart/form-data" action="' . esc_url($adminPostUrl) . '" class="smatch-form-inline">';
            wp_nonce_field('smatch_import_po');
            echo '<input type="hidden" name="action" value="smatch_import_po" />';
            echo '<input type="file" name="po_csv" accept=".csv,text/csv" required aria-label="' . esc_attr($this->locale->t('po_import_title')) . '" data-smatch-max-bytes="5242880" />';
            echo '<button type="submit" name="dry_run" value="1" class="button">' . esc_html($this->locale->t('btn_preview_po')) . '</button>';
            echo '<button type="submit" name="dry_run" value="0" class="button button-primary" data-smatch-confirm="' . esc_attr($this->locale->t('confirm_commit_po')) . '">' . esc_html($this->locale->t('btn_commit_po')) . '</button>';
            echo '</form>';
            echo '<p class="smatch-format-note">' . esc_html($this->locale->t('csv_format_note')) . '</p>';
            echo '</section>';
        }

        echo '<section class="smatch-card">';
        echo '<h2>' . esc_html($this->locale->t('po_list_title')) . '</h2>';
        if ($pos === []) {
            echo '<p class="smatch-empty">' . esc_html($this->locale->t('no_records')) . '</p>';
        } else {
            echo '<div class="smatch-table-wrap"><table class="widefat striped smatch-table"><thead><tr>';
            echo '<th>' . esc_html($this->locale->t('col_supplier')) . '</th>';
            echo '<th>' . esc_html($this->locale->t('col_po')) . '</th>';
            echo '<th>' . esc_html($this->locale->t('col_date')) . '</th>';
            echo '<th>' . esc_html($this->locale->t('col_currency')) . '</th>';
            echo '<th>' . esc_html($this->locale->t('col_line')) . '</th>';
            echo '<th>' . esc_html($this->locale->t('col_total')) . '</th>';
            echo '<th>' . esc_html($this->locale->t('col_status')) . '</th>';
            echo '</tr></thead><tbody>';
            foreach ($pos as $po) {
                $currency = (string) $po['currency'];
                $formattedTotal = $this->formatCurrencyAmount((string) $po['ordered_total'], $currency);
                echo '<tr>';
                echo '<td><span class="smatch-ltr" dir="ltr">' . esc_html((string) $po['supplier_code']) . '</span></td>';
                echo '<td><strong><span class="smatch-ltr" dir="ltr">' . esc_html((string) $po['po_ref']) . '</span></strong></td>';
                echo '<td><span class="smatch-ltr" dir="ltr">' . esc_html((string) $po['po_date']) . '</span></td>';
                echo '<td><span class="smatch-ltr" dir="ltr">' . esc_html($currency) . '</span></td>';
                echo '<td><span class="smatch-ltr" dir="ltr">' . esc_html((string) $po['line_count']) . '</span></td>';
                echo '<td><span class="smatch-ltr" dir="ltr">' . esc_html($formattedTotal . ' ' . $currency) . '</span></td>';
                echo '<td><span class="smatch-badge">' . esc_html($this->locale->formatStatus((string) $po['status'])) . '</span></td>';
                echo '</tr>';
            }
            echo '</tbody></table></div>';
            $this->renderPagination('purchase-orders', $pagination);
        }
        echo '</section>';

        if ($poLines !== []) {
            echo '<section class="smatch-card">';
            echo '<h2>' . esc_html($this->locale->t('po_lines_recent')) . '</h2>';
            echo '<div class="smatch-table-wrap"><table class="widefat striped smatch-table"><thead><tr>';
            echo '<th>' . esc_html($this->locale->t('col_supplier')) . '</th>';
            echo '<th>' . esc_html($this->locale->t('col_po')) . '</th>';
            echo '<th>' . esc_html($this->locale->t('col_line')) . '</th>';
            echo '<th>' . esc_html($this->locale->t('col_sku')) . '</th>';
            echo '<th>' . esc_html($this->locale->t('col_uom_pack')) . '</th>';
            echo '<th>' . esc_html($this->locale->t('col_qty')) . '</th>';
            echo '<th>' . esc_html($this->locale->t('col_total')) . '</th>';
            echo '</tr></thead><tbody>';
            foreach ($poLines as $pl) {
                $currency = (string) $pl['currency'];
                $formattedAmount = $this->formatCurrencyAmount((string) $pl['line_amount_ordered'], $currency);
                $packDisplay = (string) $pl['ordered_uom'] . ' x '
                    . $this->formatQuantity((string) $pl['pack_factor'])
                    . ' -> ' . (string) $pl['canonical_uom'];
                $qtyDisplay = $this->formatQuantity((string) $pl['qty_ordered_canonical'])
                    . ' ' . (string) $pl['canonical_uom'];

                echo '<tr>';
                echo '<td><span class="smatch-ltr" dir="ltr">' . esc_html((string) $pl['supplier_code']) . '</span></td>';
                echo '<td><span class="smatch-ltr" dir="ltr">' . esc_html((string) $pl['po_ref']) . '</span></td>';
                echo '<td><span class="smatch-ltr" dir="ltr">' . esc_html((string) $pl['po_line_ref']) . '</span></td>';
                echo '<td><span class="smatch-ltr" dir="ltr">' . esc_html((string) $pl['sku']) . '</span></td>';
                echo '<td><span class="smatch-ltr" dir="ltr">' . esc_html($packDisplay) . '</span></td>';
                echo '<td><span class="smatch-ltr" dir="ltr">' . esc_html($qtyDisplay) . '</span></td>';
                echo '<td><span class="smatch-ltr" dir="ltr">' . esc_html($formattedAmount . ' ' . $currency) . '</span></td>';
                echo '</tr>';
            }
            echo '</tbody></table></div>';
            echo '</section>';
        }
    }

    private function renderReceipts(array $receipts, array $pagination, string $adminPostUrl, bool $canEdit): void
    {
        if ($canEdit) {
            echo '<div class="smatch-grid-two">';
            echo '<section class="smatch-card">';
            echo '<div class="smatch-card-head">';
            echo '<h2>' . esc_html($this->locale->t('receipt_import_title')) . '</h2>';
            $this->renderTemplateButton($adminPostUrl, 'receipt_events', $this->locale->t('btn_template_receipt'));
            echo '</div>';
            echo '<form method="post" enctype="multipart/form-data" action="' . esc_url($adminPostUrl) . '" class="smatch-form-stack">';
            wp_nonce_field('smatch_import_receipt_csv');
            echo '<input type="hidden" name="action" value="smatch_import_receipt_csv" />';
            echo '<input type="file" name="receipt_csv" accept=".csv,text/csv" required aria-label="' . esc_attr($this->locale->t('receipt_import_title')) . '" data-smatch-max-bytes="5242880" />';
            echo '<div class="smatch-form-inline"><button type="submit" name="dry_run" value="1" class="button">' . esc_html($this->locale->t('btn_dry_run')) . '</button>';
            echo '<button type="submit" name="dry_run" value="0" class="button button-primary" data-smatch-confirm="' . esc_attr($this->locale->t('confirm_commit_receipt')) . '">' . esc_html($this->locale->t('btn_import_receipt')) . '</button></div>';
            echo '</form>';
            echo '<p class="smatch-format-note">' . esc_html($this->locale->t('csv_format_note')) . '</p>';
            echo '</section>';

            echo '<section class="smatch-card">';
            echo '<h2>' . esc_html($this->locale->t('receipt_manual_title')) . '</h2>';
            echo '<form method="post" action="' . esc_url($adminPostUrl) . '" class="smatch-manual-grid">';
            wp_nonce_field('smatch_post_receipt_manual');
            echo '<input type="hidden" name="action" value="smatch_post_receipt_manual" />';
            echo '<label>' . esc_html($this->locale->t('field_supplier_code')) . ' <input type="text" name="supplier_code" required placeholder="SUP-SAMPLE" dir="ltr" /></label>';
            echo '<label>' . esc_html($this->locale->t('field_receipt_ref')) . ' <input type="text" name="receipt_ref" required placeholder="GRN-100" dir="ltr" /></label>';
            echo '<label>' . esc_html($this->locale->t('field_receipt_line')) . ' <input type="text" name="receipt_line_ref" required value="1" dir="ltr" /></label>';
            echo '<label>' . esc_html($this->locale->t('field_po_ref')) . ' <input type="text" name="po_ref" required placeholder="PO-DEMO-1001" dir="ltr" /></label>';
            echo '<label>' . esc_html($this->locale->t('field_po_line')) . ' <input type="text" name="po_line_ref" required value="L1" dir="ltr" /></label>';
            echo '<label>' . esc_html($this->locale->t('field_receipt_date')) . ' <input type="date" name="receipt_date" required value="' . esc_attr(gmdate('Y-m-d')) . '" dir="ltr" /></label>';
            echo '<label>' . esc_html($this->locale->t('field_event_type')) . ' <select name="event_type">';
            echo '<option value="RECEIPT">' . esc_html($this->locale->formatStatus('RECEIPT')) . '</option>';
            echo '<option value="RETURN">' . esc_html($this->locale->formatStatus('RETURN')) . '</option>';
            echo '<option value="REVERSAL">' . esc_html($this->locale->formatStatus('REVERSAL')) . '</option>';
            echo '</select></label>';
            echo '<label>' . esc_html($this->locale->t('field_uom')) . ' <input type="text" name="uom" required value="PCS" dir="ltr" /></label>';
            echo '<label>' . esc_html($this->locale->t('field_pack_factor')) . ' <input type="text" name="pack_factor" required value="1" dir="ltr" /></label>';
            echo '<label>' . esc_html($this->locale->t('field_qty_signed')) . ' <input type="text" name="qty" required placeholder="6" dir="ltr" /></label>';
            echo '<label>' . esc_html($this->locale->t('field_rev_receipt_ref')) . ' <input type="text" name="reverses_receipt_ref" dir="ltr" /></label>';
            echo '<label>' . esc_html($this->locale->t('field_rev_line_ref')) . ' <input type="text" name="reverses_receipt_line_ref" dir="ltr" /></label>';
            echo '<div class="smatch-span-full"><button type="submit" class="button button-primary" data-smatch-confirm="' . esc_attr($this->locale->t('confirm_post_receipt')) . '">' . esc_html($this->locale->t('btn_post_receipt')) . '</button></div>';
            echo '</form>';
            echo '</section>';
            echo '</div>';
        }

        echo '<section class="smatch-card">';
        echo '<h2>' . esc_html($this->locale->t('receipt_list_title')) . '</h2>';
        if ($receipts === []) {
            echo '<p class="smatch-empty">' . esc_html($this->locale->t('no_records')) . '</p>';
        } else {
            echo '<div class="smatch-table-wrap"><table class="widefat striped smatch-table"><thead><tr>';
            echo '<th>' . esc_html($this->locale->t('col_id')) . '</th>';
            echo '<th>' . esc_html($this->locale->t('col_supplier')) . '</th>';
            echo '<th>' . esc_html($this->locale->t('col_receipt')) . '</th>';
            echo '<th>' . esc_html($this->locale->t('col_po')) . '</th>';
            echo '<th>' . esc_html($this->locale->t('col_date')) . '</th>';
            echo '<th>' . esc_html($this->locale->t('col_type')) . '</th>';
            echo '<th>' . esc_html($this->locale->t('col_qty')) . '</th>';
            echo '</tr></thead><tbody>';
            foreach ($receipts as $r) {
                $qtyDisplay = $this->formatQuantity((string) $r['qty_canonical']) . ' ' . (string) $r['canonical_uom'];
                echo '<tr>';
                echo '<td><span class="smatch-ltr" dir="ltr">' . esc_html((string) $r['id']) . '</span></td>';
                echo '<td><span class="smatch-ltr" dir="ltr">' . esc_html((string) $r['supplier_code']) . '</span></td>';
                echo '<td><strong><span class="smatch-ltr" dir="ltr">' . esc_html((string) $r['receipt_ref'] . ' / ' . (string) $r['receipt_line_ref']) . '</span></strong></td>';
                echo '<td><span class="smatch-ltr" dir="ltr">' . esc_html((string) $r['po_ref'] . ' / ' . (string) $r['po_line_ref']) . '</span></td>';
                echo '<td><span class="smatch-ltr" dir="ltr">' . esc_html((string) $r['receipt_date']) . '</span></td>';
                echo '<td><span class="smatch-badge">' . esc_html($this->locale->formatStatus((string) $r['event_type'])) . '</span></td>';
                echo '<td><span class="smatch-ltr" dir="ltr">' . esc_html($qtyDisplay) . '</span></td>';
                echo '</tr>';
            }
            echo '</tbody></table></div>';
            $this->renderPagination('receipts', $pagination);
        }
        echo '</section>';
    }

    private function renderInvoices(
        array $invoices,
        array $pagination,
        ?array $preview,
        string $adminPostUrl,
        bool $canEdit,
        bool $canReconcile
    ): void {
        if ($canEdit) {
            echo '<section class="smatch-card">';
            echo '<div class="smatch-card-head">';
            echo '<h2>' . esc_html($this->locale->t('inv_upload_title')) . '</h2>';
            echo '<div class="smatch-template-bar">';
            $this->renderTemplateButton($adminPostUrl, 'invoice_headers', $this->locale->t('btn_template_inv_headers'));
            $this->renderTemplateButton($adminPostUrl, 'invoice_lines', $this->locale->t('btn_template_inv_lines'));
            echo '</div>';
            echo '</div>';
            echo '<form method="post" enctype="multipart/form-data" action="' . esc_url($adminPostUrl) . '" class="smatch-form-inline">';
            wp_nonce_field('smatch_preview_invoices');
            echo '<input type="hidden" name="action" value="smatch_preview_invoices" />';
            echo '<label><span class="smatch-ltr" dir="ltr">' . esc_html($this->locale->t('inv_headers_file')) . '</span> <input type="file" name="invoice_headers_csv" accept=".csv,text/csv" required data-smatch-max-bytes="5242880" /></label>';
            echo '<label><span class="smatch-ltr" dir="ltr">' . esc_html($this->locale->t('inv_lines_file')) . '</span> <input type="file" name="invoice_lines_csv" accept=".csv,text/csv" required data-smatch-max-bytes="5242880" /></label>';
            echo '<button type="submit" class="button button-primary">' . esc_html($this->locale->t('btn_preview_invoices')) . '</button>';
            echo '</form>';
            echo '<p class="smatch-format-note">' . esc_html($this->locale->t('csv_format_note')) . '</p>';
            echo '</section>';
        }

        if (is_array($preview)) {
            echo '<section class="smatch-card smatch-preview-box">';
            echo '<h2>' . esc_html($this->locale->t('preview_title')) . '</h2>';
            echo '<p class="smatch-format-note">' . esc_html($this->locale->t('preview_expiry_note')) . '</p>';
            echo '<div class="smatch-table-wrap"><table class="widefat striped smatch-table"><thead><tr>';
            echo '<th>' . esc_html($this->locale->t('col_supplier')) . '</th>';
            echo '<th>' . esc_html($this->locale->t('col_invoice')) . '</th>';
            echo '<th>' . esc_html($this->locale->t('col_date')) . '</th>';
            echo '<th>' . esc_html($this->locale->t('col_total')) . '</th>';
            echo '<th>' . esc_html($this->locale->t('col_preview_action')) . '</th>';
            echo '<th>' . esc_html($this->locale->t('col_notices')) . '</th>';
            echo '</tr></thead><tbody>';
            foreach ($preview['items'] as $item) {
                $currency = (string) $item['currency'];
                $formattedTotal = $this->formatCurrencyAmount((string) $item['total_amount'], $currency);
                $noticeTexts = [];
                foreach ((array) $item['notices'] as $noticeCode) {
                    $noticeTexts[] = $this->locale->formatReasonCode((string) $noticeCode);
                }
                echo '<tr>';
                echo '<td><span class="smatch-ltr" dir="ltr">' . esc_html((string) $item['supplier_code']) . '</span></td>';
                echo '<td><span class="smatch-ltr" dir="ltr">' . esc_html((string) $item['invoice_ref']) . '</span></td>';
                echo '<td><span class="smatch-ltr" dir="ltr">' . esc_html((string) $item['invoice_date']) . '</span></td>';
                echo '<td><span class="smatch-ltr" dir="ltr">' . esc_html($formattedTotal . ' ' . $currency) . '</span></td>';
                echo '<td><span class="smatch-badge">' . esc_html($this->locale->formatStatus((string) $item['action'])) . '</span></td>';
                echo '<td>' . ($noticeTexts !== [] ? esc_html(implode(' ', $noticeTexts)) : '—') . '</td>';
                echo '</tr>';
            }
            echo '</tbody></table></div>';

            if (!empty($preview['can_commit']) && $canEdit) {
                echo '<form method="post" action="' . esc_url($adminPostUrl) . '" class="smatch-mt">';
                wp_nonce_field('smatch_commit_invoices');
                echo '<input type="hidden" name="action" value="smatch_commit_invoices" />';
                echo '<input type="hidden" name="preview_token" value="' . esc_attr((string) $preview['preview_token']) . '" />';
                echo '<button type="submit" class="button button-primary">' . esc_html($this->locale->t('btn_confirm_commit')) . '</button>';
                echo '</form>';
            } elseif (empty($preview['can_commit'])) {
                $reasonKey = !empty($preview['conflict_count'])
                    ? 'preview_no_commit_conflict'
                    : 'preview_no_commit_skip';
                echo '<p class="smatch-empty smatch-mt">' . esc_html($this->locale->t($reasonKey)) . '</p>';
            }
            echo '</section>';
        }

        echo '<section class="smatch-card">';
        echo '<div class="smatch-card-head">';
        echo '<h2>' . esc_html($this->locale->t('inv_list_title')) . '</h2>';
        echo '<form method="post" action="' . esc_url($adminPostUrl) . '">';
        wp_nonce_field('smatch_export_exceptions');
        echo '<input type="hidden" name="action" value="smatch_export_exceptions" />';
        echo '<button type="submit" class="button">' . esc_html($this->locale->t('btn_export_exceptions')) . '</button>';
        echo '</form>';
        echo '</div>';

        if ($invoices === []) {
            echo '<p class="smatch-empty">' . esc_html($this->locale->t('no_records')) . '</p>';
        } else {
            echo '<div class="smatch-table-wrap"><table class="widefat striped smatch-table"><thead><tr>';
            echo '<th>' . esc_html($this->locale->t('col_supplier')) . '</th>';
            echo '<th>' . esc_html($this->locale->t('col_invoice')) . '</th>';
            echo '<th>' . esc_html($this->locale->t('col_date')) . '</th>';
            echo '<th>' . esc_html($this->locale->t('col_total')) . '</th>';
            echo '<th>' . esc_html($this->locale->t('col_status')) . '</th>';
            echo '<th>' . esc_html($this->locale->t('col_evidence')) . '</th>';
            echo '<th>' . esc_html($this->locale->t('col_actions')) . '</th>';
            echo '</tr></thead><tbody>';

            foreach ($invoices as $inv) {
                $status = (string) $inv['status'];
                $currency = (string) $inv['currency'];
                $formattedTotal = $this->formatCurrencyAmount((string) $inv['total_amount'], $currency);
                $tone = $status === 'HOLD' ? 'warn' : ($status === 'PENDING' ? 'neutral' : 'ok');
                $evidence = $inv['evidence_json'] ? json_decode((string) $inv['evidence_json'], true) : null;

                echo '<tr>';
                echo '<td><span class="smatch-ltr" dir="ltr">' . esc_html((string) $inv['supplier_code']) . '</span></td>';
                echo '<td><strong><span class="smatch-ltr" dir="ltr">' . esc_html((string) $inv['invoice_ref']) . '</span></strong></td>';
                echo '<td><span class="smatch-ltr" dir="ltr">' . esc_html((string) $inv['invoice_date']) . '</span></td>';
                echo '<td><span class="smatch-ltr" dir="ltr">' . esc_html($formattedTotal . ' ' . $currency) . '</span></td>';
                echo '<td><span class="smatch-badge smatch-tone-' . esc_attr($tone) . '">' . esc_html($this->locale->formatStatus($status)) . '</span></td>';
                echo '<td>';
                if (is_array($evidence)) {
                    $scale = isset($evidence['minor_unit_scale'])
                        ? (int) $evidence['minor_unit_scale']
                        : $this->safeScaleFor($currency);
                    $blockingCodes = isset($evidence['blocking_codes']) ? (array) $evidence['blocking_codes'] : [];
                    $infoCodes = isset($evidence['info_codes']) ? (array) $evidence['info_codes'] : [];
                    $codes = array_merge($blockingCodes, $infoCodes);

                    echo '<details class="smatch-evidence-details"><summary>' . esc_html($this->locale->t('view_evidence'));
                    if ($codes !== []) {
                        echo ' <span class="smatch-ltr" dir="ltr">(' . esc_html(implode(', ', $codes)) . ')</span>';
                    }
                    echo '</summary>';
                    echo '<div class="smatch-evidence-body">';

                    if ($codes !== []) {
                        echo '<p><strong>' . esc_html($this->locale->t('evidence_reasons_heading')) . ':</strong></p>';
                        echo '<ul class="smatch-reasons-list">';
                        foreach ($codes as $codeStr) {
                            $codeKey = (string) $codeStr;
                            echo '<li><code class="smatch-ltr" dir="ltr">' . esc_html($codeKey) . '</code> — '
                                . esc_html($this->locale->formatReasonCode($codeKey)) . '</li>';
                        }
                        echo '</ul>';
                    }

                    $billedSubDisplay = $this->formatMinorIntegerDisplay($evidence['invoice_subtotal_minor'] ?? 0, $scale, $currency);
                    $expectedSubDisplay = array_key_exists('expected_invoice_net_minor', $evidence) && $evidence['expected_invoice_net_minor'] !== null
                        ? $this->formatMinorIntegerDisplay($evidence['expected_invoice_net_minor'], $scale, $currency)
                        : '—';
                    $netDeltaDisplay = array_key_exists('header_vs_expected_net_delta_minor', $evidence) && $evidence['header_vs_expected_net_delta_minor'] !== null
                        ? $this->formatMinorIntegerDisplay($evidence['header_vs_expected_net_delta_minor'], $scale, $currency, true)
                        : '—';
                    $absSumDisplay = $this->formatMinorIntegerDisplay($evidence['sum_abs_line_delta_minor'] ?? 0, $scale, $currency);
                    $hdrRowsDisplay = $this->formatMinorIntegerDisplay($evidence['header_vs_rows_delta_minor'] ?? 0, $scale, $currency, true);

                    echo '<p class="smatch-mt"><strong>' . esc_html($this->locale->t('evidence_billed_sub')) . ':</strong> <span class="smatch-ltr" dir="ltr">' . esc_html($billedSubDisplay) . '</span>'
                        . ' | <strong>' . esc_html($this->locale->t('evidence_expected_sub')) . ':</strong> <span class="smatch-ltr" dir="ltr">' . esc_html($expectedSubDisplay) . '</span>'
                        . ' | <strong>' . esc_html($this->locale->t('evidence_net_delta')) . ':</strong> <span class="smatch-ltr" dir="ltr">' . esc_html($netDeltaDisplay) . '</span>'
                        . ' | <strong>' . esc_html($this->locale->t('evidence_abs_sum')) . ':</strong> <span class="smatch-ltr" dir="ltr">' . esc_html($absSumDisplay) . '</span>'
                        . ' | <strong>' . esc_html($this->locale->t('evidence_hdr_rows')) . ':</strong> <span class="smatch-ltr" dir="ltr">' . esc_html($hdrRowsDisplay) . '</span></p>';

                    if (!empty($evidence['lines']) && is_array($evidence['lines'])) {
                        echo '<ul class="smatch-evidence-list">';
                        foreach ($evidence['lines'] as $el) {
                            $lineBilled = $this->formatMinorIntegerDisplay($el['billed_minor'] ?? 0, $scale, $currency);
                            $lineExpected = array_key_exists('expected_rounded_minor', $el) && $el['expected_rounded_minor'] !== null
                                ? $this->formatMinorIntegerDisplay($el['expected_rounded_minor'], $scale, $currency)
                                : '—';
                            $lineDelta = array_key_exists('delta_minor', $el) && $el['delta_minor'] !== null
                                ? $this->formatMinorIntegerDisplay($el['delta_minor'], $scale, $currency, true)
                                : '—';
                            echo '<li>' . esc_html($this->locale->t('evidence_line_prefix')) . ' <span class="smatch-ltr" dir="ltr">' . esc_html((string) $el['invoice_line_ref'])
                                . ' (' . esc_html((string) $el['po_ref'] . '/' . (string) $el['po_line_ref']) . ')</span>'
                                . ': ' . esc_html($this->locale->t('evidence_billed')) . '=<span class="smatch-ltr" dir="ltr">' . esc_html($lineBilled) . '</span>'
                                . ', ' . esc_html($this->locale->t('evidence_expected')) . '=<span class="smatch-ltr" dir="ltr">' . esc_html($lineExpected) . '</span>'
                                . ', ' . esc_html($this->locale->t('evidence_delta')) . '=<span class="smatch-ltr" dir="ltr">' . esc_html($lineDelta) . '</span>';
                            if (!empty($el['codes']) && is_array($el['codes'])) {
                                echo ' <span class="smatch-ltr" dir="ltr">[' . esc_html(implode(', ', $el['codes'])) . ']</span>';
                            }
                            echo '</li>';
                        }
                        echo '</ul>';
                    }
                    echo '</div></details>';
                } else {
                    echo '—';
                }
                echo '</td>';
                echo '<td>';
                if ($canReconcile && in_array($status, ['PENDING', 'HOLD'], true)) {
                    echo '<form method="post" action="' . esc_url($adminPostUrl) . '">';
                    wp_nonce_field('smatch_reconcile_invoice');
                    echo '<input type="hidden" name="action" value="smatch_reconcile_invoice" />';
                    echo '<input type="hidden" name="invoice_id" value="' . esc_attr((string) $inv['id']) . '" />';
                    echo '<button type="submit" class="button button-small button-primary">' . esc_html($this->locale->t('btn_reconcile')) . '</button>';
                    echo '</form>';
                } else {
                    echo '—';
                }
                echo '</td>';
                echo '</tr>';
            }

            echo '</tbody></table></div>';
            $this->renderPagination('invoices', $pagination);
        }
        echo '</section>';
    }

    private function renderSettings(bool $purgeOnUninstall, string $adminPostUrl, bool $canManageSiteAdmin): void
    {
        echo '<section class="smatch-card">';
        echo '<h2>' . esc_html($this->locale->t('settings_title')) . '</h2>';
        echo '<form id="smatch-settings-form" method="post" action="' . esc_url($adminPostUrl) . '" class="smatch-form-stack">';
        wp_nonce_field('smatch_save_settings');
        echo '<input type="hidden" name="action" value="smatch_save_settings" />';

        echo '<div class="smatch-field">';
        echo '<label for="smatch_ui_language"><strong>' . esc_html($this->locale->t('setting_language')) . '</strong></label>';
        echo '<select id="smatch_ui_language" name="smatch_ui_language">';
        echo '<option value="en"' . selected($this->locale->getLang(), LocaleManager::LANG_EN, false) . '>English (LTR)</option>';
        echo '<option value="ar"' . selected($this->locale->getLang(), LocaleManager::LANG_AR, false) . '>العربية (RTL)</option>';
        echo '</select>';
        echo '</div>';

        echo '<div class="smatch-field">';
        echo '<label for="smatch_ui_theme"><strong>' . esc_html($this->locale->t('setting_theme')) . '</strong></label>';
        echo '<select id="smatch_ui_theme" name="smatch_ui_theme">';
        echo '<option value="light"' . selected($this->locale->getTheme(), LocaleManager::THEME_LIGHT, false) . '>' . esc_html($this->locale->t('theme_light')) . '</option>';
        echo '<option value="dark"' . selected($this->locale->getTheme(), LocaleManager::THEME_DARK, false) . '>' . esc_html($this->locale->t('theme_dark')) . '</option>';
        echo '</select>';
        echo '</div>';

        if ($canManageSiteAdmin) {
            echo '<hr class="smatch-divider" />';
            echo '<h3>' . esc_html($this->locale->t('setting_site_admin_section')) . '</h3>';

            echo '<div class="smatch-field">';
            echo '<label>';
            echo '<input type="checkbox" name="smatch_apply_site_defaults" value="1" /> ';
            echo esc_html($this->locale->t('setting_apply_site_defaults'));
            echo '</label>';
            echo '</div>';

            echo '<div class="smatch-field">';
            echo '<label>';
            echo '<input type="checkbox" id="smatch_purge_on_uninstall" name="smatch_purge_on_uninstall" value="1"' . checked($purgeOnUninstall, true, false) . ' /> ';
            echo esc_html($this->locale->t('setting_purge'));
            echo '</label>';
            echo '<p class="description smatch-purge-warning">' . esc_html($this->locale->t('setting_purge_help')) . '</p>';
            echo '</div>';
        }

        echo '<div><button type="submit" class="button button-primary">' . esc_html($this->locale->t('btn_save_settings')) . '</button></div>';
        echo '</form>';
        echo '</section>';
    }

    private function renderTemplateButton(string $adminPostUrl, string $templateSlug, string $label): void
    {
        echo '<form method="post" action="' . esc_url($adminPostUrl) . '">';
        wp_nonce_field('smatch_download_template');
        echo '<input type="hidden" name="action" value="smatch_download_template" />';
        echo '<input type="hidden" name="template" value="' . esc_attr($templateSlug) . '" />';
        echo '<button type="submit" class="button button-secondary">' . esc_html($label) . '</button>';
        echo '</form>';
    }

    private function renderPagination(string $tab, array $pagination): void
    {
        $total = (int) ($pagination['total'] ?? 0);
        $page = max(1, (int) ($pagination['page'] ?? 1));
        $perPage = max(1, (int) ($pagination['per_page'] ?? 25));
        $totalPages = max(1, (int) ceil($total / $perPage));
        if ($total === 0) {
            return;
        }

        $start = (($page - 1) * $perPage) + 1;
        $end = min($total, $page * $perPage);

        echo '<nav class="smatch-pagination" aria-label="' . esc_attr($tab) . '">';
        echo '<span class="smatch-pagination-info">' . esc_html(sprintf($this->locale->t('pagination_showing'), $start, $end, $total)) . '</span>';
        if ($totalPages > 1) {
            echo '<span class="smatch-pagination-links">';
            if ($page > 1) {
                $prevUrl = add_query_arg(
                    ['page' => AdminController::PAGE_SLUG, 'tab' => $tab, 'smatch_page' => $page - 1],
                    admin_url('admin.php')
                );
                echo '<a class="button" href="' . esc_url($prevUrl) . '">' . esc_html($this->locale->t('btn_prev')) . '</a> ';
            }
            if ($page < $totalPages) {
                $nextUrl = add_query_arg(
                    ['page' => AdminController::PAGE_SLUG, 'tab' => $tab, 'smatch_page' => $page + 1],
                    admin_url('admin.php')
                );
                echo '<a class="button" href="' . esc_url($nextUrl) . '">' . esc_html($this->locale->t('btn_next')) . '</a>';
            }
            echo '</span>';
        }
        echo '</nav>';
    }

    private function safeScaleFor(string $currencyCode): int
    {
        try {
            return CurrencyRegistry::scaleFor($currencyCode);
        } catch (Throwable $exc) {
            return 2;
        }
    }

    /**
     * @param int|string $minor
     */
    private function formatMinorIntegerDisplay($minor, int $scale, string $currencyCode, bool $prefixPlus = false): string
    {
        try {
            $big = BigInt::fromInt((int) $minor);
            $formatted = Rational::formatMinorInteger($big, $scale);
            if ($prefixPlus && $big->isPositive()) {
                $formatted = '+' . $formatted;
            }
            return $formatted . ' ' . $currencyCode;
        } catch (Throwable $exc) {
            return (string) $minor . ' ' . $currencyCode;
        }
    }

    private function formatCurrencyAmount(string $rawDecimal, string $currencyCode): string
    {
        try {
            $scale = CurrencyRegistry::scaleFor($currencyCode);
            return Rational::fromDecimalString($rawDecimal)->formatFixed($scale);
        } catch (Throwable $exc) {
            return $rawDecimal;
        }
    }

    private function formatQuantity(string $rawDecimal): string
    {
        if (strpos($rawDecimal, '.') === false) {
            return $rawDecimal;
        }
        $trimmed = rtrim(rtrim($rawDecimal, '0'), '.');
        return $trimmed === '' || $trimmed === '-' ? '0' : $trimmed;
    }
}
