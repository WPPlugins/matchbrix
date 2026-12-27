<?php

declare(strict_types=1);

namespace SupplierMatch\WordPress;

if (!defined('ABSPATH')) {
    exit;
}

use SupplierMatch\Application\ExportExceptionsCsvService;
use SupplierMatch\Application\ImportInvoicePreviewService;
use SupplierMatch\Application\ImportPoService;
use SupplierMatch\Application\LoadSampleDataService;
use SupplierMatch\Application\PostReceiptService;
use SupplierMatch\Application\ReconcileInvoiceService;
use SupplierMatch\Domain\Exception\InvalidInputException;
use SupplierMatch\Infrastructure\Csv\CsvContract;
use SupplierMatch\Infrastructure\Csv\FormulaSafeCsvExporter;
use SupplierMatch\Infrastructure\Database\InvoiceRepository;
use SupplierMatch\Infrastructure\Database\MatchRunRepository;
use SupplierMatch\Infrastructure\Database\PurchaseOrderRepository;
use SupplierMatch\Infrastructure\Database\ReceiptRepository;
use SupplierMatch\Infrastructure\Database\SupplierRepository;
use Throwable;

/**
 * WordPress admin controller handling menu registration, scoped assets,
 * capability/nonce-protected POST actions, pagination, CSV templates, and exports.
 */
final class AdminController
{
    public const PAGE_SLUG = 'matchbrix';
    private const PER_PAGE = 25;

    /** @var string */
    private $hookSuffix = '';

    /** @var SupplierRepository */
    private $suppliers;

    /** @var PurchaseOrderRepository */
    private $pos;

    /** @var ReceiptRepository */
    private $receipts;

    /** @var InvoiceRepository */
    private $invoices;

    /** @var MatchRunRepository */
    private $matchRuns;

    /** @var ImportPoService */
    private $poService;

    /** @var PostReceiptService */
    private $receiptService;

    /** @var ImportInvoicePreviewService */
    private $invoiceService;

    /** @var ReconcileInvoiceService */
    private $reconcileService;

    /** @var ExportExceptionsCsvService */
    private $exportService;

    /** @var LoadSampleDataService */
    private $sampleService;

    public function __construct(
        SupplierRepository $suppliers,
        PurchaseOrderRepository $pos,
        ReceiptRepository $receipts,
        InvoiceRepository $invoices,
        MatchRunRepository $matchRuns,
        ImportPoService $poService,
        PostReceiptService $receiptService,
        ImportInvoicePreviewService $invoiceService,
        ReconcileInvoiceService $reconcileService,
        ExportExceptionsCsvService $exportService,
        LoadSampleDataService $sampleService
    ) {
        $this->suppliers = $suppliers;
        $this->pos = $pos;
        $this->receipts = $receipts;
        $this->invoices = $invoices;
        $this->matchRuns = $matchRuns;
        $this->poService = $poService;
        $this->receiptService = $receiptService;
        $this->invoiceService = $invoiceService;
        $this->reconcileService = $reconcileService;
        $this->exportService = $exportService;
        $this->sampleService = $sampleService;
    }

    public function registerHooks(): void
    {
        add_action('admin_menu', [$this, 'registerAdminMenu']);
        add_action('admin_enqueue_scripts', [$this, 'enqueueAssets']);

        add_action('admin_post_smatch_load_sample', [$this, 'handleLoadSample']);
        add_action('admin_post_smatch_remove_sample', [$this, 'handleRemoveSample']);
        add_action('admin_post_smatch_import_po', [$this, 'handleImportPo']);
        add_action('admin_post_smatch_import_receipt_csv', [$this, 'handleImportReceiptCsv']);
        add_action('admin_post_smatch_post_receipt_manual', [$this, 'handlePostReceiptManual']);
        add_action('admin_post_smatch_preview_invoices', [$this, 'handlePreviewInvoices']);
        add_action('admin_post_smatch_commit_invoices', [$this, 'handleCommitInvoices']);
        add_action('admin_post_smatch_reconcile_invoice', [$this, 'handleReconcileInvoice']);
        add_action('admin_post_smatch_export_exceptions', [$this, 'handleExportExceptions']);
        add_action('admin_post_smatch_download_template', [$this, 'handleDownloadTemplate']);
        add_action('admin_post_smatch_save_settings', [$this, 'handleSaveSettings']);
    }

    public function registerAdminMenu(): void
    {
        $locale = new LocaleManager(get_current_user_id());
        $menuLabel = $locale->getLang() === LocaleManager::LANG_AR
            ? 'Matchbrix'
            : __('Matchbrix', 'matchbrix');

        $this->hookSuffix = (string) add_submenu_page(
            'woocommerce',
            $menuLabel,
            $menuLabel,
            Capabilities::VIEW_MATCHES,
            self::PAGE_SLUG,
            [$this, 'renderPage']
        );
    }

    public function enqueueAssets(string $hookSuffix): void
    {
        if ($this->hookSuffix === '' || $hookSuffix !== $this->hookSuffix) {
            return;
        }
        $locale = new LocaleManager(get_current_user_id());
        wp_enqueue_style(
            'smatch-admin-css',
            SMATCH_PLUGIN_URL . 'assets/css/admin.css',
            [],
            SMATCH_VERSION
        );
        wp_enqueue_script(
            'smatch-admin-js',
            SMATCH_PLUGIN_URL . 'assets/js/admin.js',
            [],
            SMATCH_VERSION,
            true
        );
        wp_localize_script(
            'smatch-admin-js',
            'smatchAdminL10n',
            [
                'csvTooLarge' => $locale->t('msg_csv_too_large_js'),
                'confirmPurge' => $locale->t('confirm_purge_uninstall'),
            ]
        );
    }

    public function renderPage(): void
    {
        if (!current_user_can(Capabilities::VIEW_MATCHES)) {
            wp_die(esc_html__('You do not have permission to view Matchbrix.', 'matchbrix'), 403);
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab selector
        $rawTab = isset($_GET['tab']) ? sanitize_key(wp_unslash((string) $_GET['tab'])) : 'overview';
        $allowedTabs = ['overview', 'purchase-orders', 'receipts', 'invoices', 'settings'];
        $activeTab = in_array($rawTab, $allowedTabs, true) ? $rawTab : 'overview';

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only pagination selector
        $requestedPage = isset($_GET['smatch_page']) ? absint(wp_unslash((string) $_GET['smatch_page'])) : 1;
        $requestedPage = max(1, $requestedPage);

        $userId = get_current_user_id();
        $locale = new LocaleManager($userId);

        $flash = get_transient('smatch_flash_' . $userId);
        if ($flash !== false) {
            delete_transient('smatch_flash_' . $userId);
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only preview token display
        $previewToken = isset($_GET['preview_token']) ? sanitize_text_field(wp_unslash((string) $_GET['preview_token'])) : '';
        $invoicePreview = null;
        if ($activeTab === 'invoices' && preg_match('/^[0-9a-f]{32}$/', $previewToken) === 1) {
            $storedPreview = get_transient('smatch_ui_preview_view_' . $userId . '_' . $previewToken);
            if (is_array($storedPreview)) {
                $invoicePreview = $storedPreview;
            }
        }

        $perPage = self::PER_PAGE;

        $poTotal = $activeTab === 'purchase-orders' ? $this->pos->countPos() : 0;
        $poPage = $activeTab === 'purchase-orders'
            ? min($requestedPage, max(1, (int) ceil($poTotal / $perPage)))
            : 1;
        $poOffset = ($poPage - 1) * $perPage;

        $rcptTotal = $activeTab === 'receipts' ? $this->receipts->countAll() : 0;
        $rcptPage = $activeTab === 'receipts'
            ? min($requestedPage, max(1, (int) ceil($rcptTotal / $perPage)))
            : 1;
        $rcptOffset = ($rcptPage - 1) * $perPage;

        $invTotal = $activeTab === 'invoices' ? $this->invoices->countAll() : 0;
        $invPage = $activeTab === 'invoices'
            ? min($requestedPage, max(1, (int) ceil($invTotal / $perPage)))
            : 1;
        $invOffset = ($invPage - 1) * $perPage;

        $renderer = new AdminViewRenderer($locale);
        $renderer->render([
            'active_tab' => $activeTab,
            'flash' => is_array($flash) ? $flash : null,
            'counts' => $this->matchRuns->getDashboardCounts(),
            'has_sample_data' => $this->sampleService->isLoaded(),
            'suppliers' => $this->suppliers->listAll(100),
            'pos' => $activeTab === 'purchase-orders' ? $this->pos->listPosWithSummary($perPage, $poOffset) : [],
            'po_lines' => $activeTab === 'purchase-orders' ? $this->pos->listRecentLines(50) : [],
            'po_pagination' => ['page' => $poPage, 'per_page' => $perPage, 'total' => $poTotal],
            'receipts' => $activeTab === 'receipts' ? $this->receipts->listRecent($perPage, $rcptOffset) : [],
            'receipt_pagination' => ['page' => $rcptPage, 'per_page' => $perPage, 'total' => $rcptTotal],
            'invoices' => $activeTab === 'invoices' ? $this->invoices->listInvoices($perPage, $invOffset) : [],
            'invoice_pagination' => ['page' => $invPage, 'per_page' => $perPage, 'total' => $invTotal],
            'invoice_preview' => $invoicePreview,
            'purge_on_uninstall' => get_option('smatch_purge_on_uninstall', '0') === '1',
            'can_edit' => current_user_can(Capabilities::EDIT_DOCUMENTS),
            'can_reconcile' => current_user_can(Capabilities::RECONCILE_INVOICES),
            'can_manage_settings' => current_user_can('manage_options'),
        ]);
    }

    public function handleLoadSample(): void
    {
        $this->assertPostAction('smatch_load_sample', Capabilities::EDIT_DOCUMENTS);
        if (!current_user_can(Capabilities::RECONCILE_INVOICES)) {
            wp_die(esc_html__('Permission denied.', 'matchbrix'), 403);
        }

        $userId = get_current_user_id();
        $locale = new LocaleManager($userId);

        try {
            $summary = $this->sampleService->load($userId);
            if (!empty($summary['already_loaded'])) {
                $this->setFlash('info', $locale->t('msg_sample_already_loaded'));
            } else {
                $this->setFlash('success', sprintf(
                    $locale->t('msg_sample_loaded'),
                    (int) $summary['po_new'],
                    (int) $summary['receipt_new'],
                    (int) $summary['invoice_new']
                ));
            }
        } catch (Throwable $exc) {
            $this->setFlash('error', $exc->getMessage());
        }

        $this->redirectTab('invoices');
    }

    public function handleRemoveSample(): void
    {
        $this->assertPostAction('smatch_remove_sample', Capabilities::EDIT_DOCUMENTS);
        if (!current_user_can(Capabilities::RECONCILE_INVOICES)) {
            wp_die(esc_html__('Permission denied.', 'matchbrix'), 403);
        }

        $userId = get_current_user_id();
        $locale = new LocaleManager($userId);

        try {
            $res = $this->sampleService->removeSample();
            if (!empty($res['removed'])) {
                $this->setFlash('success', sprintf(
                    $locale->t('msg_sample_removed'),
                    (int) $res['po_removed'],
                    (int) $res['receipt_removed'],
                    (int) $res['invoice_removed']
                ));
            } else {
                $this->setFlash('info', $locale->t('msg_sample_none_to_remove'));
            }
        } catch (Throwable $exc) {
            $this->setFlash('error', $exc->getMessage());
        }

        $this->redirectTab('overview');
    }

    public function handleImportPo(): void
    {
        $this->assertPostAction('smatch_import_po', Capabilities::EDIT_DOCUMENTS);

        $locale = new LocaleManager(get_current_user_id());
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in assertPostAction()
        $dryRun = isset($_POST['dry_run']) && sanitize_text_field(wp_unslash((string) $_POST['dry_run'])) === '1';

        $fileName = '';
        try {
            [$bytes, $fileName] = $this->readUploadedCsv('po_csv');
            $res = $this->poService->import($bytes, $fileName, $dryRun);
            $tpl = $dryRun ? $locale->t('msg_po_preview') : $locale->t('msg_po_committed');
            $this->setFlash('success', sprintf(
                $tpl,
                (int) $res['total_rows'],
                (int) $res['new_count'],
                (int) $res['skip_count']
            ));
        } catch (InvalidInputException $exc) {
            $this->setFlash('error', $this->formatUploadExceptionFlash($exc, 'po_csv', $fileName));
        } catch (Throwable $exc) {
            $this->setFlash('error', $exc->getMessage());
        }

        $this->redirectTab('purchase-orders');
    }

    public function handleImportReceiptCsv(): void
    {
        $this->assertPostAction('smatch_import_receipt_csv', Capabilities::EDIT_DOCUMENTS);

        $locale = new LocaleManager(get_current_user_id());
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in assertPostAction()
        $dryRun = isset($_POST['dry_run']) && sanitize_text_field(wp_unslash((string) $_POST['dry_run'])) === '1';

        $fileName = '';
        try {
            [$bytes, $fileName] = $this->readUploadedCsv('receipt_csv');
            $res = $this->receiptService->importCsv($bytes, $fileName, $dryRun);
            $tpl = $dryRun ? $locale->t('msg_receipt_preview') : $locale->t('msg_receipt_committed');
            $this->setFlash('success', sprintf(
                $tpl,
                (int) $res['total_rows'],
                (int) $res['new_count'],
                (int) $res['skip_count']
            ));
        } catch (InvalidInputException $exc) {
            $this->setFlash('error', $this->formatUploadExceptionFlash($exc, 'receipt_csv', $fileName));
        } catch (Throwable $exc) {
            $this->setFlash('error', $exc->getMessage());
        }

        $this->redirectTab('receipts');
    }

    public function handlePostReceiptManual(): void
    {
        $this->assertPostAction('smatch_post_receipt_manual', Capabilities::EDIT_DOCUMENTS);

        $locale = new LocaleManager(get_current_user_id());
        $fields = [
            'supplier_code',
            'receipt_ref',
            'receipt_line_ref',
            'po_ref',
            'po_line_ref',
            'receipt_date',
            'event_type',
            'reverses_receipt_ref',
            'reverses_receipt_line_ref',
            'uom',
            'pack_factor',
            'qty',
        ];
        $input = [];
        foreach ($fields as $f) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in assertPostAction()
            $input[$f] = isset($_POST[$f]) ? sanitize_text_field(wp_unslash((string) $_POST[$f])) : '';
        }

        try {
            $res = $this->receiptService->postSingleEvent($input);
            $this->setFlash('success', sprintf(
                $locale->t('msg_receipt_manual'),
                (int) $res['new_count'],
                (int) $res['skip_count']
            ));
        } catch (InvalidInputException $exc) {
            $this->setFlash('error', sprintf('[%s] %s', $exc->getErrorCode(), $exc->getMessage()));
        } catch (Throwable $exc) {
            $this->setFlash('error', $exc->getMessage());
        }

        $this->redirectTab('receipts');
    }

    public function handlePreviewInvoices(): void
    {
        $this->assertPostAction('smatch_preview_invoices', Capabilities::EDIT_DOCUMENTS);

        $userId = get_current_user_id();
        $locale = new LocaleManager($userId);
        $extraArgs = [];
        $activeField = 'invoice_headers_csv';
        $activeFile = '';

        try {
            [$hBytes, $hName] = $this->readUploadedCsv('invoice_headers_csv');
            $activeFile = $hName;

            $activeField = 'invoice_lines_csv';
            [$lBytes, $lName] = $this->readUploadedCsv('invoice_lines_csv');
            $activeFile = $hName . ' + ' . $lName;

            $preview = $this->invoiceService->preview($hBytes, $lBytes, $hName, $lName, $userId);

            if ($preview['preview_token'] !== '') {
                set_transient('smatch_ui_preview_view_' . $userId . '_' . $preview['preview_token'], $preview, 900);
                $extraArgs['preview_token'] = $preview['preview_token'];
            }

            if ($preview['conflict_count'] > 0) {
                $this->setFlash('error', sprintf(
                    $locale->t('msg_preview_blocked'),
                    (int) $preview['conflict_count'],
                    (int) $preview['new_count'],
                    (int) $preview['warning_count'],
                    (int) $preview['skip_count']
                ));
            } else {
                $this->setFlash('success', sprintf(
                    $locale->t('msg_preview_ready'),
                    (int) $preview['new_count'],
                    (int) $preview['warning_count'],
                    (int) $preview['skip_count']
                ));
            }
        } catch (InvalidInputException $exc) {
            $this->setFlash('error', $this->formatUploadExceptionFlash($exc, $activeField, $activeFile));
        } catch (Throwable $exc) {
            $this->setFlash('error', $exc->getMessage());
        }

        $this->redirectTab('invoices', $extraArgs);
    }

    public function handleCommitInvoices(): void
    {
        $this->assertPostAction('smatch_commit_invoices', Capabilities::EDIT_DOCUMENTS);

        $userId = get_current_user_id();
        $locale = new LocaleManager($userId);
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in assertPostAction()
        $token = isset($_POST['preview_token']) ? sanitize_text_field(wp_unslash((string) $_POST['preview_token'])) : '';

        try {
            $res = $this->invoiceService->commitFromToken($token, $userId);
            delete_transient('smatch_ui_preview_view_' . $userId . '_' . $token);
            $this->setFlash('success', sprintf(
                $locale->t('msg_invoices_committed'),
                (int) $res['inserted_count'],
                (int) $res['skipped_count']
            ));
        } catch (InvalidInputException $exc) {
            $this->setFlash('error', sprintf('[%s] %s', $exc->getErrorCode(), $exc->getMessage()));
        } catch (Throwable $exc) {
            $this->setFlash('error', $exc->getMessage());
        }

        $this->redirectTab('invoices');
    }

    public function handleReconcileInvoice(): void
    {
        $this->assertPostAction('smatch_reconcile_invoice', Capabilities::RECONCILE_INVOICES);

        $userId = get_current_user_id();
        $locale = new LocaleManager($userId);
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in assertPostAction()
        $invoiceId = isset($_POST['invoice_id']) ? absint(wp_unslash((string) $_POST['invoice_id'])) : 0;
        if ($invoiceId <= 0) {
            $this->setFlash('error', $locale->t('msg_invalid_invoice_id'));
            $this->redirectTab('invoices');
            return;
        }

        try {
            $res = $this->reconcileService->reconcile($invoiceId, $userId);
            $this->setFlash(
                $res->getOutcome() === 'HOLD' ? 'warning' : 'success',
                sprintf($locale->t('msg_invoice_evaluated'), $res->toArray()['invoice_ref'], $locale->formatStatus($res->getOutcome()))
            );
        } catch (Throwable $exc) {
            $this->setFlash('error', $exc->getMessage());
        }

        $this->redirectTab('invoices');
    }

    public function handleExportExceptions(): void
    {
        $this->assertPostAction('smatch_export_exceptions', Capabilities::VIEW_MATCHES);

        $csvBytes = $this->exportService->generateCsvBytes(500);
        $filename = sanitize_file_name('matchbrix-exceptions-' . gmdate('Ymd-His') . '.csv');

        nocache_headers();
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('X-Content-Type-Options: nosniff');
        header('Content-Length: ' . strlen($csvBytes));
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Verified RFC 4180 CWE-1236-neutralized CSV byte stream
        echo $csvBytes;
        exit;
    }

    public function handleDownloadTemplate(): void
    {
        $this->assertPostAction('smatch_download_template', Capabilities::VIEW_MATCHES);

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in assertPostAction()
        $template = isset($_POST['template']) ? sanitize_key(wp_unslash((string) $_POST['template'])) : 'po_lines';
        $templates = self::csvTemplates();
        if (!isset($templates[$template])) {
            $template = 'po_lines';
        }
        $spec = $templates[$template];

        $exporter = new FormulaSafeCsvExporter();
        $csvBytes = $exporter->export($spec['headers'], [$spec['row']], $spec['numeric'], true);
        $filename = sanitize_file_name('matchbrix-template-' . $template . '.csv');

        nocache_headers();
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('X-Content-Type-Options: nosniff');
        header('Content-Length: ' . strlen($csvBytes));
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Verified RFC 4180 CWE-1236-neutralized CSV template byte stream
        echo $csvBytes;
        exit;
    }

    public function handleSaveSettings(): void
    {
        $this->assertPostAction('smatch_save_settings', Capabilities::VIEW_MATCHES);

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in assertPostAction()
        $lang = isset($_POST['smatch_ui_language']) ? sanitize_key(wp_unslash((string) $_POST['smatch_ui_language'])) : 'en';
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in assertPostAction()
        $theme = isset($_POST['smatch_ui_theme']) ? sanitize_key(wp_unslash((string) $_POST['smatch_ui_theme'])) : 'light';

        $cleanLang = $lang === LocaleManager::LANG_AR ? LocaleManager::LANG_AR : LocaleManager::LANG_EN;
        $cleanTheme = $theme === LocaleManager::THEME_DARK ? LocaleManager::THEME_DARK : LocaleManager::THEME_LIGHT;

        $userId = get_current_user_id();
        if ($userId > 0) {
            update_user_meta($userId, 'smatch_ui_language', $cleanLang);
            update_user_meta($userId, 'smatch_ui_theme', $cleanTheme);
        }

        if (current_user_can('manage_options')) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in assertPostAction()
            $applyDefaults = isset($_POST['smatch_apply_site_defaults']) && sanitize_text_field(wp_unslash((string) $_POST['smatch_apply_site_defaults'])) === '1';
            if ($applyDefaults) {
                update_option('smatch_ui_language', $cleanLang, false);
                update_option('smatch_ui_theme', $cleanTheme, false);
            }
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in assertPostAction()
            $rawPurge = isset($_POST['smatch_purge_on_uninstall']) ? sanitize_text_field(wp_unslash((string) $_POST['smatch_purge_on_uninstall'])) : '0';
            $purge = $rawPurge === '1' ? '1' : '0';
            update_option('smatch_purge_on_uninstall', $purge, false);
        }

        $locale = new LocaleManager($userId);
        $this->setFlash('success', $locale->t('msg_settings_saved'));
        $this->redirectTab('settings');
    }

    private function assertPostAction(string $nonceAction, string $capability): void
    {
        $method = isset($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash((string) $_SERVER['REQUEST_METHOD'])) : '';
        if (strtoupper($method) !== 'POST') {
            wp_die(esc_html__('Method not allowed.', 'matchbrix'), 405);
        }
        if (!current_user_can($capability)) {
            wp_die(esc_html__('You do not have permission for this action.', 'matchbrix'), 403);
        }
        check_admin_referer($nonceAction);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function readUploadedCsv(string $fieldName): array
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Callers verify nonce via assertPostAction()
        if (!isset($_FILES[$fieldName]) || !is_array($_FILES[$fieldName])) {
            throw new InvalidInputException('EMPTY_CSV', sprintf('Missing uploaded file for field: %s', esc_html((string) $fieldName)));
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- File upload metadata validated explicitly below
        $file = $_FILES[$fieldName];
        $origName = isset($file['name']) ? sanitize_file_name(wp_unslash((string) $file['name'])) : '';
        $displayFile = $origName !== '' ? $origName : 'upload.csv';

        $err = isset($file['error']) ? (int) $file['error'] : UPLOAD_ERR_NO_FILE;
        if ($err !== UPLOAD_ERR_OK) {
            throw new InvalidInputException(
                'INVALID_INPUT',
                sprintf(
                    'File upload failed for %s (%s): %s',
                    esc_html((string) $fieldName),
                    esc_html((string) $displayFile),
                    esc_html($this->humanizeUploadError($err))
                )
            );
        }

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Server tmp path validated with is_uploaded_file()
        $tmpName = isset($file['tmp_name']) ? (string) $file['tmp_name'] : '';
        if ($tmpName === '' || !is_uploaded_file($tmpName)) {
            throw new InvalidInputException('INVALID_INPUT', sprintf('Invalid upload source for %s.', esc_html((string) $displayFile)));
        }

        $ext = strtolower((string) pathinfo($displayFile, PATHINFO_EXTENSION));
        if ($ext !== 'csv') {
            throw new InvalidInputException(
                'INVALID_INPUT',
                sprintf('Only .csv files are accepted (%s provided for %s).', esc_html((string) $displayFile), esc_html((string) $fieldName))
            );
        }

        $size = isset($file['size']) ? (int) $file['size'] : (int) filesize($tmpName);
        if ($size > CsvContract::MAX_BYTES) {
            throw new InvalidInputException(
                'FILE_TOO_LARGE',
                sprintf(
                    'File %s (%d bytes) exceeds %s bytes limit',
                    esc_html((string) $displayFile),
                    (int) $size,
                    esc_html((string) CsvContract::MAX_BYTES)
                )
            );
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading local PHP upload temp path directly without storing in wp-content
        $bytes = file_get_contents($tmpName);
        if ($bytes === false) {
            throw new InvalidInputException('INVALID_INPUT', sprintf('Unable to read uploaded file %s.', esc_html((string) $displayFile)));
        }

        return [$bytes, $displayFile];
    }

    private function humanizeUploadError(int $err): string
    {
        switch ($err) {
            case UPLOAD_ERR_INI_SIZE:
            case UPLOAD_ERR_FORM_SIZE:
                return 'Uploaded file exceeds the server upload size limit.';
            case UPLOAD_ERR_PARTIAL:
                return 'The file was only partially uploaded. Please try again.';
            case UPLOAD_ERR_NO_FILE:
                return 'No CSV file was selected.';
            case UPLOAD_ERR_NO_TMP_DIR:
            case UPLOAD_ERR_CANT_WRITE:
            case UPLOAD_ERR_EXTENSION:
                return 'Server temporary upload storage is unavailable.';
            default:
                return sprintf('PHP upload error code %d.', $err);
        }
    }

    private function formatUploadExceptionFlash(InvalidInputException $exc, string $fieldName, string $fileName): string
    {
        $prefix = $fileName !== ''
            ? sprintf('%s (%s) ', $fileName, $fieldName)
            : sprintf('%s ', $fieldName);
        $rowPart = $exc->getRowNo() > 0 ? sprintf('Row %d: ', $exc->getRowNo()) : '';
        return sprintf('%s[%s] %s%s', $prefix, $exc->getErrorCode(), $rowPart, $exc->getMessage());
    }

    /**
     * @return array<string, array{headers: string[], row: array<string, string>, numeric: string[]}>
     */
    private static function csvTemplates(): array
    {
        return [
            'po_lines' => [
                'headers' => CsvContract::PO_LINES_HEADERS,
                'row' => [
                    'schema_version' => CsvContract::SCHEMA_VERSION,
                    'supplier_code' => 'SUP-01',
                    'supplier_name' => 'Northwind Supply',
                    'po_ref' => 'PO-1001',
                    'po_date' => '2026-11-01',
                    'currency' => 'USD',
                    'po_line_ref' => 'L1',
                    'sku' => 'BOLT-12',
                    'description' => 'Hex Bolts Carton (12 pcs)',
                    'uom' => 'CTN',
                    'pack_factor' => '12',
                    'canonical_uom' => 'PCS',
                    'qty' => '2',
                    'unit_price' => '120.00',
                ],
                'numeric' => ['schema_version', 'pack_factor', 'qty', 'unit_price'],
            ],
            'receipt_events' => [
                'headers' => CsvContract::RECEIPT_EVENTS_HEADERS,
                'row' => [
                    'schema_version' => CsvContract::SCHEMA_VERSION,
                    'supplier_code' => 'SUP-01',
                    'receipt_ref' => 'GRN-1',
                    'receipt_line_ref' => '1',
                    'po_ref' => 'PO-1001',
                    'po_line_ref' => 'L1',
                    'receipt_date' => '2026-11-04',
                    'event_type' => 'RECEIPT',
                    'reverses_receipt_ref' => '',
                    'reverses_receipt_line_ref' => '',
                    'uom' => 'CTN',
                    'pack_factor' => '12',
                    'qty' => '1',
                ],
                'numeric' => ['schema_version', 'pack_factor', 'qty'],
            ],
            'invoice_headers' => [
                'headers' => CsvContract::INVOICE_HEADERS_HEADERS,
                'row' => [
                    'schema_version' => CsvContract::SCHEMA_VERSION,
                    'supplier_code' => 'SUP-01',
                    'invoice_ref' => 'INV-500',
                    'invoice_date' => '2026-11-10',
                    'currency' => 'USD',
                    'subtotal_amount' => '120.00',
                    'tax_amount' => '0.00',
                    'shipping_amount' => '0.00',
                    'total_amount' => '120.00',
                ],
                'numeric' => ['schema_version', 'subtotal_amount', 'tax_amount', 'shipping_amount', 'total_amount'],
            ],
            'invoice_lines' => [
                'headers' => CsvContract::INVOICE_LINES_HEADERS,
                'row' => [
                    'schema_version' => CsvContract::SCHEMA_VERSION,
                    'supplier_code' => 'SUP-01',
                    'invoice_ref' => 'INV-500',
                    'invoice_line_ref' => '1',
                    'po_ref' => 'PO-1001',
                    'po_line_ref' => 'L1',
                    'sku' => 'BOLT-12',
                    'uom' => 'CTN',
                    'pack_factor' => '12',
                    'qty' => '1',
                    'unit_price' => '120.00',
                    'line_amount' => '120.00',
                ],
                'numeric' => ['schema_version', 'pack_factor', 'qty', 'unit_price', 'line_amount'],
            ],
        ];
    }

    private function setFlash(string $type, string $message): void
    {
        $userId = get_current_user_id();
        set_transient('smatch_flash_' . $userId, ['type' => $type, 'message' => $message], 120);
    }

    /**
     * @param array<string, string> $extraArgs
     */
    private function redirectTab(string $tab, array $extraArgs = []): void
    {
        $args = array_merge(['page' => self::PAGE_SLUG, 'tab' => $tab], $extraArgs);
        $url = add_query_arg($args, admin_url('admin.php'));
        wp_safe_redirect($url);
        exit;
    }
}
