<?php

declare(strict_types=1);

namespace SupplierMatch\Domain\Model;

use SupplierMatch\Domain\Math\Rational;

/**
 * Planned or committed FIFO allocation slice tying an invoice line to a receipt row.
 */
final class AllocationSlice
{
    /** @var string */
    private $invoiceLineRefNorm;

    /** @var string */
    private $poRefNorm;

    /** @var string */
    private $poLineRefNorm;

    /** @var int */
    private $receiptId;

    /** @var string */
    private $receiptRefNorm;

    /** @var string */
    private $receiptLineRefNorm;

    /** @var Rational */
    private $qtyAllocatedCanonical;

    /** @var string */
    private $amountAllocatedFixed6;

    public function __construct(
        string $invoiceLineRefNorm,
        string $poRefNorm,
        string $poLineRefNorm,
        int $receiptId,
        string $receiptRefNorm,
        string $receiptLineRefNorm,
        Rational $qtyAllocatedCanonical,
        string $amountAllocatedFixed6
    ) {
        $this->invoiceLineRefNorm = $invoiceLineRefNorm;
        $this->poRefNorm = $poRefNorm;
        $this->poLineRefNorm = $poLineRefNorm;
        $this->receiptId = $receiptId;
        $this->receiptRefNorm = $receiptRefNorm;
        $this->receiptLineRefNorm = $receiptLineRefNorm;
        $this->qtyAllocatedCanonical = $qtyAllocatedCanonical;
        $this->amountAllocatedFixed6 = $amountAllocatedFixed6;
    }

    public function getInvoiceLineRefNorm(): string
    {
        return $this->invoiceLineRefNorm;
    }

    public function getPoRefNorm(): string
    {
        return $this->poRefNorm;
    }

    public function getPoLineRefNorm(): string
    {
        return $this->poLineRefNorm;
    }

    public function getReceiptId(): int
    {
        return $this->receiptId;
    }

    public function getReceiptRefNorm(): string
    {
        return $this->receiptRefNorm;
    }

    public function getReceiptLineRefNorm(): string
    {
        return $this->receiptLineRefNorm;
    }

    public function getQtyAllocatedCanonical(): Rational
    {
        return $this->qtyAllocatedCanonical;
    }

    public function getAmountAllocatedFixed6(): string
    {
        return $this->amountAllocatedFixed6;
    }

    public function toArray(): array
    {
        return [
            'invoice_line_ref' => $this->invoiceLineRefNorm,
            'po_ref' => $this->poRefNorm,
            'po_line_ref' => $this->poLineRefNorm,
            'receipt_id' => $this->receiptId,
            'receipt_ref' => $this->receiptRefNorm,
            'receipt_line_ref' => $this->receiptLineRefNorm,
            'qty_allocated_canonical' => $this->qtyAllocatedCanonical->formatFixed(6),
            'amount_allocated' => $this->amountAllocatedFixed6,
        ];
    }
}
