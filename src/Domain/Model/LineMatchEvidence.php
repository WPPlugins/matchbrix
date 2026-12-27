<?php

declare(strict_types=1);

namespace SupplierMatch\Domain\Model;

/**
 * Structured per-line discrepancy and rational comparison evidence.
 */
final class LineMatchEvidence
{
    /** @var string */
    private $invoiceLineRefNorm;

    /** @var string */
    private $poRefNorm;

    /** @var string */
    private $poLineRefNorm;

    /** @var string */
    private $qtyCanonicalFixed6;

    /** @var int */
    private $billedMinor;

    /** @var string|null */
    private $expectedExactNum;

    /** @var string|null */
    private $expectedExactDen;

    /** @var int|null */
    private $expectedRoundedMinor;

    /** @var int|null */
    private $deltaMinor;

    /** @var string[] */
    private $codes;

    /**
     * @param string[] $codes
     */
    public function __construct(
        string $invoiceLineRefNorm,
        string $poRefNorm,
        string $poLineRefNorm,
        string $qtyCanonicalFixed6,
        int $billedMinor,
        ?string $expectedExactNum,
        ?string $expectedExactDen,
        ?int $expectedRoundedMinor,
        ?int $deltaMinor,
        array $codes
    ) {
        $this->invoiceLineRefNorm = $invoiceLineRefNorm;
        $this->poRefNorm = $poRefNorm;
        $this->poLineRefNorm = $poLineRefNorm;
        $this->qtyCanonicalFixed6 = $qtyCanonicalFixed6;
        $this->billedMinor = $billedMinor;
        $this->expectedExactNum = $expectedExactNum;
        $this->expectedExactDen = $expectedExactDen;
        $this->expectedRoundedMinor = $expectedRoundedMinor;
        $this->deltaMinor = $deltaMinor;
        $this->codes = $codes;
    }

    public function toArray(): array
    {
        return [
            'invoice_line_ref' => $this->invoiceLineRefNorm,
            'po_ref' => $this->poRefNorm,
            'po_line_ref' => $this->poLineRefNorm,
            'qty_canonical' => $this->qtyCanonicalFixed6,
            'billed_minor' => $this->billedMinor,
            'expected_exact_num' => $this->expectedExactNum,
            'expected_exact_den' => $this->expectedExactDen,
            'expected_rounded_minor' => $this->expectedRoundedMinor,
            'delta_minor' => $this->deltaMinor,
            'codes' => $this->codes,
        ];
    }
}
