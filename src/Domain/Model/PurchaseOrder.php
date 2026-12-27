<?php

declare(strict_types=1);

namespace SupplierMatch\Domain\Model;

/**
 * Pure domain Purchase Order header value object.
 */
final class PurchaseOrder
{
    /** @var string */
    private $supplierCodeNorm;

    /** @var string */
    private $poRefNorm;

    /** @var string */
    private $poDate;

    /** @var string */
    private $currency;

    /** @var string */
    private $status;

    public function __construct(
        string $supplierCodeNorm,
        string $poRefNorm,
        string $poDate,
        string $currency,
        string $status = 'OPEN'
    ) {
        $this->supplierCodeNorm = $supplierCodeNorm;
        $this->poRefNorm = $poRefNorm;
        $this->poDate = $poDate;
        $this->currency = $currency;
        $this->status = $status;
    }

    public function getSupplierCodeNorm(): string
    {
        return $this->supplierCodeNorm;
    }

    public function getPoRefNorm(): string
    {
        return $this->poRefNorm;
    }

    public function getPoDate(): string
    {
        return $this->poDate;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function getStatus(): string
    {
        return $this->status;
    }
}
