<?php

declare(strict_types=1);

namespace SupplierMatch\Domain\Model;

use SupplierMatch\Domain\Math\BigInt;

/**
 * Pure domain Supplier Invoice aggregate.
 */
final class Invoice
{
    public const STATUS_PENDING = 'PENDING';
    public const STATUS_MATCHED = 'MATCHED';
    public const STATUS_MATCHED_WITH_ROUNDING = 'MATCHED_WITH_ROUNDING';
    public const STATUS_HOLD = 'HOLD';

    /** @var int */
    private $id;

    /** @var string */
    private $supplierCodeNorm;

    /** @var string */
    private $invoiceRef;

    /** @var string */
    private $invoiceRefNorm;

    /** @var string */
    private $invoiceDate;

    /** @var string */
    private $currency;

    /** @var int */
    private $scale;

    /** @var BigInt */
    private $subtotalMinor;

    /** @var BigInt */
    private $taxMinor;

    /** @var BigInt */
    private $shippingMinor;

    /** @var BigInt */
    private $totalMinor;

    /** @var string */
    private $businessFingerprintHex;

    /** @var string */
    private $status;

    /** @var InvoiceLine[] */
    private $lines;

    /** @var int */
    private $sourceRowNo;

    /**
     * @param InvoiceLine[] $lines
     */
    public function __construct(
        int $id,
        string $supplierCodeNorm,
        string $invoiceRef,
        string $invoiceRefNorm,
        string $invoiceDate,
        string $currency,
        int $scale,
        BigInt $subtotalMinor,
        BigInt $taxMinor,
        BigInt $shippingMinor,
        BigInt $totalMinor,
        string $businessFingerprintHex,
        string $status,
        array $lines,
        int $sourceRowNo = 0
    ) {
        $this->id = $id;
        $this->supplierCodeNorm = $supplierCodeNorm;
        $this->invoiceRef = $invoiceRef;
        $this->invoiceRefNorm = $invoiceRefNorm;
        $this->invoiceDate = $invoiceDate;
        $this->currency = $currency;
        $this->scale = $scale;
        $this->subtotalMinor = $subtotalMinor;
        $this->taxMinor = $taxMinor;
        $this->shippingMinor = $shippingMinor;
        $this->totalMinor = $totalMinor;
        $this->businessFingerprintHex = $businessFingerprintHex;
        $this->status = $status;
        $this->lines = $lines;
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

    public function getInvoiceRef(): string
    {
        return $this->invoiceRef;
    }

    public function getInvoiceRefNorm(): string
    {
        return $this->invoiceRefNorm;
    }

    public function getInvoiceDate(): string
    {
        return $this->invoiceDate;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function getScale(): int
    {
        return $this->scale;
    }

    public function getSubtotalMinor(): BigInt
    {
        return $this->subtotalMinor;
    }

    public function getTaxMinor(): BigInt
    {
        return $this->taxMinor;
    }

    public function getShippingMinor(): BigInt
    {
        return $this->shippingMinor;
    }

    public function getTotalMinor(): BigInt
    {
        return $this->totalMinor;
    }

    public function getBusinessFingerprintHex(): string
    {
        return $this->businessFingerprintHex;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function withStatus(string $status): self
    {
        $copy = clone $this;
        $copy->status = $status;
        return $copy;
    }

    /**
     * @return InvoiceLine[]
     */
    public function getLines(): array
    {
        return $this->lines;
    }

    public function getSourceRowNo(): int
    {
        return $this->sourceRowNo;
    }
}
