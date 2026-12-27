<?php

declare(strict_types=1);

namespace SupplierMatch\Application;

if (!defined('ABSPATH')) {
    exit;
}

use SupplierMatch\Infrastructure\Csv\CsvContract;
use SupplierMatch\Infrastructure\Database\DbTransaction;
use SupplierMatch\Infrastructure\Database\InvoiceRepository;
use SupplierMatch\Infrastructure\Database\SupplierRepository;

/**
 * Loads and safely removes the realistic SUP-SAMPLE scenario
 * (2 POs, partial shipments, 1 MATCHED_WITH_ROUNDING invoice, and 1 HOLD exception invoice).
 */
final class LoadSampleDataService
{
    /** @var ImportPoService */
    private $poService;

    /** @var PostReceiptService */
    private $receiptService;

    /** @var ImportInvoicePreviewService */
    private $invoiceService;

    /** @var ReconcileInvoiceService */
    private $reconcileService;

    /** @var InvoiceRepository */
    private $invoices;

    /** @var ?SupplierRepository */
    private $suppliers;

    /** @var ?DbTransaction */
    private $tx;

    public function __construct(
        ImportPoService $poService,
        PostReceiptService $receiptService,
        ImportInvoicePreviewService $invoiceService,
        ReconcileInvoiceService $reconcileService,
        InvoiceRepository $invoices,
        ?SupplierRepository $suppliers = null,
        ?DbTransaction $tx = null
    ) {
        $this->poService = $poService;
        $this->receiptService = $receiptService;
        $this->invoiceService = $invoiceService;
        $this->reconcileService = $reconcileService;
        $this->invoices = $invoices;
        $this->suppliers = $suppliers;
        $this->tx = $tx;
    }

    public function isLoaded(): bool
    {
        return $this->suppliers !== null && $this->suppliers->findByCodeNorm('SUP-SAMPLE') !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function load(int $userId): array
    {
        $hadSampleBefore = $this->isLoaded();

        $poCsv = implode("\r\n", [
            implode(',', CsvContract::PO_LINES_HEADERS),
            '1.0,SUP-SAMPLE,Northwind Hardware Supply,PO-DEMO-1001,2026-11-01,USD,L1,HW-BOLT-12,Hex Bolts Carton (12 pcs),CTN,12,PCS,2,120.00',
            '1.0,SUP-SAMPLE,Northwind Hardware Supply,PO-DEMO-1001,2026-11-01,USD,L2,HW-VALVE-01,Brass Check Valve,EA,1,EA,5,15.00',
            '1.0,SUP-SAMPLE,Northwind Hardware Supply,PO-DEMO-1002,2026-11-02,USD,L1,HW-GASKET-5,Silicone Gasket,EA,1,EA,10,20.00',
        ]) . "\r\n";

        $receiptCsv = implode("\r\n", [
            implode(',', CsvContract::RECEIPT_EVENTS_HEADERS),
            '1.0,SUP-SAMPLE,GRN-DEMO-1,1,PO-DEMO-1001,L1,2026-11-04,RECEIPT,,,CTN,12,1',
            '1.0,SUP-SAMPLE,GRN-DEMO-2,1,PO-DEMO-1001,L1,2026-11-07,RECEIPT,,,PCS,1,6',
            '1.0,SUP-SAMPLE,GRN-DEMO-2,2,PO-DEMO-1001,L2,2026-11-07,RECEIPT,,,EA,1,5',
            '1.0,SUP-SAMPLE,GRN-DEMO-3,1,PO-DEMO-1002,L1,2026-11-08,RECEIPT,,,EA,1,6',
        ]) . "\r\n";

        $invHeadersCsv = implode("\r\n", [
            implode(',', CsvContract::INVOICE_HEADERS_HEADERS),
            '1.0,SUP-SAMPLE,INV-DEMO-ROUND,2026-11-10,USD,225.01,0.00,0.00,225.01',
            '1.0,SUP-SAMPLE,INV-DEMO-HOLD,2026-11-11,USD,200.05,0.00,0.00,200.05',
        ]) . "\r\n";

        $invLinesCsv = implode("\r\n", [
            implode(',', CsvContract::INVOICE_LINES_HEADERS),
            '1.0,SUP-SAMPLE,INV-DEMO-ROUND,1,PO-DEMO-1001,L1,HW-BOLT-12,PCS,1,15,10.00,150.00',
            '1.0,SUP-SAMPLE,INV-DEMO-ROUND,2,PO-DEMO-1001,L2,HW-VALVE-01,EA,1,5,15.002000,75.01',
            '1.0,SUP-SAMPLE,INV-DEMO-HOLD,1,PO-DEMO-1002,L1,HW-GASKET-5,EA,1,10,20.005000,200.05',
        ]) . "\r\n";

        $poRes = $this->poService->import($poCsv, 'sample-po-lines.csv', false);
        $rcptRes = $this->receiptService->importCsv($receiptCsv, 'sample-receipt-events.csv', false);
        $invRes = $this->invoiceService->commitBytes($invHeadersCsv, $invLinesCsv, 'sample-invoice-headers.csv', 'sample-invoice-lines.csv');

        if (
            $hadSampleBefore
            && (int) $poRes['new_count'] === 0
            && (int) $rcptRes['new_count'] === 0
            && (int) $invRes['inserted_count'] === 0
        ) {
            return [
                'already_loaded' => true,
                'po_new' => 0,
                'receipt_new' => 0,
                'invoice_new' => 0,
                'reconciled' => [],
            ];
        }

        $reconciledOutcomes = [];
        foreach ($invRes['inserted_ids'] as $invId) {
            $row = $this->invoices->findById((int) $invId);
            if ($row !== null && in_array((string) $row['status'], ['PENDING', 'HOLD'], true)) {
                $res = $this->reconcileService->reconcile((int) $invId, $userId);
                $reconciledOutcomes[] = [
                    'invoice_ref' => (string) $row['invoice_ref'],
                    'outcome' => $res->getOutcome(),
                ];
            }
        }

        return [
            'already_loaded' => false,
            'po_new' => $poRes['new_count'],
            'receipt_new' => $rcptRes['new_count'],
            'invoice_new' => $invRes['inserted_count'],
            'reconciled' => $reconciledOutcomes,
        ];
    }

    /**
     * Remove ONLY SUP-SAMPLE supplier and its sample POs, receipts, invoices, and match runs.
     *
     * @return array<string, mixed>
     */
    public function removeSample(): array
    {
        if ($this->suppliers === null || $this->tx === null) {
            return ['removed' => false, 'po_removed' => 0, 'receipt_removed' => 0, 'invoice_removed' => 0];
        }

        $suppliers = $this->suppliers;
        return $this->tx->run(static function () use ($suppliers): array {
            return $suppliers->deleteSampleSupplierData();
        });
    }
}
