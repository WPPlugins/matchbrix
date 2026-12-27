<?php

declare(strict_types=1);

namespace SupplierMatch\Domain;

use RuntimeException;
use SupplierMatch\Domain\Math\BigInt;
use SupplierMatch\Domain\Math\Rational;
use SupplierMatch\Domain\Model\AllocationSlice;
use SupplierMatch\Domain\Model\Invoice;
use SupplierMatch\Domain\Model\LineMatchEvidence;
use SupplierMatch\Domain\Model\MatchResult;

/**
 * Pure-PHP 3-way matching engine implementing docs/rules.md v1.0.0.
 *
 * Performs exact rational arithmetic, line identity resolution via
 * (supplier, po_ref_norm, po_line_ref_norm), FIFO ledger consumption,
 * duplicate fingerprint detection, and strict dual rounding caps with zero floats.
 */
final class MatchEngine
{
    public function evaluate(Invoice $invoice, MatchContext $context): MatchResult
    {
        if (
            $invoice->getStatus() === Invoice::STATUS_MATCHED
            || $invoice->getStatus() === Invoice::STATUS_MATCHED_WITH_ROUNDING
        ) {
            throw new RuntimeException('Invoice is already finalized');
        }

        $supNorm = $invoice->getSupplierCodeNorm();
        $scale = $invoice->getScale();
        $blockingCodes = [];
        $infoCodes = [];

        $addBlock = static function (string $code) use (&$blockingCodes): void {
            if (!in_array($code, $blockingCodes, true)) {
                $blockingCodes[] = $code;
            }
        };

        $addInfo = static function (string $code) use (&$infoCodes): void {
            if (!in_array($code, $infoCodes, true)) {
                $infoCodes[] = $code;
            }
        };

        if ($context->hasEarlierDuplicateFingerprint($invoice)) {
            $addBlock('DUPLICATE_BUSINESS_FINGERPRINT');
        }

        $expectedGrandTotal = $invoice->getSubtotalMinor()
            ->add($invoice->getTaxMinor())
            ->add($invoice->getShippingMinor());
        if (!$expectedGrandTotal->equals($invoice->getTotalMinor())) {
            $addBlock('HEADER_TOTAL_MISMATCH');
        }

        $declaredRowSumMinor = BigInt::zero();
        foreach ($invoice->getLines() as $line) {
            $declaredRowSumMinor = $declaredRowSumMinor->add($line->getBilledMinor());
        }
        $headerVsRowsDeltaMinor = $invoice->getSubtotalMinor()->sub($declaredRowSumMinor);
        $absHeaderVsRows = $headerVsRowsDeltaMinor->abs();
        $oneBig = BigInt::one();
        if ($absHeaderVsRows->compare($oneBig) > 0) {
            $addBlock('HEADER_SUBTOTAL_MISMATCH');
        } elseif ($absHeaderVsRows->equals($oneBig)) {
            $addInfo('HEADER_SUBTOTAL_ROUNDING_APPLIED');
        }

        if ($invoice->getTaxMinor()->isPositive()) {
            $addInfo('NON_LINE_TAX_PRESENT');
        }
        if ($invoice->getShippingMinor()->isPositive()) {
            $addInfo('NON_LINE_SHIPPING_PRESENT');
        }

        /** @var array<string, array<string, mixed>> $workingStates */
        $workingStates = [];
        /** @var LineMatchEvidence[] $lineResults */
        $lineResults = [];
        /** @var AllocationSlice[] $plannedAllocations */
        $plannedAllocations = [];
        $allLinesPriceComparable = true;
        $totalExpectedExact = Rational::zero();
        $sumAbsLineDelta = BigInt::zero();
        $tenPowScale = Rational::fromBigInt(BigInt::pow10($scale));

        foreach ($invoice->getLines() as $line) {
            $poRefNorm = $line->getPoRefNorm();
            $poLineRefNorm = $line->getPoLineRefNorm();
            $poLineKey = $supNorm . "\x1f" . $poRefNorm . "\x1f" . $poLineRefNorm;
            $lineCodes = [];

            // Internal invoice line math check
            $pMinor = $line->getQtyUom()->mul($line->getUnitPriceUom())->mul($tenPowScale);
            if ($pMinor->isInteger()) {
                if (!$pMinor->getNumerator()->equals($line->getBilledMinor())) {
                    $addBlock('INVOICE_LINE_MATH_MISMATCH');
                    $lineCodes[] = 'INVOICE_LINE_MATH_MISMATCH';
                }
            } else {
                // $pMinor is already multiplied by 10^scale, so floorCeilMinor(0) computes minor floor/ceil bounds
                [$fl, $cl] = $pMinor->floorCeilMinor(0);
                if (!$line->getBilledMinor()->equals($fl) && !$line->getBilledMinor()->equals($cl)) {
                    $addBlock('INVOICE_LINE_MATH_MISMATCH');
                    $lineCodes[] = 'INVOICE_LINE_MATH_MISMATCH';
                }
            }

            $po = $context->findPurchaseOrder($supNorm, $poRefNorm);
            $poLine = $context->findPoLine($supNorm, $poRefNorm, $poLineRefNorm);

            if ($po === null || $poLine === null) {
                $allLinesPriceComparable = false;
                $addBlock('PO_LINE_NOT_FOUND');
                $lineCodes[] = 'PO_LINE_NOT_FOUND';
                $lineResults[] = new LineMatchEvidence(
                    $line->getInvoiceLineRefNorm(),
                    $poRefNorm,
                    $poLineRefNorm,
                    $line->getQtyCanonical()->formatFixed(6),
                    $line->getBilledMinor()->toInt(),
                    null,
                    null,
                    null,
                    null,
                    $lineCodes
                );
                continue;
            }

            if ($po->getStatus() === 'CANCELLED') {
                $addBlock('PO_CANCELLED');
                $lineCodes[] = 'PO_CANCELLED';
            }

            $expectedExactNum = null;
            $expectedExactDen = null;
            $expectedRoundedMinorInt = null;
            $deltaMinorInt = null;

            if ($invoice->getCurrency() !== $po->getCurrency()) {
                $allLinesPriceComparable = false;
                $addBlock('CURRENCY_MISMATCH');
                $lineCodes[] = 'CURRENCY_MISMATCH';
            } else {
                $expectedExact = $line->getQtyCanonical()->mul($poLine->getUnitPriceCanonical());
                $expectedRounded = $expectedExact->roundHalfUpMinor($scale);
                $delta = $line->getBilledMinor()->sub($expectedRounded);
                $totalExpectedExact = $totalExpectedExact->add($expectedExact);
                $sumAbsLineDelta = $sumAbsLineDelta->add($delta->abs());

                $expectedExactNum = $expectedExact->getNumerator()->toString();
                $expectedExactDen = $expectedExact->getDenominator()->toString();
                $expectedRoundedMinorInt = $expectedRounded->toInt();
                $deltaMinorInt = $delta->toInt();

                if ($delta->abs()->compare($oneBig) > 0) {
                    $addBlock('LINE_VARIANCE_EXCEEDS_CAP');
                    $lineCodes[] = 'LINE_VARIANCE_EXCEEDS_CAP';
                } elseif ($delta->abs()->equals($oneBig)) {
                    $addInfo('LINE_ROUNDING_APPLIED');
                    $lineCodes[] = 'LINE_ROUNDING_APPLIED';
                }
            }

            if (
                $poLine->getSkuNorm() !== ''
                && $line->getSkuNorm() !== ''
                && $poLine->getSkuNorm() !== $line->getSkuNorm()
            ) {
                $addBlock('SKU_MISMATCH');
                $lineCodes[] = 'SKU_MISMATCH';
            }

            if (
                $line->getUomNorm() === $poLine->getCanonicalUomNorm()
                && !$line->getPackFactor()->equals(Rational::one())
            ) {
                $addBlock('PACK_FACTOR_UOM_MISMATCH');
                $lineCodes[] = 'PACK_FACTOR_UOM_MISMATCH';
            } elseif (
                $line->getUomNorm() === $poLine->getOrderedUomNorm()
                && !$line->getPackFactor()->equals($poLine->getPackFactor())
            ) {
                $addBlock('PACK_FACTOR_UOM_MISMATCH');
                $lineCodes[] = 'PACK_FACTOR_UOM_MISMATCH';
            }

            if (!isset($workingStates[$poLineKey])) {
                $workingStates[$poLineKey] = $this->buildWorkingState(
                    $context->getReceiptsForPoLine($supNorm, $poRefNorm, $poLineRefNorm),
                    $context->getPriorAllocationsForPoLine($supNorm, $poRefNorm, $poLineRefNorm)
                );
            }

            if (!$workingStates[$poLineKey]['has_positive_receipt']) {
                $addBlock('NO_RECEIPTS_FOUND');
                $lineCodes[] = 'NO_RECEIPTS_FOUND';
            } else {
                /** @var Rational $cumDemand */
                $cumDemand = $workingStates[$poLineKey]['cumulative_invoice_demand']->add($line->getQtyCanonical());
                $workingStates[$poLineKey]['cumulative_invoice_demand'] = $cumDemand;

                /** @var Rational $priorAllocated */
                $priorAllocated = $workingStates[$poLineKey]['prior_allocated'];
                if ($priorAllocated->add($cumDemand)->compare($poLine->getQtyOrderedCanonical()) > 0) {
                    $addBlock('QTY_EXCEEDS_PO_ORDERED');
                    $lineCodes[] = 'QTY_EXCEEDS_PO_ORDERED';
                }

                /** @var Rational $netAvailable */
                $netAvailable = $workingStates[$poLineKey]['net_available'];
                if ($netAvailable->compare(Rational::zero()) <= 0 && $workingStates[$poLineKey]['has_negative_event']) {
                    $addBlock('RECEIPT_DEFICIT_AFTER_REVERSAL');
                    $lineCodes[] = 'RECEIPT_DEFICIT_AFTER_REVERSAL';
                } elseif ($line->getQtyCanonical()->compare($netAvailable) > 0) {
                    $addBlock('QTY_EXCEEDS_AVAILABLE_RECEIPT');
                    $lineCodes[] = 'QTY_EXCEEDS_AVAILABLE_RECEIPT';
                } else {
                    $remainingToAlloc = $line->getQtyCanonical();
                    $slices = [];
                    foreach ($workingStates[$poLineKey]['lots'] as &$lot) {
                        if ($remainingToAlloc->compare(Rational::zero()) <= 0) {
                            break;
                        }
                        /** @var Rational $lotOpen */
                        $lotOpen = $lot['open_qty'];
                        if ($lotOpen->compare(Rational::zero()) <= 0) {
                            continue;
                        }
                        $take = $lotOpen->min($remainingToAlloc);
                        $lot['open_qty'] = $lotOpen->sub($take);
                        $remainingToAlloc = $remainingToAlloc->sub($take);
                        $slices[] = [$lot, $take];
                    }
                    unset($lot);

                    $workingStates[$poLineKey]['net_available'] = $netAvailable->sub($line->getQtyCanonical());

                    if (!$remainingToAlloc->isZero()) {
                        $addBlock('QTY_EXCEEDS_AVAILABLE_RECEIPT');
                        $lineCodes[] = 'QTY_EXCEEDS_AVAILABLE_RECEIPT';
                    } else {
                        $allocRunningMinor = BigInt::zero();
                        $sliceCount = count($slices);
                        foreach ($slices as $idxS => $pair) {
                            $lotRef = $pair[0];
                            /** @var Rational $takeQty */
                            $takeQty = $pair[1];
                            if ($idxS < $sliceCount - 1) {
                                $propExact = Rational::fromBigInt($line->getBilledMinor())
                                    ->mul($takeQty->div($line->getQtyCanonical()));
                                $sliceMinor = $propExact->roundHalfUpMinor(0);
                                $allocRunningMinor = $allocRunningMinor->add($sliceMinor);
                            } else {
                                $sliceMinor = $line->getBilledMinor()->sub($allocRunningMinor);
                            }

                            $amountRational = Rational::of($sliceMinor, BigInt::pow10($scale));
                            $plannedAllocations[] = new AllocationSlice(
                                $line->getInvoiceLineRefNorm(),
                                $poRefNorm,
                                $poLineRefNorm,
                                $lotRef['receipt_id'],
                                $lotRef['receipt_ref_norm'],
                                $lotRef['receipt_line_ref_norm'],
                                $takeQty,
                                $amountRational->formatFixed(6)
                            );
                        }
                    }
                }
            }

            $lineResults[] = new LineMatchEvidence(
                $line->getInvoiceLineRefNorm(),
                $poRefNorm,
                $poLineRefNorm,
                $line->getQtyCanonical()->formatFixed(6),
                $line->getBilledMinor()->toInt(),
                $expectedExactNum,
                $expectedExactDen,
                $expectedRoundedMinorInt,
                $deltaMinorInt,
                $lineCodes
            );
        }

        $expectedInvoiceNetMinorInt = null;
        $headerVsExpectedNetDeltaInt = null;
        $headerVsExpectedNetDelta = null;

        if ($allLinesPriceComparable) {
            $expectedInvoiceNetMinor = $totalExpectedExact->roundHalfUpMinor($scale);
            $headerVsExpectedNetDelta = $invoice->getSubtotalMinor()->sub($expectedInvoiceNetMinor);
            $expectedInvoiceNetMinorInt = $expectedInvoiceNetMinor->toInt();
            $headerVsExpectedNetDeltaInt = $headerVsExpectedNetDelta->toInt();

            if (
                $sumAbsLineDelta->compare($oneBig) > 0
                || $headerVsExpectedNetDelta->abs()->compare($oneBig) > 0
            ) {
                $addBlock('INVOICE_ROUNDING_CAP_EXCEEDED');
            } elseif ($headerVsExpectedNetDelta->abs()->equals($oneBig)) {
                $addInfo('INVOICE_NET_ROUNDING_APPLIED');
            }
        }

        if ($blockingCodes !== []) {
            $outcome = MatchResult::OUTCOME_HOLD;
            $finalAllocs = [];
        } elseif (
            $sumAbsLineDelta->isPositive()
            || ($headerVsExpectedNetDelta !== null && !$headerVsExpectedNetDelta->isZero())
            || !$headerVsRowsDeltaMinor->isZero()
        ) {
            $outcome = MatchResult::OUTCOME_MATCHED_WITH_ROUNDING;
            $finalAllocs = $plannedAllocations;
        } else {
            $outcome = MatchResult::OUTCOME_MATCHED;
            $finalAllocs = $plannedAllocations;
        }

        return new MatchResult(
            $invoice->getInvoiceRefNorm(),
            $invoice->getCurrency(),
            $scale,
            $invoice->getBusinessFingerprintHex(),
            $outcome,
            $blockingCodes,
            $infoCodes,
            $invoice->getSubtotalMinor()->toInt(),
            $declaredRowSumMinor->toInt(),
            $expectedInvoiceNetMinorInt,
            $sumAbsLineDelta->toInt(),
            $headerVsExpectedNetDeltaInt,
            $headerVsRowsDeltaMinor->toInt(),
            $lineResults,
            $finalAllocs
        );
    }

    /**
     * @param \SupplierMatch\Domain\Model\ReceiptEvent[] $lineReceipts
     * @param \SupplierMatch\Domain\Model\PriorAllocation[] $priorAllocs
     */
    private function buildWorkingState(array $lineReceipts, array $priorAllocs): array
    {
        $priorByRcpt = [];
        $totalPriorAllocated = Rational::zero();
        foreach ($priorAllocs as $alloc) {
            $rid = $alloc->getReceiptId();
            $prev = isset($priorByRcpt[$rid]) ? $priorByRcpt[$rid] : Rational::zero();
            $priorByRcpt[$rid] = $prev->add($alloc->getQtyAllocatedCanonical());
            $totalPriorAllocated = $totalPriorAllocated->add($alloc->getQtyAllocatedCanonical());
        }

        $positiveLots = [];
        $lotIndexById = [];
        $negativeEvents = [];
        $totalNetReceipts = Rational::zero();
        $hasPositiveReceipt = false;
        $hasNegativeEvent = false;

        foreach ($lineReceipts as $receipt) {
            $qty = $receipt->getQtyCanonical();
            $totalNetReceipts = $totalNetReceipts->add($qty);
            if ($qty->isPositive()) {
                $hasPositiveReceipt = true;
                $used = isset($priorByRcpt[$receipt->getId()]) ? $priorByRcpt[$receipt->getId()] : Rational::zero();
                $open = $qty->sub($used)->max(Rational::zero());
                $idx = count($positiveLots);
                $positiveLots[] = [
                    'receipt_id' => $receipt->getId(),
                    'receipt_ref_norm' => $receipt->getReceiptRefNorm(),
                    'receipt_line_ref_norm' => $receipt->getReceiptLineRefNorm(),
                    'open_qty' => $open,
                ];
                $lotIndexById[$receipt->getId()] = $idx;
            } else {
                $hasNegativeEvent = true;
                $negativeEvents[] = $receipt;
            }
        }

        $spilloverNeg = Rational::zero();
        foreach ($negativeEvents as $neg) {
            $amt = $neg->getQtyCanonical()->abs();
            $targetId = $neg->getReversesReceiptId();
            if ($targetId !== null && isset($lotIndexById[$targetId])) {
                $idx = $lotIndexById[$targetId];
                /** @var Rational $open */
                $open = $positiveLots[$idx]['open_qty'];
                $absorbed = $open->min($amt);
                $positiveLots[$idx]['open_qty'] = $open->sub($absorbed);
                $amt = $amt->sub($absorbed);
            }
            $spilloverNeg = $spilloverNeg->add($amt);
        }

        foreach ($positiveLots as &$lot) {
            if ($spilloverNeg->compare(Rational::zero()) <= 0) {
                break;
            }
            /** @var Rational $open */
            $open = $lot['open_qty'];
            $absorbed = $open->min($spilloverNeg);
            $lot['open_qty'] = $open->sub($absorbed);
            $spilloverNeg = $spilloverNeg->sub($absorbed);
        }
        unset($lot);

        return [
            'has_positive_receipt' => $hasPositiveReceipt,
            'has_negative_event' => $hasNegativeEvent,
            'prior_allocated' => $totalPriorAllocated,
            'cumulative_invoice_demand' => Rational::zero(),
            'net_available' => $totalNetReceipts->sub($totalPriorAllocated),
            'lots' => $positiveLots,
        ];
    }
}
