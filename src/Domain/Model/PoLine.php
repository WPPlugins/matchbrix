<?php

declare(strict_types=1);

namespace SupplierMatch\Domain\Model;

use SupplierMatch\Domain\Math\Rational;

/**
 * Pure domain Purchase Order line item.
 */
final class PoLine
{
    /** @var string */
    private $supplierCodeNorm;

    /** @var string */
    private $poRef;

    /** @var string */
    private $poRefNorm;

    /** @var string */
    private $poLineRef;

    /** @var string */
    private $poLineRefNorm;

    /** @var string */
    private $skuNorm;

    /** @var string */
    private $description;

    /** @var string */
    private $orderedUomNorm;

    /** @var string */
    private $canonicalUomNorm;

    /** @var Rational */
    private $packFactor;

    /** @var Rational */
    private $qtyOrderedUom;

    /** @var Rational */
    private $qtyOrderedCanonical;

    /** @var Rational */
    private $unitPriceOrdered;

    /** @var string */
    private $sourceRowHashHex;

    /** @var int */
    private $sourceRowNo;

    public function __construct(
        string $supplierCodeNorm,
        string $poRef,
        string $poRefNorm,
        string $poLineRef,
        string $poLineRefNorm,
        string $skuNorm,
        string $description,
        string $orderedUomNorm,
        string $canonicalUomNorm,
        Rational $packFactor,
        Rational $qtyOrderedUom,
        Rational $unitPriceOrdered,
        string $sourceRowHashHex,
        int $sourceRowNo = 0
    ) {
        $this->supplierCodeNorm = $supplierCodeNorm;
        $this->poRef = $poRef;
        $this->poRefNorm = $poRefNorm;
        $this->poLineRef = $poLineRef;
        $this->poLineRefNorm = $poLineRefNorm;
        $this->skuNorm = $skuNorm;
        $this->description = $description;
        $this->orderedUomNorm = $orderedUomNorm;
        $this->canonicalUomNorm = $canonicalUomNorm;
        $this->packFactor = $packFactor;
        $this->qtyOrderedUom = $qtyOrderedUom;
        $this->qtyOrderedCanonical = $qtyOrderedUom->mul($packFactor);
        $this->unitPriceOrdered = $unitPriceOrdered;
        $this->sourceRowHashHex = $sourceRowHashHex;
        $this->sourceRowNo = $sourceRowNo;
    }

    public function getSupplierCodeNorm(): string
    {
        return $this->supplierCodeNorm;
    }

    public function getPoRef(): string
    {
        return $this->poRef;
    }

    public function getPoRefNorm(): string
    {
        return $this->poRefNorm;
    }

    public function getPoLineRef(): string
    {
        return $this->poLineRef;
    }

    public function getPoLineRefNorm(): string
    {
        return $this->poLineRefNorm;
    }

    public function getSkuNorm(): string
    {
        return $this->skuNorm;
    }

    public function getDescription(): string
    {
        return $this->description;
    }

    public function getOrderedUomNorm(): string
    {
        return $this->orderedUomNorm;
    }

    public function getCanonicalUomNorm(): string
    {
        return $this->canonicalUomNorm;
    }

    public function getPackFactor(): Rational
    {
        return $this->packFactor;
    }

    public function getQtyOrderedUom(): Rational
    {
        return $this->qtyOrderedUom;
    }

    public function getQtyOrderedCanonical(): Rational
    {
        return $this->qtyOrderedCanonical;
    }

    public function getUnitPriceOrdered(): Rational
    {
        return $this->unitPriceOrdered;
    }

    public function getUnitPriceCanonical(): Rational
    {
        return $this->unitPriceOrdered->div($this->packFactor);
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
