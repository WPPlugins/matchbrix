<?php

declare(strict_types=1);

namespace SupplierMatch\Infrastructure\Database;

if (!defined('ABSPATH')) {
    exit;
}

use SupplierMatch\Domain\MatchContext;
use SupplierMatch\Domain\Model\Invoice;
use SupplierMatch\Domain\Model\PoLine;
use SupplierMatch\Domain\Model\PriorAllocation;
use SupplierMatch\Domain\Model\PurchaseOrder;
use SupplierMatch\Domain\Model\ReceiptEvent;

/**
 * Transaction-locked MatchContext adapter fed by pre-locked database rows.
 */
final class DbMatchContext implements MatchContext
{
    /** @var bool */
    private $hasEarlierDuplicate;

    /** @var array<string, PurchaseOrder> */
    private $posByRefNorm;

    /** @var array<string, PoLine> */
    private $poLinesByKey;

    /** @var array<string, ReceiptEvent[]> */
    private $receiptsByKey;

    /** @var array<string, PriorAllocation[]> */
    private $priorAllocsByKey;

    /**
     * @param array<string, PurchaseOrder> $posByRefNorm
     * @param array<string, PoLine> $poLinesByKey
     * @param array<string, ReceiptEvent[]> $receiptsByKey
     * @param array<string, PriorAllocation[]> $priorAllocsByKey
     */
    public function __construct(
        bool $hasEarlierDuplicate,
        array $posByRefNorm,
        array $poLinesByKey,
        array $receiptsByKey,
        array $priorAllocsByKey
    ) {
        $this->hasEarlierDuplicate = $hasEarlierDuplicate;
        $this->posByRefNorm = $posByRefNorm;
        $this->poLinesByKey = $poLinesByKey;
        $this->receiptsByKey = $receiptsByKey;
        $this->priorAllocsByKey = $priorAllocsByKey;
    }

    public function hasEarlierDuplicateFingerprint(Invoice $invoice): bool
    {
        return $this->hasEarlierDuplicate;
    }

    public function findPurchaseOrder(string $supplierCodeNorm, string $poRefNorm): ?PurchaseOrder
    {
        $key = $supplierCodeNorm . "\x1f" . $poRefNorm;
        return isset($this->posByRefNorm[$key]) ? $this->posByRefNorm[$key] : null;
    }

    public function findPoLine(string $supplierCodeNorm, string $poRefNorm, string $poLineRefNorm): ?PoLine
    {
        $key = $supplierCodeNorm . "\x1f" . $poRefNorm . "\x1f" . $poLineRefNorm;
        return isset($this->poLinesByKey[$key]) ? $this->poLinesByKey[$key] : null;
    }

    public function getReceiptsForPoLine(string $supplierCodeNorm, string $poRefNorm, string $poLineRefNorm): array
    {
        $key = $supplierCodeNorm . "\x1f" . $poRefNorm . "\x1f" . $poLineRefNorm;
        return isset($this->receiptsByKey[$key]) ? $this->receiptsByKey[$key] : [];
    }

    public function getPriorAllocationsForPoLine(string $supplierCodeNorm, string $poRefNorm, string $poLineRefNorm): array
    {
        $key = $supplierCodeNorm . "\x1f" . $poRefNorm . "\x1f" . $poLineRefNorm;
        return isset($this->priorAllocsByKey[$key]) ? $this->priorAllocsByKey[$key] : [];
    }
}
