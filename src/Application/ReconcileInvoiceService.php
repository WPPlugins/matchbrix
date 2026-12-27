<?php

declare(strict_types=1);

namespace SupplierMatch\Application;

if (!defined('ABSPATH')) {
    exit;
}

use RuntimeException;
use SupplierMatch\Domain\MatchEngine;
use SupplierMatch\Domain\Model\Invoice;
use SupplierMatch\Domain\Model\MatchResult;
use SupplierMatch\Infrastructure\Database\DbMatchContext;
use SupplierMatch\Infrastructure\Database\DbTransaction;
use SupplierMatch\Infrastructure\Database\InvoiceRepository;
use SupplierMatch\Infrastructure\Database\MatchRunRepository;
use SupplierMatch\Infrastructure\Database\PurchaseOrderRepository;
use SupplierMatch\Infrastructure\Database\ReceiptRepository;
use SupplierMatch\Infrastructure\Database\SupplierRepository;

/**
 * Reconciles a pending or held invoice against locked PO lines, receipt lots,
 * and prior allocations using the canonical per-PO locking hierarchy.
 */
final class ReconcileInvoiceService
{
    /** @var DbTransaction */
    private $tx;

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

    /** @var MatchEngine */
    private $engine;

    public function __construct(
        DbTransaction $tx,
        SupplierRepository $suppliers,
        PurchaseOrderRepository $pos,
        ReceiptRepository $receipts,
        InvoiceRepository $invoices,
        MatchRunRepository $matchRuns,
        ?MatchEngine $engine = null
    ) {
        $this->tx = $tx;
        $this->suppliers = $suppliers;
        $this->pos = $pos;
        $this->receipts = $receipts;
        $this->invoices = $invoices;
        $this->matchRuns = $matchRuns;
        $this->engine = $engine !== null ? $engine : new MatchEngine();
    }

    public function reconcile(int $invoiceId, int $triggeredByUserId): MatchResult
    {
        // Step 1: Non-locking discovery read to gather supplier_id and touched PO/PO-line IDs
        // so locks can be acquired strictly in docs/schema.md section 4 ascending hierarchy.
        $invSnapshot = $this->invoices->findById($invoiceId);
        if ($invSnapshot === null) {
            throw new RuntimeException('Invoice not found.');
        }
        if (in_array((string) $invSnapshot['status'], [Invoice::STATUS_MATCHED, Invoice::STATUS_MATCHED_WITH_ROUNDING], true)) {
            throw new RuntimeException('Invoice is already finalized and cannot be re-matched.');
        }

        $supplierId = (int) $invSnapshot['supplier_id'];
        $snapshotLines = $this->invoices->getLinesForInvoice($invoiceId, false);
        $discoverPoIds = [];
        $discoverPoLineIds = [];
        foreach ($snapshotLines as $sl) {
            $plRow = $this->pos->findPoLineRow($supplierId, (string) $sl['po_ref_norm'], (string) $sl['po_line_ref_norm']);
            if ($plRow !== null) {
                $discoverPoIds[] = (int) $plRow['po_id'];
                $discoverPoLineIds[] = (int) $plRow['id'];
            }
        }

        $utcNow = gmdate('Y-m-d H:i:s');

        return $this->tx->run(function () use (
            $invoiceId,
            $supplierId,
            $discoverPoIds,
            $discoverPoLineIds,
            $triggeredByUserId,
            $utcNow
        ): MatchResult {
            // Canonical lock hierarchy:
            // 1. smatch_suppliers -> 2. smatch_po (id ASC) -> 3. smatch_po_line (id ASC)
            // -> 4. smatch_receipt (po_line_id ASC, id ASC) -> 5. smatch_allocation (id ASC)
            // -> 6. smatch_invoice -> 7. smatch_invoice_line (id ASC)
            $supRow = $this->suppliers->lockById($supplierId);
            if ($supRow === null) {
                throw new RuntimeException('Supplier record missing.');
            }
            $supCodeNorm = (string) $supRow['supplier_code_norm'];

            $lockedPos = $this->pos->lockPosByIdsAsc($discoverPoIds);
            $lockedPoLines = $this->pos->lockPoLinesByIdsAsc($discoverPoLineIds);

            $poLinesMetaById = [];
            foreach ($lockedPoLines as $plId => $plRow) {
                $poId = (int) $plRow['po_id'];
                if (!isset($lockedPos[$poId])) {
                    continue;
                }
                $poLinesMetaById[$plId] = [
                    'id' => $plId,
                    'po_id' => $poId,
                    'po_ref_norm' => (string) $lockedPos[$poId]['po_ref_norm'],
                    'po_line_ref_norm' => (string) $plRow['po_line_ref_norm'],
                ];
            }

            $lockedReceiptsByPlId = $this->receipts->lockByPoLineIdsAsc($discoverPoLineIds, $supCodeNorm, $poLinesMetaById);
            $lockedAllocsByPlId = $this->matchRuns->lockAllocationsByPoLineIdsAsc($discoverPoLineIds, $poLinesMetaById);

            $lockedInvRow = $this->invoices->lockInvoiceById($invoiceId);
            if ($lockedInvRow === null) {
                throw new RuntimeException('Invoice vanished before lock.');
            }
            if (in_array((string) $lockedInvRow['status'], [Invoice::STATUS_MATCHED, Invoice::STATUS_MATCHED_WITH_ROUNDING], true)) {
                throw new RuntimeException('Invoice was finalized by a concurrent run.');
            }

            $lockedLineRows = $this->invoices->getLinesForInvoice($invoiceId, true);
            $domainInvoice = $this->invoices->rowsToDomainInvoice($lockedInvRow, $lockedLineRows);

            $invLineIdsByRefNorm = [];
            foreach ($lockedLineRows as $lr) {
                $invLineIdsByRefNorm[(string) $lr['invoice_line_ref_norm']] = (int) $lr['id'];
            }

            $posByRefNorm = [];
            foreach ($lockedPos as $poRow) {
                $key = $supCodeNorm . "\x1f" . (string) $poRow['po_ref_norm'];
                $posByRefNorm[$key] = PurchaseOrderRepository::rowToDomainPo($supCodeNorm, $poRow);
            }

            $poLinesByKey = [];
            $poLineDbByCompositeKey = [];
            $receiptsByKey = [];
            $priorAllocsByKey = [];

            foreach ($lockedPoLines as $plId => $plRow) {
                $poId = (int) $plRow['po_id'];
                if (!isset($lockedPos[$poId])) {
                    continue;
                }
                $poRow = $lockedPos[$poId];
                $poRef = (string) $poRow['po_ref'];
                $poRefNorm = (string) $poRow['po_ref_norm'];
                $poLineRefNorm = (string) $plRow['po_line_ref_norm'];
                $key = $supCodeNorm . "\x1f" . $poRefNorm . "\x1f" . $poLineRefNorm;

                $poLinesByKey[$key] = PurchaseOrderRepository::rowToDomainPoLine($supCodeNorm, $poRef, $poRefNorm, $plRow);
                $poLineDbByCompositeKey[$poRefNorm . "\x1f" . $poLineRefNorm] = [
                    'id' => $plId,
                    'po_id' => $poId,
                ];
                $receiptsByKey[$key] = isset($lockedReceiptsByPlId[$plId]) ? $lockedReceiptsByPlId[$plId] : [];
                $priorAllocsByKey[$key] = isset($lockedAllocsByPlId[$plId]) ? $lockedAllocsByPlId[$plId] : [];
            }

            $hasEarlierDup = $this->invoices->hasEarlierWithFingerprint(
                $supplierId,
                $invoiceId,
                $domainInvoice->getBusinessFingerprintHex()
            );

            $context = new DbMatchContext(
                $hasEarlierDup,
                $posByRefNorm,
                $poLinesByKey,
                $receiptsByKey,
                $priorAllocsByKey
            );

            $result = $this->engine->evaluate($domainInvoice, $context);
            $snapshotHashHex = hash('sha256', (string) json_encode([
                'fingerprint' => $domainInvoice->getBusinessFingerprintHex(),
                'po_line_ids' => array_keys($lockedPoLines),
                'receipt_count' => count($lockedReceiptsByPlId),
                'alloc_count' => count($lockedAllocsByPlId),
                'has_earlier_dup' => $hasEarlierDup,
            ]));

            $matchRunId = $this->matchRuns->recordMatchRunAndAllocations(
                $invoiceId,
                $supplierId,
                $result,
                $snapshotHashHex,
                $triggeredByUserId,
                $invLineIdsByRefNorm,
                $poLineDbByCompositeKey,
                $utcNow
            );

            $this->invoices->updateMatchOutcome($invoiceId, $result->getOutcome(), $matchRunId, $utcNow);

            return $result;
        });
    }
}
