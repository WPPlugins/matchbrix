<?php

declare(strict_types=1);

namespace SupplierMatch\Domain\Model;

/**
 * Complete deterministic 3-way match outcome and audit evidence.
 */
final class MatchResult
{
    public const RULES_VERSION = '1.0.0';
    public const OUTCOME_MATCHED = 'MATCHED';
    public const OUTCOME_MATCHED_WITH_ROUNDING = 'MATCHED_WITH_ROUNDING';
    public const OUTCOME_HOLD = 'HOLD';

    /** @var string */
    private $invoiceRefNorm;

    /** @var string */
    private $currency;

    /** @var int */
    private $minorUnitScale;

    /** @var string */
    private $businessFingerprintHex;

    /** @var string */
    private $outcome;

    /** @var string[] */
    private $blockingCodes;

    /** @var string[] */
    private $infoCodes;

    /** @var int */
    private $invoiceSubtotalMinor;

    /** @var int */
    private $declaredRowSumMinor;

    /** @var int|null */
    private $expectedInvoiceNetMinor;

    /** @var int */
    private $sumAbsLineDeltaMinor;

    /** @var int|null */
    private $headerVsExpectedNetDeltaMinor;

    /** @var int */
    private $headerVsRowsDeltaMinor;

    /** @var LineMatchEvidence[] */
    private $lines;

    /** @var AllocationSlice[] */
    private $allocations;

    /**
     * @param string[] $blockingCodes
     * @param string[] $infoCodes
     * @param LineMatchEvidence[] $lines
     * @param AllocationSlice[] $allocations
     */
    public function __construct(
        string $invoiceRefNorm,
        string $currency,
        int $minorUnitScale,
        string $businessFingerprintHex,
        string $outcome,
        array $blockingCodes,
        array $infoCodes,
        int $invoiceSubtotalMinor,
        int $declaredRowSumMinor,
        ?int $expectedInvoiceNetMinor,
        int $sumAbsLineDeltaMinor,
        ?int $headerVsExpectedNetDeltaMinor,
        int $headerVsRowsDeltaMinor,
        array $lines,
        array $allocations
    ) {
        $this->invoiceRefNorm = $invoiceRefNorm;
        $this->currency = $currency;
        $this->minorUnitScale = $minorUnitScale;
        $this->businessFingerprintHex = $businessFingerprintHex;
        $this->outcome = $outcome;
        $this->blockingCodes = $blockingCodes;
        $this->infoCodes = $infoCodes;
        $this->invoiceSubtotalMinor = $invoiceSubtotalMinor;
        $this->declaredRowSumMinor = $declaredRowSumMinor;
        $this->expectedInvoiceNetMinor = $expectedInvoiceNetMinor;
        $this->sumAbsLineDeltaMinor = $sumAbsLineDeltaMinor;
        $this->headerVsExpectedNetDeltaMinor = $headerVsExpectedNetDeltaMinor;
        $this->headerVsRowsDeltaMinor = $headerVsRowsDeltaMinor;
        $this->lines = $lines;
        $this->allocations = $allocations;
    }

    public function getOutcome(): string
    {
        return $this->outcome;
    }

    /**
     * @return string[]
     */
    public function getBlockingCodes(): array
    {
        return $this->blockingCodes;
    }

    /**
     * @return string[]
     */
    public function getInfoCodes(): array
    {
        return $this->infoCodes;
    }

    /**
     * @return AllocationSlice[]
     */
    public function getAllocations(): array
    {
        return $this->allocations;
    }

    public function getInvoiceSubtotalMinor(): int
    {
        return $this->invoiceSubtotalMinor;
    }

    public function getExpectedInvoiceNetMinor(): ?int
    {
        return $this->expectedInvoiceNetMinor;
    }

    public function getSumAbsLineDeltaMinor(): int
    {
        return $this->sumAbsLineDeltaMinor;
    }

    public function getHeaderVsExpectedNetDeltaMinor(): ?int
    {
        return $this->headerVsExpectedNetDeltaMinor;
    }

    public function getHeaderVsRowsDeltaMinor(): int
    {
        return $this->headerVsRowsDeltaMinor;
    }

    public function toArray(): array
    {
        $lineArr = [];
        foreach ($this->lines as $line) {
            $lineArr[] = $line->toArray();
        }
        $allocArr = [];
        foreach ($this->allocations as $alloc) {
            $allocArr[] = $alloc->toArray();
        }

        return [
            'invoice_ref' => $this->invoiceRefNorm,
            'currency' => $this->currency,
            'minor_unit_scale' => $this->minorUnitScale,
            'business_fingerprint' => $this->businessFingerprintHex,
            'outcome' => $this->outcome,
            'blocking_codes' => $this->blockingCodes,
            'info_codes' => $this->infoCodes,
            'invoice_subtotal_minor' => $this->invoiceSubtotalMinor,
            'declared_row_sum_minor' => $this->declaredRowSumMinor,
            'expected_invoice_net_minor' => $this->expectedInvoiceNetMinor,
            'sum_abs_line_delta_minor' => $this->sumAbsLineDeltaMinor,
            'header_vs_expected_net_delta_minor' => $this->headerVsExpectedNetDeltaMinor,
            'header_vs_rows_delta_minor' => $this->headerVsRowsDeltaMinor,
            'lines' => $lineArr,
            'allocations' => $allocArr,
        ];
    }
}
