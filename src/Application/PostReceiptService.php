<?php

declare(strict_types=1);

namespace SupplierMatch\Application;

if (!defined('ABSPATH')) {
    exit;
}

use SupplierMatch\Domain\DateValidator;
use SupplierMatch\Domain\Exception\InvalidInputException;
use SupplierMatch\Domain\Math\Rational;
use SupplierMatch\Domain\Model\ReceiptEvent;
use SupplierMatch\Domain\ReferenceNormalizer;
use SupplierMatch\Infrastructure\Csv\CsvContract;
use SupplierMatch\Infrastructure\Csv\StrictCsvReader;
use SupplierMatch\Infrastructure\Database\DbTransaction;
use SupplierMatch\Infrastructure\Database\PurchaseOrderRepository;
use SupplierMatch\Infrastructure\Database\ReceiptRepository;
use SupplierMatch\Infrastructure\Database\SupplierRepository;

/**
 * Validates and appends immutable Goods Receipt / Return / Reversal events.
 */
final class PostReceiptService
{
    /** @var StrictCsvReader */
    private $reader;

    /** @var DbTransaction */
    private $tx;

    /** @var SupplierRepository */
    private $suppliers;

    /** @var PurchaseOrderRepository */
    private $pos;

    /** @var ReceiptRepository */
    private $receipts;

    public function __construct(
        StrictCsvReader $reader,
        DbTransaction $tx,
        SupplierRepository $suppliers,
        PurchaseOrderRepository $pos,
        ReceiptRepository $receipts
    ) {
        $this->reader = $reader;
        $this->tx = $tx;
        $this->suppliers = $suppliers;
        $this->pos = $pos;
        $this->receipts = $receipts;
    }

    /**
     * Post a single manual ledger event by wrapping it in the exact CSV validation contract.
     *
     * @param array<string, string> $input
     * @return array<string, mixed>
     */
    public function postSingleEvent(array $input): array
    {
        $fields = [
            'schema_version' => CsvContract::SCHEMA_VERSION,
            'supplier_code' => isset($input['supplier_code']) ? (string) $input['supplier_code'] : '',
            'receipt_ref' => isset($input['receipt_ref']) ? (string) $input['receipt_ref'] : '',
            'receipt_line_ref' => isset($input['receipt_line_ref']) ? (string) $input['receipt_line_ref'] : '',
            'po_ref' => isset($input['po_ref']) ? (string) $input['po_ref'] : '',
            'po_line_ref' => isset($input['po_line_ref']) ? (string) $input['po_line_ref'] : '',
            'receipt_date' => isset($input['receipt_date']) ? (string) $input['receipt_date'] : '',
            'event_type' => isset($input['event_type']) ? (string) $input['event_type'] : '',
            'reverses_receipt_ref' => isset($input['reverses_receipt_ref']) ? (string) $input['reverses_receipt_ref'] : '',
            'reverses_receipt_line_ref' => isset($input['reverses_receipt_line_ref']) ? (string) $input['reverses_receipt_line_ref'] : '',
            'uom' => isset($input['uom']) ? (string) $input['uom'] : '',
            'pack_factor' => isset($input['pack_factor']) ? (string) $input['pack_factor'] : '',
            'qty' => isset($input['qty']) ? (string) $input['qty'] : '',
        ];

        $line = [];
        foreach (CsvContract::RECEIPT_EVENTS_HEADERS as $col) {
            $val = $fields[$col];
            if (strpbrk($val, ",\"\r\n") !== false) {
                $val = '"' . str_replace('"', '""', $val) . '"';
            }
            $line[] = $val;
        }
        $csv = implode(',', CsvContract::RECEIPT_EVENTS_HEADERS) . "\r\n" . implode(',', $line) . "\r\n";

        return $this->importCsv($csv, 'manual-ui-entry', false);
    }

    /**
     * @return array<string, mixed>
     */
    public function importCsv(string $csvBytes, string $sourceFile, bool $dryRun = false): array
    {
        $rows = $this->reader->parseBytes($csvBytes, CsvContract::RECEIPT_EVENTS_HEADERS);
        $cleanFile = substr(basename(str_replace('\\', '/', $sourceFile)), 0, 191);
        $utcNow = gmdate('Y-m-d H:i:s');

        $staged = [];
        $fileKeys = [];
        $stagedByKey = [];
        $reversedQtyByTargetKey = [];
        $touchedSupplierIds = [];
        $touchedPoIds = [];
        $touchedPoLineIds = [];

        foreach ($rows as $entry) {
            $rowNo = $entry['row_no'];
            $r = $entry['fields'];

            $supNorm = ReferenceNormalizer::normalize($r['supplier_code'], $rowNo, 'supplier_code');
            $supRow = $this->suppliers->findByCodeNorm($supNorm);
            if ($supRow === null) {
                throw new InvalidInputException('UNKNOWN_SUPPLIER', 'Unknown supplier ' . esc_html((string) $supNorm), (int) $rowNo, 'supplier_code');
            }
            $supId = (int) $supRow['id'];
            $touchedSupplierIds[] = $supId;

            $rcptRefNorm = ReferenceNormalizer::normalize($r['receipt_ref'], $rowNo, 'receipt_ref');
            $rcptLineNorm = ReferenceNormalizer::normalize($r['receipt_line_ref'], $rowNo, 'receipt_line_ref');
            $poNorm = ReferenceNormalizer::normalize($r['po_ref'], $rowNo, 'po_ref');
            $poLineNorm = ReferenceNormalizer::normalize($r['po_line_ref'], $rowNo, 'po_line_ref');

            $poLineRow = $this->pos->findPoLineRow($supId, $poNorm, $poLineNorm);
            if ($poLineRow === null) {
                throw new InvalidInputException('UNKNOWN_PO_LINE_FOR_RECEIPT', 'PO line does not exist', (int) $rowNo, 'po_line_ref');
            }
            $poId = (int) $poLineRow['po_id'];
            $poLineId = (int) $poLineRow['id'];
            $touchedPoIds[] = $poId;
            $touchedPoLineIds[] = $poLineId;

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
            $poCanonUom = (string) $poLineRow['canonical_uom'];
            $poOrdUom = (string) $poLineRow['ordered_uom'];
            $poPackFactor = Rational::fromDecimalString((string) $poLineRow['pack_factor']);
            if ($uomNorm === $poCanonUom && !$packFactor->equals(Rational::one())) {
                throw new InvalidInputException('INVALID_PACK_FACTOR', 'Canonical UOM requires pack_factor=1', (int) $rowNo, 'pack_factor');
            }
            if ($uomNorm === $poOrdUom && !$packFactor->equals($poPackFactor)) {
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

            $revKey = null;
            if ($revRefNorm !== '') {
                $revKey = $supId . "\x1f" . $revRefNorm . "\x1f" . $revLineNorm;
                $existingTarget = $this->receipts->findByNaturalKey($supId, $revRefNorm, $revLineNorm);
                $targetPoLineId = null;
                $targetEventType = null;
                $targetQtyCanon = null;
                $priorReversed = Rational::zero();

                if ($existingTarget !== null) {
                    $targetPoLineId = (int) $existingTarget['po_line_id'];
                    $targetEventType = (string) $existingTarget['event_type'];
                    $targetQtyCanon = Rational::fromDecimalString((string) $existingTarget['qty_canonical']);
                    $priorReversed = $this->receipts->getReversedQtyForReceipt((int) $existingTarget['id']);
                } elseif (isset($stagedByKey[$revKey])) {
                    $targetPoLineId = $stagedByKey[$revKey]['po_line_id'];
                    $targetEventType = $stagedByKey[$revKey]['event_type'];
                    $targetQtyCanon = $stagedByKey[$revKey]['qty_canonical'];
                }

                if ($targetEventType !== ReceiptEvent::EVENT_RECEIPT || $targetPoLineId !== $poLineId || $targetQtyCanon === null) {
                    throw new InvalidInputException('MISSING_REVERSAL_TARGET', 'Reversal target receipt not found on PO line', (int) $rowNo);
                }

                $batchRev = isset($reversedQtyByTargetKey[$revKey]) ? $reversedQtyByTargetKey[$revKey] : Rational::zero();
                $cumRev = $priorReversed->add($batchRev)->add($qtyCanon->abs());
                if ($cumRev->compare($targetQtyCanon) > 0) {
                    throw new InvalidInputException('INVALID_RECEIPT_SIGN', 'Cumulative reversals exceed target receipt qty', (int) $rowNo);
                }
                $reversedQtyByTargetKey[$revKey] = $batchRev->add($qtyCanon->abs());
            }

            $rcptKey = $supId . "\x1f" . $rcptRefNorm . "\x1f" . $rcptLineNorm;
            if (isset($fileKeys[$rcptKey])) {
                throw new InvalidInputException('DUPLICATE_RECEIPT_MISMATCH', 'Duplicate receipt line in CSV', (int) $rowNo);
            }
            $fileKeys[$rcptKey] = true;

            $eventHashHex = hash('sha256', implode("\x1f", [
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
            ]));

            $action = 'NEW';
            $existingRcpt = $this->receipts->findByNaturalKey($supId, $rcptRefNorm, $rcptLineNorm);
            if ($existingRcpt !== null) {
                if ($existingRcpt['event_hash_hex'] === $eventHashHex) {
                    $action = 'IDEMPOTENT_SKIP';
                } else {
                    throw new InvalidInputException('DUPLICATE_RECEIPT_MISMATCH', 'Immutable receipt key collision', (int) $rowNo);
                }
            }

            $stagedByKey[$rcptKey] = [
                'event_type' => $eventType,
                'po_line_id' => $poLineId,
                'qty_canonical' => $qtyCanon,
            ];

            $staged[] = [
                'action' => $action,
                'supplier_id' => $supId,
                'po_id' => $poId,
                'po_line_id' => $poLineId,
                'receipt_ref' => trim($r['receipt_ref']),
                'receipt_ref_norm' => $rcptRefNorm,
                'receipt_line_ref' => trim($r['receipt_line_ref']),
                'receipt_line_ref_norm' => $rcptLineNorm,
                'receipt_date' => $rcptDate,
                'event_type' => $eventType,
                'rev_ref_norm' => $revRefNorm,
                'rev_line_norm' => $revLineNorm,
                'uom_norm' => $uomNorm,
                'pack_factor' => $packFactor,
                'qty_uom' => $qtyUom,
                'event_hash_hex' => $eventHashHex,
                'row_no' => $rowNo,
            ];
        }

        $newCount = 0;
        $skipCount = 0;
        foreach ($staged as $rec) {
            if ($rec['action'] === 'NEW') {
                $newCount++;
            } else {
                $skipCount++;
            }
        }

        if ($dryRun) {
            return [
                'status' => 'DRY_RUN',
                'total_rows' => count($staged),
                'new_count' => $newCount,
                'skip_count' => $skipCount,
            ];
        }

        return $this->tx->run(function () use (
            $staged,
            $touchedSupplierIds,
            $touchedPoIds,
            $touchedPoLineIds,
            $cleanFile,
            $utcNow
        ): array {
            $this->suppliers->lockByIdsAsc($touchedSupplierIds);
            $this->pos->lockPosByIdsAsc($touchedPoIds);
            $this->pos->lockPoLinesByIdsAsc($touchedPoLineIds);

            $actualNew = 0;
            $actualSkip = 0;
            foreach ($staged as $rec) {
                $recRowNo = (int) $rec['row_no'];
                $existing = $this->receipts->findByNaturalKey(
                    $rec['supplier_id'],
                    $rec['receipt_ref_norm'],
                    $rec['receipt_line_ref_norm']
                );
                if ($existing !== null) {
                    if ($existing['event_hash_hex'] === $rec['event_hash_hex']) {
                        $actualSkip++;
                        continue;
                    }
                    throw new InvalidInputException('DUPLICATE_RECEIPT_MISMATCH', 'Immutable receipt key collision', (int) $recRowNo);
                }

                $reversesId = null;
                if ($rec['rev_ref_norm'] !== '') {
                    $target = $this->receipts->findByNaturalKey(
                        $rec['supplier_id'],
                        $rec['rev_ref_norm'],
                        $rec['rev_line_norm']
                    );
                    if ($target === null) {
                        throw new InvalidInputException('MISSING_REVERSAL_TARGET', 'Reversal target missing inside transaction', (int) $recRowNo);
                    }
                    $reversesId = (int) $target['id'];
                }

                $this->receipts->appendEvent(
                    $rec['supplier_id'],
                    $rec['po_id'],
                    $rec['po_line_id'],
                    $rec['receipt_ref'],
                    $rec['receipt_ref_norm'],
                    $rec['receipt_line_ref'],
                    $rec['receipt_line_ref_norm'],
                    $rec['receipt_date'],
                    $rec['event_type'],
                    $reversesId,
                    $rec['uom_norm'],
                    $rec['pack_factor'],
                    $rec['qty_uom'],
                    $rec['event_hash_hex'],
                    $cleanFile,
                    $rec['row_no'],
                    $utcNow
                );
                $actualNew++;
            }

            return [
                'status' => 'COMMITTED',
                'total_rows' => count($staged),
                'new_count' => $actualNew,
                'skip_count' => $actualSkip,
            ];
        });
    }
}
