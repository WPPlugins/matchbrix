<?php

declare(strict_types=1);

namespace SupplierMatch\Domain\Model;

use SupplierMatch\Domain\Math\Rational;

/**
 * Previously committed allocation against a receipt row.
 */
final class PriorAllocation
{
    /** @var int */
    private $receiptId;

    /** @var string */
    private $poRefNorm;

    /** @var string */
    private $poLineRefNorm;

    /** @var Rational */
    private $qtyAllocatedCanonical;

    public function __construct(
        int $receiptId,
        string $poRefNorm,
        string $poLineRefNorm,
        Rational $qtyAllocatedCanonical
    ) {
        $this->receiptId = $receiptId;
        $this->poRefNorm = $poRefNorm;
        $this->poLineRefNorm = $poLineRefNorm;
        $this->qtyAllocatedCanonical = $qtyAllocatedCanonical;
    }

    public function getReceiptId(): int
    {
        return $this->receiptId;
    }

    public function getPoRefNorm(): string
    {
        return $this->poRefNorm;
    }

    public function getPoLineRefNorm(): string
    {
        return $this->poLineRefNorm;
    }

    public function getQtyAllocatedCanonical(): Rational
    {
        return $this->qtyAllocatedCanonical;
    }
}
