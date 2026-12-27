<?php

declare(strict_types=1);

namespace SupplierMatch\Infrastructure\Csv;

if (!defined('ABSPATH')) {
    exit;
}

use SupplierMatch\Domain\CurrencyRegistry;
use SupplierMatch\Domain\DateValidator;
use SupplierMatch\Domain\Exception\InvalidInputException;
use SupplierMatch\Domain\InMemoryLedger;
use SupplierMatch\Domain\InvoiceFingerprint;
use SupplierMatch\Domain\Math\Rational;
use SupplierMatch\Domain\Model\Invoice;
use SupplierMatch\Domain\Model\InvoiceLine;
use SupplierMatch\Domain\Model\PoLine;
use SupplierMatch\Domain\Model\PurchaseOrder;
use SupplierMatch\Domain\Model\ReceiptEvent;
use SupplierMatch\Domain\ReferenceNormalizer;

/**
 * Contract-enforcing CSV batch validator and dry-run/commit ingestor
 * matching docs/csv-contract.md v1.0.
 */
final class CsvBatchIngestor
{
    /** @var StrictCsvReader */
    private $reader;

    public function __construct(?StrictCsvReader $reader = null)
    {
        $this->reader = $reader !== null ? $reader : new StrictCsvReader();
    }

    public function ingestPoLinesBytes(string $rawBytes, InMemoryLedger $ledger, bool $dryRun = false): array
    {
        $rows = $this->reader->parseBytes($rawBytes, CsvContract::PO_LINES_HEADERS);

        /** @var array<string, string> $stagedSuppliers */
        $stagedSuppliers = [];
        /** @var array<string, array{0: string, 1: string, 2: string, 3: string}> $stagedPos */
        $stagedPos = [];
        /** @var PoLine[] $stagedLines */
        $stagedLines = [];
        /** @var array<string, bool> $fileLineKeys */
        $fileLineKeys = [];
        $results = [];

        foreach ($rows as $entry) {
            $rowNo = $entry['row_no'];
            $r = $entry['fields'];

            $supNorm = ReferenceNormalizer::normalize($r['supplier_code'], $rowNo, 'supplier_code');
            $supName = trim($r['supplier_name']);
            if (!$ledger->hasSupplier($supNorm) && !isset($stagedSuppliers[$supNorm])) {
                if ($supName === '' || strlen($supName) > 191) {
                    throw new InvalidInputException(
                        'INVALID_INPUT',
                        'supplier_name required for new supplier',
                        (int) $rowNo,
                        'supplier_name'
                    );
                }
                $stagedSuppliers[$supNorm] = $supName;
            }

            $poNorm = ReferenceNormalizer::normalize($r['po_ref'], $rowNo, 'po_ref');
            $poDate = DateValidator::validateIsoDate($r['po_date'], $rowNo, 'po_date');
            [$currency] = CurrencyRegistry::validateAndScale($r['currency'], $rowNo);
            $poLineNorm = ReferenceNormalizer::normalize($r['po_line_ref'], $rowNo, 'po_line_ref');
            $skuNorm = ReferenceNormalizer::normalize($r['sku'], $rowNo, 'sku', true, 100);
            $uomNorm = ReferenceNormalizer::normalize($r['uom'], $rowNo, 'uom', false, 16);
            $canonUomNorm = ReferenceNormalizer::normalize($r['canonical_uom'], $rowNo, 'canonical_uom', false, 16);

            $packFactor = Rational::fromDecimalString($r['pack_factor'], $rowNo, 'pack_factor');
            if (!$packFactor->isPositive()) {
                throw new InvalidInputException('INVALID_PACK_FACTOR', 'pack_factor must be > 0', (int) $rowNo, 'pack_factor');
            }
            if ($uomNorm === $canonUomNorm && !$packFactor->equals(Rational::one())) {
                throw new InvalidInputException(
                    'INVALID_PACK_FACTOR',
                    'pack_factor must equal 1 when uom equals canonical_uom',
                    (int) $rowNo,
                    'pack_factor'
                );
            }

            $qtyUom = Rational::fromDecimalString($r['qty'], $rowNo, 'qty');
            if (!$qtyUom->isPositive()) {
                throw new InvalidInputException('NON_POSITIVE_QTY', 'PO qty must be > 0', (int) $rowNo, 'qty');
            }

            $unitPrice = Rational::fromDecimalString($r['unit_price'], $rowNo, 'unit_price');
            if ($unitPrice->isNegative()) {
                throw new InvalidInputException('NEGATIVE_AMOUNT', 'PO unit_price must be >= 0', (int) $rowNo, 'unit_price');
            }

            $poKey = $supNorm . "\x1f" . $poNorm;
            if (isset($stagedPos[$poKey]) && ($stagedPos[$poKey][2] !== $poDate || $stagedPos[$poKey][3] !== $currency)) {
                throw new InvalidInputException('PO_HEADER_INCONSISTENCY', 'Inconsistent po_date/currency in batch', (int) $rowNo);
            }
            $existingPo = $ledger->findPurchaseOrder($supNorm, $poNorm);
            if ($existingPo !== null && ($existingPo->getPoDate() !== $poDate || $existingPo->getCurrency() !== $currency)) {
                throw new InvalidInputException('PO_HEADER_INCONSISTENCY', 'Conflicts with existing PO header', (int) $rowNo);
            }
            $stagedPos[$poKey] = [$supNorm, $poNorm, $poDate, $currency];

            $lineKey = $supNorm . "\x1f" . $poNorm . "\x1f" . $poLineNorm;
            if (isset($fileLineKeys[$lineKey])) {
                throw new InvalidInputException('PO_HEADER_INCONSISTENCY', 'Duplicate PO line in same CSV', (int) $rowNo, 'po_line_ref');
            }
            $fileLineKeys[$lineKey] = true;

            $rowHash = self::computeRowHash([
                $supNorm,
                $poNorm,
                $poDate,
                $currency,
                $poLineNorm,
                $skuNorm,
                $uomNorm,
                $packFactor->formatFixed(6),
                $canonUomNorm,
                $qtyUom->formatFixed(6),
                $unitPrice->formatFixed(6),
            ]);

            $existingLine = $ledger->findPoLine($supNorm, $poNorm, $poLineNorm);
            if ($existingLine !== null) {
                if ($existingLine->getSourceRowHashHex() === $rowHash) {
                    $results[] = ['row_no' => $rowNo, 'action' => 'IDEMPOTENT_SKIP'];
                    continue;
                }
                throw new InvalidInputException(
                    'PO_LINE_IMMUTABLE_WITH_ACTIVITY',
                    'PO line key collision with different payload',
                    (int) $rowNo
                );
            }

            $results[] = ['row_no' => $rowNo, 'action' => 'NEW'];
            $stagedLines[] = new PoLine(
                $supNorm,
                trim($r['po_ref']),
                $poNorm,
                trim($r['po_line_ref']),
                $poLineNorm,
                $skuNorm,
                trim($r['description']),
                $uomNorm,
                $canonUomNorm,
                $packFactor,
                $qtyUom,
                $unitPrice,
                $rowHash,
                $rowNo
            );
        }

        if (!$dryRun) {
            foreach ($stagedSuppliers as $supNorm => $name) {
                $ledger->ensureSupplier($supNorm, $name);
            }
            foreach ($stagedPos as $poData) {
                $ledger->putPurchaseOrder(new PurchaseOrder($poData[0], $poData[1], $poData[2], $poData[3], 'OPEN'));
            }
            foreach ($stagedLines as $line) {
                $ledger->putPoLine($line);
            }
        }

        return [
            'status' => $dryRun ? 'DRY_RUN' : 'COMMITTED',
            'rows' => $results,
        ];
    }

    public function ingestReceiptEventsBytes(string $rawBytes, InMemoryLedger $ledger, bool $dryRun = false): array
    {
        $rows = $this->reader->parseBytes($rawBytes, CsvContract::RECEIPT_EVENTS_HEADERS);

        $staged = [];
        /** @var array<string, bool> $fileKeys */
        $fileKeys = [];
        /** @var array<string, array{event_type: string, po_line_key: string, qty_canonical: Rational}> $stagedByKey */
        $stagedByKey = [];
        /** @var array<string, Rational> $reversedQtyByTargetKey */
        $reversedQtyByTargetKey = [];
        $results = [];

        foreach ($rows as $entry) {
            $rowNo = $entry['row_no'];
            $r = $entry['fields'];

            $supNorm = ReferenceNormalizer::normalize($r['supplier_code'], $rowNo, 'supplier_code');
            if (!$ledger->hasSupplier($supNorm)) {
                throw new InvalidInputException('UNKNOWN_SUPPLIER', 'Unknown supplier ' . esc_html((string) $supNorm), (int) $rowNo, 'supplier_code');
            }

            $rcptRefNorm = ReferenceNormalizer::normalize($r['receipt_ref'], $rowNo, 'receipt_ref');
            $rcptLineNorm = ReferenceNormalizer::normalize($r['receipt_line_ref'], $rowNo, 'receipt_line_ref');
            $poNorm = ReferenceNormalizer::normalize($r['po_ref'], $rowNo, 'po_ref');
            $poLineNorm = ReferenceNormalizer::normalize($r['po_line_ref'], $rowNo, 'po_line_ref');

            $poLine = $ledger->findPoLine($supNorm, $poNorm, $poLineNorm);
            if ($poLine === null) {
                throw new InvalidInputException('UNKNOWN_PO_LINE_FOR_RECEIPT', 'PO line does not exist', (int) $rowNo, 'po_line_ref');
            }
            $poLineKey = $supNorm . "\x1f" . $poNorm . "\x1f" . $poLineNorm;

            $rcptDate = DateValidator::validateIsoDate($r['receipt_date'], $rowNo, 'receipt_date');
            $eventType = ReferenceNormalizer::normalize($r['event_type'], $rowNo, 'event_type', false, 16);
            if (!in_array($eventType, [ReceiptEvent::EVENT_RECEIPT, ReceiptEvent::EVENT_RETURN, ReceiptEvent::EVENT_REVERSAL], true)) {
                throw new InvalidInputException('INVALID_EVENT_TYPE', 'Invalid event_type ' . esc_html((string) $eventType), (int) $rowNo, 'event_type');
            }

            $revRefNorm = ReferenceNormalizer::normalize($r['reverses_receipt_ref'], $rowNo, 'reverses_receipt_ref', true);
            $revLineNorm = ReferenceNormalizer::normalize($r['reverses_receipt_line_ref'], $rowNo, 'reverses_receipt_line_ref', true);
            if ($eventType === ReceiptEvent::EVENT_RECEIPT && ($revRefNorm !== '' || $revLineNorm !== '')) {
                throw new InvalidInputException('INVALID_INPUT', 'RECEIPT must not specify reverses_receipt_ref', (int) $rowNo);
            }
            if ($eventType === ReceiptEvent::EVENT_REVERSAL && ($revRefNorm === '' || $revLineNorm === '')) {
                throw new InvalidInputException('MISSING_REVERSAL_TARGET', 'REVERSAL requires target receipt ref and line ref', (int) $rowNo);
            }
            if (($revRefNorm === '') !== ($revLineNorm === '')) {
                throw new InvalidInputException('MISSING_REVERSAL_TARGET', 'Both reverses_receipt_ref and reverses_receipt_line_ref required', (int) $rowNo);
            }

            $uomNorm = ReferenceNormalizer::normalize($r['uom'], $rowNo, 'uom', false, 16);
            $packFactor = Rational::fromDecimalString($r['pack_factor'], $rowNo, 'pack_factor');
            if (!$packFactor->isPositive()) {
                throw new InvalidInputException('INVALID_PACK_FACTOR', 'pack_factor must be > 0', (int) $rowNo, 'pack_factor');
            }
            if ($uomNorm === $poLine->getCanonicalUomNorm() && !$packFactor->equals(Rational::one())) {
                throw new InvalidInputException('INVALID_PACK_FACTOR', 'Canonical UOM requires pack_factor=1', (int) $rowNo, 'pack_factor');
            }
            if ($uomNorm === $poLine->getOrderedUomNorm() && !$packFactor->equals($poLine->getPackFactor())) {
                throw new InvalidInputException('INVALID_PACK_FACTOR', 'Ordered UOM pack_factor mismatch', (int) $rowNo, 'pack_factor');
            }

            $qtyUom = Rational::fromDecimalString($r['qty'], $rowNo, 'qty');
            if ($eventType === ReceiptEvent::EVENT_RECEIPT && !$qtyUom->isPositive()) {
                throw new InvalidInputException('INVALID_RECEIPT_SIGN', 'RECEIPT qty must be > 0', (int) $rowNo, 'qty');
            }
            if (($eventType === ReceiptEvent::EVENT_RETURN || $eventType === ReceiptEvent::EVENT_REVERSAL) && !$qtyUom->isNegative()) {
                throw new InvalidInputException('INVALID_RECEIPT_SIGN', esc_html((string) $eventType) . ' qty must be < 0', (int) $rowNo, 'qty');
            }
            $qtyCanon = $qtyUom->mul($packFactor);

            if ($revRefNorm !== '') {
                $targetKey = $supNorm . "\x1f" . $revRefNorm . "\x1f" . $revLineNorm;
                $existingTarget = $ledger->findReceiptByNaturalKey($supNorm, $revRefNorm, $revLineNorm);
                $targetPoLineKey = null;
                $targetEventType = null;
                $targetQtyCanon = null;
                $priorReversed = Rational::zero();

                if ($existingTarget !== null) {
                    $targetPoLineKey = $existingTarget->getSupplierCodeNorm() . "\x1f" . $existingTarget->getPoRefNorm() . "\x1f" . $existingTarget->getPoLineRefNorm();
                    $targetEventType = $existingTarget->getEventType();
                    $targetQtyCanon = $existingTarget->getQtyCanonical();
                    $priorReversed = $ledger->getReversedQtyForReceipt($existingTarget->getId());
                } elseif (isset($stagedByKey[$targetKey])) {
                    $targetPoLineKey = $stagedByKey[$targetKey]['po_line_key'];
                    $targetEventType = $stagedByKey[$targetKey]['event_type'];
                    $targetQtyCanon = $stagedByKey[$targetKey]['qty_canonical'];
                }

                if ($targetEventType !== ReceiptEvent::EVENT_RECEIPT || $targetPoLineKey !== $poLineKey || $targetQtyCanon === null) {
                    throw new InvalidInputException('MISSING_REVERSAL_TARGET', 'Reversal target receipt not found on PO line', (int) $rowNo);
                }

                $batchReversed = isset($reversedQtyByTargetKey[$targetKey]) ? $reversedQtyByTargetKey[$targetKey] : Rational::zero();
                $cumRev = $priorReversed->add($batchReversed)->add($qtyCanon->abs());
                if ($cumRev->compare($targetQtyCanon) > 0) {
                    throw new InvalidInputException('INVALID_RECEIPT_SIGN', 'Cumulative reversals exceed target receipt qty', (int) $rowNo);
                }
                $reversedQtyByTargetKey[$targetKey] = $batchReversed->add($qtyCanon->abs());
            }

            $rcptKey = $supNorm . "\x1f" . $rcptRefNorm . "\x1f" . $rcptLineNorm;
            if (isset($fileKeys[$rcptKey])) {
                throw new InvalidInputException('DUPLICATE_RECEIPT_MISMATCH', 'Duplicate receipt line in CSV', (int) $rowNo);
            }
            $fileKeys[$rcptKey] = true;

            $eventHash = self::computeRowHash([
                $supNorm,
                $rcptRefNorm,
                $rcptLineNorm,
                $poNorm,
                $poLineNorm,
                $rcptDate,
                $eventType,
                $revRefNorm,
                $revLineNorm,
                $uomNorm,
                $packFactor->formatFixed(6),
                $qtyUom->formatFixed(6),
            ]);

            $existingReceipt = $ledger->findReceiptByNaturalKey($supNorm, $rcptRefNorm, $rcptLineNorm);
            if ($existingReceipt !== null) {
                if ($existingReceipt->getEventHashHex() === $eventHash) {
                    $results[] = ['row_no' => $rowNo, 'action' => 'IDEMPOTENT_SKIP'];
                    continue;
                }
                throw new InvalidInputException('DUPLICATE_RECEIPT_MISMATCH', 'Immutable receipt key collision', (int) $rowNo);
            }

            $stagedByKey[$rcptKey] = [
                'event_type' => $eventType,
                'po_line_key' => $poLineKey,
                'qty_canonical' => $qtyCanon,
            ];
            $staged[] = [
                'supNorm' => $supNorm,
                'rcptRef' => trim($r['receipt_ref']),
                'rcptRefNorm' => $rcptRefNorm,
                'rcptLineRef' => trim($r['receipt_line_ref']),
                'rcptLineNorm' => $rcptLineNorm,
                'poNorm' => $poNorm,
                'poLineNorm' => $poLineNorm,
                'rcptDate' => $rcptDate,
                'eventType' => $eventType,
                'revRefNorm' => $revRefNorm,
                'revLineNorm' => $revLineNorm,
                'uomNorm' => $uomNorm,
                'packFactor' => $packFactor,
                'qtyUom' => $qtyUom,
                'eventHash' => $eventHash,
                'rowNo' => $rowNo,
            ];
            $results[] = ['row_no' => $rowNo, 'action' => 'NEW'];
        }

        if (!$dryRun) {
            foreach ($staged as $rec) {
                $ledger->appendReceipt(
                    $rec['supNorm'],
                    $rec['rcptRef'],
                    $rec['rcptRefNorm'],
                    $rec['rcptLineRef'],
                    $rec['rcptLineNorm'],
                    $rec['poNorm'],
                    $rec['poLineNorm'],
                    $rec['rcptDate'],
                    $rec['eventType'],
                    $rec['revRefNorm'],
                    $rec['revLineNorm'],
                    $rec['uomNorm'],
                    $rec['packFactor'],
                    $rec['qtyUom'],
                    $rec['eventHash'],
                    $rec['rowNo']
                );
            }
        }

        return [
            'status' => $dryRun ? 'DRY_RUN' : 'COMMITTED',
            'rows' => $results,
        ];
    }

    public function ingestInvoicesBytes(
        string $headerBytes,
        string $lineBytes,
        InMemoryLedger $ledger,
        bool $dryRun = false
    ): array {
        $hRows = $this->reader->parseBytes($headerBytes, CsvContract::INVOICE_HEADERS_HEADERS);
        $lRows = $this->reader->parseBytes($lineBytes, CsvContract::INVOICE_LINES_HEADERS);

        /** @var array<string, array<string, mixed>> $headersByKey */
        $headersByKey = [];
        foreach ($hRows as $entry) {
            $rowNo = $entry['row_no'];
            $r = $entry['fields'];
            $supNorm = ReferenceNormalizer::normalize($r['supplier_code'], $rowNo, 'supplier_code');
            $invNorm = ReferenceNormalizer::normalize($r['invoice_ref'], $rowNo, 'invoice_ref');
            $key = $supNorm . "\x1f" . $invNorm;
            if (isset($headersByKey[$key])) {
                throw new InvalidInputException('DUPLICATE_INVOICE_REF_CONFLICT', 'Duplicate invoice header in batch', (int) $rowNo);
            }
            $invDate = DateValidator::validateIsoDate($r['invoice_date'], $rowNo, 'invoice_date');
            [$currency, $scale] = CurrencyRegistry::validateAndScale($r['currency'], $rowNo);
            $headersByKey[$key] = [
                'supplier_code_norm' => $supNorm,
                'invoice_ref' => trim($r['invoice_ref']),
                'invoice_ref_norm' => $invNorm,
                'invoice_date' => $invDate,
                'currency' => $currency,
                'scale' => $scale,
                'subtotal_minor' => CurrencyRegistry::parseMinorAmount($r['subtotal_amount'], $scale, $rowNo, 'subtotal_amount'),
                'tax_minor' => CurrencyRegistry::parseMinorAmount($r['tax_amount'], $scale, $rowNo, 'tax_amount'),
                'shipping_minor' => CurrencyRegistry::parseMinorAmount($r['shipping_amount'], $scale, $rowNo, 'shipping_amount'),
                'total_minor' => CurrencyRegistry::parseMinorAmount($r['total_amount'], $scale, $rowNo, 'total_amount'),
                'lines' => [],
                'source_row_no' => $rowNo,
            ];
        }

        /** @var array<string, bool> $seenInvLineKeys */
        $seenInvLineKeys = [];
        foreach ($lRows as $entry) {
            $rowNo = $entry['row_no'];
            $r = $entry['fields'];
            $supNorm = ReferenceNormalizer::normalize($r['supplier_code'], $rowNo, 'supplier_code');
            $invNorm = ReferenceNormalizer::normalize($r['invoice_ref'], $rowNo, 'invoice_ref');
            $key = $supNorm . "\x1f" . $invNorm;
            if (!isset($headersByKey[$key])) {
                throw new InvalidInputException('ORPHAN_INVOICE_LINE', 'Invoice line has no matching header in batch', (int) $rowNo);
            }
            $scale = $headersByKey[$key]['scale'];
            $invLineNorm = ReferenceNormalizer::normalize($r['invoice_line_ref'], $rowNo, 'invoice_line_ref');
            $ilKey = $key . "\x1f" . $invLineNorm;
            if (isset($seenInvLineKeys[$ilKey])) {
                throw new InvalidInputException('INVALID_INPUT', 'Duplicate invoice_line_ref in invoice', (int) $rowNo, 'invoice_line_ref');
            }
            $seenInvLineKeys[$ilKey] = true;

            $poNorm = ReferenceNormalizer::normalize($r['po_ref'], $rowNo, 'po_ref');
            $poLineNorm = ReferenceNormalizer::normalize($r['po_line_ref'], $rowNo, 'po_line_ref');
            $skuNorm = ReferenceNormalizer::normalize($r['sku'], $rowNo, 'sku', true, 100);
            $uomNorm = ReferenceNormalizer::normalize($r['uom'], $rowNo, 'uom', false, 16);

            $packFactor = Rational::fromDecimalString($r['pack_factor'], $rowNo, 'pack_factor');
            if (!$packFactor->isPositive()) {
                throw new InvalidInputException('INVALID_PACK_FACTOR', 'pack_factor must be > 0', (int) $rowNo, 'pack_factor');
            }
            $qtyUom = Rational::fromDecimalString($r['qty'], $rowNo, 'qty');
            if (!$qtyUom->isPositive()) {
                throw new InvalidInputException('NON_POSITIVE_QTY', 'Invoice qty must be > 0', (int) $rowNo, 'qty');
            }
            $unitPriceUom = Rational::fromDecimalString($r['unit_price'], $rowNo, 'unit_price');
            if ($unitPriceUom->isNegative()) {
                throw new InvalidInputException('NEGATIVE_AMOUNT', 'Invoice unit_price must be >= 0', (int) $rowNo, 'unit_price');
            }
            $billedMinor = CurrencyRegistry::parseMinorAmount($r['line_amount'], $scale, $rowNo, 'line_amount');

            $rowHash = self::computeRowHash([
                $supNorm,
                $invNorm,
                $invLineNorm,
                $poNorm,
                $poLineNorm,
                $skuNorm,
                $uomNorm,
                $packFactor->formatFixed(6),
                $qtyUom->formatFixed(6),
                $unitPriceUom->formatFixed(6),
                $billedMinor->toString(),
            ]);

            $headersByKey[$key]['lines'][] = new InvoiceLine(
                trim($r['invoice_line_ref']),
                $invLineNorm,
                $poNorm,
                $poLineNorm,
                $skuNorm,
                $uomNorm,
                $packFactor,
                $qtyUom,
                $unitPriceUom,
                $billedMinor,
                $rowHash,
                $rowNo
            );
        }

        $importResults = [];
        /** @var Invoice[] $toInsert */
        $toInsert = [];
        /** @var array<string, string> $batchFpSeen */
        $batchFpSeen = [];

        foreach ($headersByKey as $hdr) {
            if ($hdr['lines'] === []) {
                $hdrRowNo = (int) $hdr['source_row_no'];
                throw new InvalidInputException(
                    'INVOICE_WITHOUT_LINES',
                    sprintf('Invoice %s has 0 lines', esc_html((string) $hdr['invoice_ref'])),
                    (int) $hdrRowNo
                );
            }

            $supNorm = $hdr['supplier_code_norm'];
            $fp = InvoiceFingerprint::computeHex(
                $supNorm,
                $hdr['invoice_date'],
                $hdr['currency'],
                $hdr['scale'],
                $hdr['subtotal_minor'],
                $hdr['tax_minor'],
                $hdr['shipping_minor'],
                $hdr['total_minor'],
                $hdr['lines']
            );

            $existing = $ledger->findInvoiceByNaturalKey($supNorm, $hdr['invoice_ref_norm']);
            if ($existing !== null) {
                if ($existing->getBusinessFingerprintHex() === $fp) {
                    $importResults[] = [
                        'invoice_ref_norm' => $hdr['invoice_ref_norm'],
                        'action' => 'IDEMPOTENT_SKIP',
                        'code' => 'DUPLICATE_INVOICE_EXACT',
                        'business_fingerprint' => $fp,
                    ];
                    continue;
                }
                $hdrRowNo = (int) $hdr['source_row_no'];
                throw new InvalidInputException(
                    'DUPLICATE_INVOICE_REF_CONFLICT',
                    sprintf('Invoice ref %s already exists with different payload', esc_html((string) $hdr['invoice_ref_norm'])),
                    (int) $hdrRowNo,
                    'invoice_ref'
                );
            }

            $warnings = [];
            if (
                $ledger->hasInvoiceWithFingerprint($supNorm, $fp)
                || (isset($batchFpSeen[$supNorm]) && $batchFpSeen[$supNorm] === $fp)
            ) {
                $warnings[] = 'DUPLICATE_BUSINESS_FINGERPRINT';
            }
            $batchFpSeen[$supNorm] = $fp;

            $importResults[] = [
                'invoice_ref_norm' => $hdr['invoice_ref_norm'],
                'action' => $warnings !== [] ? 'WARNING' : 'NEW',
                'warnings' => $warnings,
                'business_fingerprint' => $fp,
            ];

            $toInsert[] = new Invoice(
                0,
                $supNorm,
                $hdr['invoice_ref'],
                $hdr['invoice_ref_norm'],
                $hdr['invoice_date'],
                $hdr['currency'],
                $hdr['scale'],
                $hdr['subtotal_minor'],
                $hdr['tax_minor'],
                $hdr['shipping_minor'],
                $hdr['total_minor'],
                $fp,
                Invoice::STATUS_PENDING,
                $hdr['lines'],
                $hdr['source_row_no']
            );
        }

        if (!$dryRun) {
            foreach ($toInsert as $draft) {
                $ledger->putInvoice($draft);
            }
        }

        return [
            'status' => $dryRun ? 'DRY_RUN' : 'COMMITTED',
            'invoices' => $importResults,
        ];
    }

    /**
     * @param string[] $fields
     */
    private static function computeRowHash(array $fields): string
    {
        return hash('sha256', implode("\x1f", $fields));
    }
}
