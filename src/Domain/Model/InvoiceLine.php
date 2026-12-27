<?php

declare(strict_types=1);

namespace SupplierMatch\Domain\Model;

use SupplierMatch\Domain\Math\BigInt;
use SupplierMatch\Domain\Math\Rational;

/**
 * Pure domain Supplier Invoice Line item.
 */
final class InvoiceLine
{
    /** @var string */
    private $invoiceLineRef;

    /** @var string */
    private $invoiceLineRefNorm;

    /** @var string */
    private $poRefNorm;

    /** @var string */
    private $poLineRefNorm;

    /** @var string */
    private $skuNorm;

    /** @var string */
    private $uomNorm;

    /** @var Rational */
    private $packFactor;

    /** @var Rational */
    private $qtyUom;

    /** @var Rational */
    private $qtyCanonical;

    /** @var Rational */
    private $unitPriceUom;

    /** @var BigInt */
    private $billedMinor;

    /** @var string */
    private $sourceRowHashHex;

    /** @var int */
    private $sourceRowNo;

    public function __construct(
        string $invoiceLineRef,
        string $invoiceLineRefNorm,
        string $poRefNorm,
        string $poLineRefNorm,
        string $skuNorm,
        string $uomNorm,
        Rational $packFactor,
        Rational $qtyUom,
        Rational $unitPriceUom,
        BigInt $billedMinor,
        string $sourceRowHashHex = '',
        int $sourceRowNo = 0
    ) {
        $this->invoiceLineRef = $invoiceLineRef;
        $this->invoiceLineRefNorm = $invoiceLineRefNorm;
        $this->poRefNorm = $poRefNorm;
        $this->poLineRefNorm = $poLineRefNorm;
        $this->skuNorm = $skuNorm;
        $this->uomNorm = $uomNorm;
        $this->packFactor = $packFactor;
        $this->qtyUom = $qtyUom;
        $this->qtyCanonical = $qtyUom->mul($packFactor);
        $this->unitPriceUom = $unitPriceUom;
        $this->billedMinor = $billedMinor;
        $this->sourceRowHashHex = $sourceRowHashHex;
        $this->sourceRowNo = $sourceRowNo;
    }

    public function getInvoiceLineRef(): string
    {
        return $this->invoiceLineRef;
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

    public function getSkuNorm(): string
    {
        return $this->skuNorm;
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

    public function getUnitPriceUom(): Rational
    {
        return $this->unitPriceUom;
    }

    public function getBilledMinor(): BigInt
    {
        return $this->billedMinor;
    }

    public function getSourceRowHashHex(): string
    {
        return $this->sourceRowHashHex;
    }

    public function getSourceRowNo(): int
    {
        return $this->sourceRowNo;
    }
}
