<?php

declare(strict_types=1);

namespace SupplierMatch\Domain\Model;

use SupplierMatch\Domain\Math\Rational;

/**
 * Immutable Goods Receipt / Return / Reversal ledger event.
 */
final class ReceiptEvent
{
    public const EVENT_RECEIPT = 'RECEIPT';
    public const EVENT_RETURN = 'RETURN';
    public const EVENT_REVERSAL = 'REVERSAL';

    /** @var int */
    private $id;

    /** @var string */
    private $supplierCodeNorm;

    /** @var string */
    private $receiptRef;

    /** @var string */
    private $receiptRefNorm;

    /** @var string */
    private $receiptLineRef;

    /** @var string */
    private $receiptLineRefNorm;

    /** @var string */
    private $poRefNorm;

    /** @var string */
    private $poLineRefNorm;

    /** @var string */
    private $receiptDate;

    /** @var string */
    private $eventType;

    /** @var int|null */
    private $reversesReceiptId;

    /** @var string */
    private $uomNorm;

    /** @var Rational */
    private $packFactor;

    /** @var Rational */
    private $qtyUom;

    /** @var Rational */
    private $qtyCanonical;

    /** @var string */
    private $eventHashHex;

    /** @var int */
    private $sourceRowNo;

    public function __construct(
        int $id,
        string $supplierCodeNorm,
        string $receiptRef,
        string $receiptRefNorm,
        string $receiptLineRef,
        string $receiptLineRefNorm,
        string $poRefNorm,
        string $poLineRefNorm,
        string $receiptDate,
        string $eventType,
        ?int $reversesReceiptId,
        string $uomNorm,
        Rational $packFactor,
        Rational $qtyUom,
        string $eventHashHex,
        int $sourceRowNo = 0
    ) {
        $this->id = $id;
        $this->supplierCodeNorm = $supplierCodeNorm;
        $this->receiptRef = $receiptRef;
        $this->receiptRefNorm = $receiptRefNorm;
        $this->receiptLineRef = $receiptLineRef;
        $this->receiptLineRefNorm = $receiptLineRefNorm;
        $this->poRefNorm = $poRefNorm;
        $this->poLineRefNorm = $poLineRefNorm;
        $this->receiptDate = $receiptDate;
        $this->eventType = $eventType;
        $this->reversesReceiptId = $reversesReceiptId;
        $this->uomNorm = $uomNorm;
        $this->packFactor = $packFactor;
        $this->qtyUom = $qtyUom;
        $this->qtyCanonical = $qtyUom->mul($packFactor);
        $this->eventHashHex = $eventHashHex;
        $this->sourceRowNo = $sourceRowNo;
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getSupplierCodeNorm(): string
    {
        return $this->supplierCodeNorm;
    }

    public function getReceiptRef(): string
    {
        return $this->receiptRef;
    }

    public function getReceiptRefNorm(): string
    {
        return $this->receiptRefNorm;
    }

    public function getReceiptLineRef(): string
    {
        return $this->receiptLineRef;
    }

    public function getReceiptLineRefNorm(): string
    {
        return $this->receiptLineRefNorm;
    }

    public function getPoRefNorm(): string
    {
        return $this->poRefNorm;
    }

    public function getPoLineRefNorm(): string
    {
        return $this->poLineRefNorm;
    }

    public function getReceiptDate(): string
    {
        return $this->receiptDate;
    }

    public function getEventType(): string
    {
        return $this->eventType;
    }

    public function getReversesReceiptId(): ?int
    {
        return $this->reversesReceiptId;
    }

    public function getUomNorm(): string
    {
        return $this->uomNorm;
    }

    public function getPackFactor(): Rational
    {
        return $this->packFactor;
    }

    public function getQtyUom(): Rational
    {
        return $this->qtyUom;
    }

    public function getQtyCanonical(): Rational
    {
        return $this->qtyCanonical;
    }

    public function getEventHashHex(): string
    {
        return $this->eventHashHex;
    }

    public function getSourceRowNo(): int
    {
        return $this->sourceRowNo;
    }
}
