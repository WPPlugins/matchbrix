<?php

declare(strict_types=1);

namespace SupplierMatch\Domain;

use RuntimeException;
use SupplierMatch\Domain\Exception\InvalidInputException;
use SupplierMatch\Domain\Math\Rational;
use SupplierMatch\Domain\Model\Invoice;
use SupplierMatch\Domain\Model\MatchResult;
use SupplierMatch\Domain\Model\PoLine;
use SupplierMatch\Domain\Model\PriorAllocation;
use SupplierMatch\Domain\Model\PurchaseOrder;
use SupplierMatch\Domain\Model\ReceiptEvent;

/**
 * Pure-PHP in-memory ledger implementing MatchContext for deterministic testing
 * and dry-run batch simulation without any database dependency.
 */
final class InMemoryLedger implements MatchContext
{
    /** @var array<string, array<string, string>> */
    private $suppliers = [];

    /** @var array<string, PurchaseOrder> */
    private $pos = [];

    /** @var array<string, PoLine> */
    private $poLines = [];

    /** @var ReceiptEvent[] */
    private $receipts = [];

    /** @var array<string, ReceiptEvent> */
    private $receiptByKey = [];

    /** @var array<string, Invoice> */
    private $invoicesByKey = [];

    /** @var Invoice[] */
    private $invoiceList = [];

    /** @var PriorAllocation[] */
    private $allocations = [];

    /** @var int */
    private $nextReceiptId = 1;

    /** @var int */
    private $nextInvoiceId = 1;

    /** @var MatchEngine */
    private $engine;

    public function __construct(?MatchEngine $engine = null)
    {
        $this->engine = $engine !== null ? $engine : new MatchEngine();
    }

    public function hasSupplier(string $supplierCodeNorm): bool
    {
        return isset($this->suppliers[$supplierCodeNorm]);
    }

    public function ensureSupplier(string $supplierCodeNorm, string $name): void
    {
        if (!isset($this->suppliers[$supplierCodeNorm])) {
            $this->suppliers[$supplierCodeNorm] = [
                'supplier_code_norm' => $supplierCodeNorm,
                'name' => $name,
            ];
        }
    }

    public function findPurchaseOrder(string $supplierCodeNorm, string $poRefNorm): ?PurchaseOrder
    {
        $key = $supplierCodeNorm . "\x1f" . $poRefNorm;
        return isset($this->pos[$key]) ? $this->pos[$key] : null;
    }

    public function findPoLine(string $supplierCodeNorm, string $poRefNorm, string $poLineRefNorm): ?PoLine
    {
        $key = $supplierCodeNorm . "\x1f" . $poRefNorm . "\x1f" . $poLineRefNorm;
        return isset($this->poLines[$key]) ? $this->poLines[$key] : null;
    }

    public function findReceiptByNaturalKey(string $supplierCodeNorm, string $receiptRefNorm, string $receiptLineRefNorm): ?ReceiptEvent
    {
        $key = $supplierCodeNorm . "\x1f" . $receiptRefNorm . "\x1f" . $receiptLineRefNorm;
        return isset($this->receiptByKey[$key]) ? $this->receiptByKey[$key] : null;
    }

    public function findInvoiceByNaturalKey(string $supplierCodeNorm, string $invoiceRefNorm): ?Invoice
    {
        $key = $supplierCodeNorm . "\x1f" . $invoiceRefNorm;
        return isset($this->invoicesByKey[$key]) ? $this->invoicesByKey[$key] : null;
    }

    public function hasInvoiceWithFingerprint(string $supplierCodeNorm, string $fingerprintHex): bool
    {
        foreach ($this->invoiceList as $inv) {
            if ($inv->getSupplierCodeNorm() === $supplierCodeNorm && $inv->getBusinessFingerprintHex() === $fingerprintHex) {
                return true;
            }
        }
        return false;
    }

    public function hasEarlierDuplicateFingerprint(Invoice $invoice): bool
    {
        foreach ($this->invoiceList as $other) {
            if (
                $other->getSupplierCodeNorm() === $invoice->getSupplierCodeNorm()
                && $other->getId() < $invoice->getId()
                && $other->getBusinessFingerprintHex() === $invoice->getBusinessFingerprintHex()
            ) {
                return true;
            }
        }
        return false;
    }

    public function getReceiptsForPoLine(string $supplierCodeNorm, string $poRefNorm, string $poLineRefNorm): array
    {
        $out = [];
        foreach ($this->receipts as $r) {
            if (
                $r->getSupplierCodeNorm() === $supplierCodeNorm
                && $r->getPoRefNorm() === $poRefNorm
                && $r->getPoLineRefNorm() === $poLineRefNorm
            ) {
                $out[] = $r;
            }
        }
        return $out;
    }

    public function getPriorAllocationsForPoLine(string $supplierCodeNorm, string $poRefNorm, string $poLineRefNorm): array
    {
        $out = [];
        foreach ($this->allocations as $a) {
            if ($a->getPoRefNorm() === $poRefNorm && $a->getPoLineRefNorm() === $poLineRefNorm) {
                // Verify supplier matches via receipt lookup
                foreach ($this->receipts as $r) {
                    if ($r->getId() === $a->getReceiptId() && $r->getSupplierCodeNorm() === $supplierCodeNorm) {
                        $out[] = $a;
                        break;
                    }
                }
            }
        }
        return $out;
    }

    public function getReversedQtyForReceipt(int $receiptId): Rational
    {
        $total = Rational::zero();
        foreach ($this->receipts as $r) {
            if ($r->getReversesReceiptId() === $receiptId) {
                $total = $total->add($r->getQtyCanonical()->abs());
            }
        }
        return $total;
    }

    public function putPurchaseOrder(PurchaseOrder $po): void
    {
        $key = $po->getSupplierCodeNorm() . "\x1f" . $po->getPoRefNorm();
        if (!isset($this->pos[$key])) {
            $this->pos[$key] = $po;
        }
    }

    public function putPoLine(PoLine $line): void
    {
        $key = $line->getSupplierCodeNorm() . "\x1f" . $line->getPoRefNorm() . "\x1f" . $line->getPoLineRefNorm();
        $this->poLines[$key] = $line;
    }

    public function appendReceipt(
        string $supplierCodeNorm,
        string $receiptRef,
        string $receiptRefNorm,
        string $receiptLineRef,
        string $receiptLineRefNorm,
        string $poRefNorm,
        string $poLineRefNorm,
        string $receiptDate,
        string $eventType,
        ?string $reversesRefNorm,
        ?string $reversesLineRefNorm,
        string $uomNorm,
        Rational $packFactor,
        Rational $qtyUom,
        string $eventHashHex,
        int $sourceRowNo = 0
    ): ReceiptEvent {
        $reversesId = null;
        if ($reversesRefNorm !== null && $reversesRefNorm !== '' && $reversesLineRefNorm !== null && $reversesLineRefNorm !== '') {
            $target = $this->findReceiptByNaturalKey($supplierCodeNorm, $reversesRefNorm, $reversesLineRefNorm);
            if ($target === null) {
                throw new InvalidInputException('MISSING_REVERSAL_TARGET', 'Reversal target not found', (int) $sourceRowNo);
            }
            $reversesId = $target->getId();
        }

        $id = $this->nextReceiptId;
        $this->nextReceiptId++;
        $event = new ReceiptEvent(
            $id,
            $supplierCodeNorm,
            $receiptRef,
            $receiptRefNorm,
            $receiptLineRef,
            $receiptLineRefNorm,
            $poRefNorm,
            $poLineRefNorm,
            $receiptDate,
            $eventType,
            $reversesId,
            $uomNorm,
            $packFactor,
            $qtyUom,
            $eventHashHex,
            $sourceRowNo
        );
        $this->receipts[] = $event;
        $this->receiptByKey[$supplierCodeNorm . "\x1f" . $receiptRefNorm . "\x1f" . $receiptLineRefNorm] = $event;
        return $event;
    }

    public function putInvoice(Invoice $draftInvoice): Invoice
    {
        $id = $this->nextInvoiceId;
        $this->nextInvoiceId++;
        $stored = new Invoice(
            $id,
            $draftInvoice->getSupplierCodeNorm(),
            $draftInvoice->getInvoiceRef(),
            $draftInvoice->getInvoiceRefNorm(),
            $draftInvoice->getInvoiceDate(),
            $draftInvoice->getCurrency(),
            $draftInvoice->getScale(),
            $draftInvoice->getSubtotalMinor(),
            $draftInvoice->getTaxMinor(),
            $draftInvoice->getShippingMinor(),
            $draftInvoice->getTotalMinor(),
            $draftInvoice->getBusinessFingerprintHex(),
            Invoice::STATUS_PENDING,
            $draftInvoice->getLines(),
            $draftInvoice->getSourceRowNo()
        );
        $this->invoicesByKey[$stored->getSupplierCodeNorm() . "\x1f" . $stored->getInvoiceRefNorm()] = $stored;
        $this->invoiceList[] = $stored;
        return $stored;
    }

    public function matchInvoice(string $supplierCode, string $invoiceRef): MatchResult
    {
        $supNorm = ReferenceNormalizer::normalize($supplierCode);
        $invNorm = ReferenceNormalizer::normalize($invoiceRef);
        $key = $supNorm . "\x1f" . $invNorm;
        if (!isset($this->invoicesByKey[$key])) {
            throw new RuntimeException('Unknown invoice for supplier');
        }

        $invoice = $this->invoicesByKey[$key];
        $result = $this->engine->evaluate($invoice, $this);

        if ($result->getOutcome() !== MatchResult::OUTCOME_HOLD) {
            foreach ($result->getAllocations() as $slice) {
                $this->allocations[] = new PriorAllocation(
                    $slice->getReceiptId(),
                    $slice->getPoRefNorm(),
                    $slice->getPoLineRefNorm(),
                    $slice->getQtyAllocatedCanonical()
                );
            }
        }

        $updated = $invoice->withStatus($result->getOutcome());
        $this->invoicesByKey[$key] = $updated;
        foreach ($this->invoiceList as $idx => $item) {
            if ($item->getId() === $updated->getId()) {
                $this->invoiceList[$idx] = $updated;
                break;
            }
        }

        return $result;
    }
}
