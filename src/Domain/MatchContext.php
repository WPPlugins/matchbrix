<?php

declare(strict_types=1);

namespace SupplierMatch\Domain;

use SupplierMatch\Domain\Model\Invoice;
use SupplierMatch\Domain\Model\PoLine;
use SupplierMatch\Domain\Model\PriorAllocation;
use SupplierMatch\Domain\Model\PurchaseOrder;
use SupplierMatch\Domain\Model\ReceiptEvent;

/**
 * Pure domain read-only lookup contract required by MatchEngine.
 */
interface MatchContext
{
    public function hasEarlierDuplicateFingerprint(Invoice $invoice): bool;

    public function findPurchaseOrder(string $supplierCodeNorm, string $poRefNorm): ?PurchaseOrder;

    public function findPoLine(string $supplierCodeNorm, string $poRefNorm, string $poLineRefNorm): ?PoLine;

    /**
     * Must return receipt events ordered strictly ascending by ledger id.
     *
     * @return ReceiptEvent[]
     */
    public function getReceiptsForPoLine(string $supplierCodeNorm, string $poRefNorm, string $poLineRefNorm): array;

    /**
     * @return PriorAllocation[]
     */
    public function getPriorAllocationsForPoLine(string $supplierCodeNorm, string $poRefNorm, string $poLineRefNorm): array;
}
