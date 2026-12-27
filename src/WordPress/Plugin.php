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
use SupplierMatch\Infrastructure\Csv\StrictCsvReader;
use SupplierMatch\Infrastructure\Database\DbTransaction;
use SupplierMatch\Infrastructure\Database\InvoiceRepository;
use SupplierMatch\Infrastructure\Database\MatchRunRepository;
use SupplierMatch\Infrastructure\Database\PurchaseOrderRepository;
use SupplierMatch\Infrastructure\Database\ReceiptRepository;
use SupplierMatch\Infrastructure\Database\SchemaMigrator;
use SupplierMatch\Infrastructure\Database\SupplierRepository;

/**
 * WordPress plugin composition root (admin-only hooks; zero storefront hooks).
 */
final class Plugin
{
    /** @var object $wpdb */
    private $wpdb;

    public function __construct($wpdb)
    {
        $this->wpdb = $wpdb;
    }

    public function boot(): void
    {
        if (!is_admin()) {
            return;
        }

        add_action('admin_init', [$this, 'maybeRunUpgrade']);

        $tx = new DbTransaction($this->wpdb);
        $suppliers = new SupplierRepository($this->wpdb);
        $pos = new PurchaseOrderRepository($this->wpdb);
        $receipts = new ReceiptRepository($this->wpdb);
        $invoices = new InvoiceRepository($this->wpdb);
        $matchRuns = new MatchRunRepository($this->wpdb);
        $csvReader = new StrictCsvReader();

        $poService = new ImportPoService($csvReader, $tx, $suppliers, $pos);
        $receiptService = new PostReceiptService($csvReader, $tx, $suppliers, $pos, $receipts);
        $invoiceService = new ImportInvoicePreviewService($csvReader, $tx, $suppliers, $pos, $invoices);
        $reconcileService = new ReconcileInvoiceService($tx, $suppliers, $pos, $receipts, $invoices, $matchRuns);
        $exportService = new ExportExceptionsCsvService($matchRuns);
        $sampleService = new LoadSampleDataService(
            $poService,
            $receiptService,
            $invoiceService,
            $reconcileService,
            $invoices,
            $suppliers,
            $tx
        );

        $controller = new AdminController(
            $suppliers,
            $pos,
            $receipts,
            $invoices,
            $matchRuns,
            $poService,
            $receiptService,
            $invoiceService,
            $reconcileService,
            $exportService,
            $sampleService
        );
        $controller->registerHooks();
    }

    public function maybeRunUpgrade(): void
    {
        if (!function_exists('current_user_can') || !current_user_can('manage_options')) {
            return;
        }

        $storedDbVersion = function_exists('get_option') ? (string) get_option(SchemaMigrator::VERSION_OPTION, '') : '';
        $storedPluginVersion = function_exists('get_option') ? (string) get_option('smatch_plugin_version', '') : '';

        $schemaReady = ($storedDbVersion === SchemaMigrator::SCHEMA_VERSION);
        if (!$schemaReady) {
            $migrator = new SchemaMigrator($this->wpdb);
            $schemaReady = $migrator->maybeUpgrade();
        }

        if ($schemaReady && $storedPluginVersion !== SMATCH_VERSION) {
            Capabilities::ensureRegistered();
            if (function_exists('update_option')) {
                update_option('smatch_plugin_version', SMATCH_VERSION, false);
            }
        }
    }
}
