<?php

declare(strict_types=1);

namespace SupplierMatch\Application;

if (!defined('ABSPATH')) {
    exit;
}

use RuntimeException;
use SupplierMatch\Domain\CurrencyRegistry;
use SupplierMatch\Domain\DateValidator;
use SupplierMatch\Domain\Exception\InvalidInputException;
use SupplierMatch\Domain\InvoiceFingerprint;
use SupplierMatch\Domain\Math\Rational;
use SupplierMatch\Domain\Model\Invoice;
use SupplierMatch\Domain\Model\InvoiceLine;
use SupplierMatch\Domain\ReferenceNormalizer;
use SupplierMatch\Infrastructure\Csv\CsvContract;
use SupplierMatch\Infrastructure\Csv\StrictCsvReader;
use SupplierMatch\Infrastructure\Database\DbTransaction;
use SupplierMatch\Infrastructure\Database\InvoiceRepository;
use SupplierMatch\Infrastructure\Database\PurchaseOrderRepository;
use SupplierMatch\Infrastructure\Database\SupplierRepository;

/**
 * Paired invoice_headers.csv + invoice_lines.csv validator with mandatory
 * dry-run preview token before atomic database commit.
 */
final class ImportInvoicePreviewService
{
    private const PREVIEW_TTL_SECONDS = 900;

    /** @var StrictCsvReader */
    private $reader;

    /** @var DbTransaction */
    private $tx;

    /** @var SupplierRepository */
    private $suppliers;

    /** @var PurchaseOrderRepository */
    private $pos;

    /** @var InvoiceRepository */
    private $invoices;

    public function __construct(
        StrictCsvReader $reader,
        DbTransaction $tx,
        SupplierRepository $suppliers,
        PurchaseOrderRepository $pos,
        InvoiceRepository $invoices
    ) {
        $this->reader = $reader;
        $this->tx = $tx;
        $this->suppliers = $suppliers;
        $this->pos = $pos;
        $this->invoices = $invoices;
    }

    /**
     * Validate paired CSVs and create a short-lived user-scoped dry-run preview.
     *
     * @return array<string, mixed>
     */
    public function preview(
        string $headerBytes,
        string $lineBytes,
        string $headerFile,
        string $lineFile,
        int $userId
    ): array {
        $parsed = $this->parseAndInspect($headerBytes, $lineBytes);
        $canCommit = $parsed['conflict_count'] === 0 && ($parsed['new_count'] > 0 || $parsed['warning_count'] > 0);
        $token = bin2hex(random_bytes(16));

        if ($canCommit && function_exists('set_transient')) {
            set_transient(
                self::transientKey($userId, $token),
                [
                    'header_bytes' => $headerBytes,
                    'line_bytes' => $lineBytes,
                    'header_file' => substr(basename(str_replace('\\', '/', $headerFile)), 0, 191),
                    'line_file' => substr(basename(str_replace('\\', '/', $lineFile)), 0, 191),
                    'batch_sha256' => hash('sha256', $headerBytes . "\x00" . $lineBytes),
                ],
                self::PREVIEW_TTL_SECONDS
            );
        }

        return [
            'status' => 'DRY_RUN',
            'can_commit' => $canCommit,
            'preview_token' => $token,
            'new_count' => $parsed['new_count'],
            'warning_count' => $parsed['warning_count'],
            'skip_count' => $parsed['skip_count'],
            'conflict_count' => $parsed['conflict_count'],
            'items' => $parsed['items'],
        ];
    }

    /**
     * Commit a previously previewed paired invoice batch atomically.
     *
     * @return array<string, mixed>
     */
    public function commitFromToken(string $token, int $userId): array
    {
        if (!preg_match('/^[0-9a-f]{32}$/', $token)) {
            throw new InvalidInputException('INVALID_INPUT', 'Invalid preview token');
        }
        $key = self::transientKey($userId, $token);
        $payload = get_transient($key);

        if (!is_array($payload) || !isset($payload['header_bytes'], $payload['line_bytes'])) {
            throw new InvalidInputException('INVALID_INPUT', 'Invoice preview expired or already consumed. Please re-upload.');
        }

        $result = $this->commitBytes(
            (string) $payload['header_bytes'],
            (string) $payload['line_bytes'],
            (string) $payload['header_file'],
            (string) $payload['line_file']
        );
        delete_transient($key);

        return $result;
    }

    /**
     * Commit validated invoice CSV bytes atomically (also usable directly in internal workflows/tests).
     *
     * @return array<string, mixed>
     */
    public function commitBytes(
        string $headerBytes,
        string $lineBytes,
        string $headerFile,
        string $lineFile
    ): array {
        $parsed = $this->parseAndInspect($headerBytes, $lineBytes);
        if ($parsed['conflict_count'] > 0) {
            throw new InvalidInputException(
                'DUPLICATE_INVOICE_REF_CONFLICT',
                'Batch contains duplicate invoice reference conflicts and cannot be committed'
            );
        }

        $cleanHeaderFile = substr(basename(str_replace('\\', '/', $headerFile)), 0, 191);
        $cleanLineFile = substr(basename(str_replace('\\', '/', $lineFile)), 0, 191);
        $utcNow = gmdate('Y-m-d H:i:s');

        return $this->tx->run(function () use ($parsed, $cleanHeaderFile, $cleanLineFile, $utcNow): array {
            $supplierIdsByNorm = [];
            $existingSupplierIds = [];
            foreach ($parsed['suppliers_in_batch'] as $supNorm => $supRaw) {
                $existing = $this->suppliers->findByCodeNorm($supNorm);
                if ($existing !== null) {
                    $id = (int) $existing['id'];
                    $supplierIdsByNorm[$supNorm] = $id;
                    $existingSupplierIds[] = $id;
                }
            }
            $this->suppliers->lockByIdsAsc($existingSupplierIds);

            foreach ($parsed['suppliers_in_batch'] as $supNorm => $meta) {
                if (!isset($supplierIdsByNorm[$supNorm])) {
                    $supplierIdsByNorm[$supNorm] = $this->suppliers->findOrCreate(
                        $meta['raw'],
                        $supNorm,
                        $meta['raw'],
                        $meta['currency'],
                        $utcNow
                    );
                }
            }

            $insertedIds = [];
            $skippedCount = 0;

            foreach ($parsed['draft_invoices'] as $draftEntry) {
                /** @var Invoice $invoice */
                $invoice = $draftEntry['invoice'];
                $supId = $supplierIdsByNorm[$invoice->getSupplierCodeNorm()];
                $existing = $this->invoices->findByNaturalKey($supId, $invoice->getInvoiceRefNorm());
                if ($existing !== null) {
                    if ($existing['business_fingerprint_hex'] === $invoice->getBusinessFingerprintHex()) {
                        $skippedCount++;
                        continue;
                    }
                    $invoiceRowNo = $invoice->getSourceRowNo();
                    throw new InvalidInputException(
                        'DUPLICATE_INVOICE_REF_CONFLICT',
                        sprintf('Invoice ref %s already exists with different payload', esc_html((string) $invoice->getInvoiceRefNorm())),
                        (int) $invoiceRowNo,
                        'invoice_ref'
                    );
                }

                $resolvedPoLineIds = [];
                foreach ($invoice->getLines() as $line) {
                    $poLineRow = $this->pos->findPoLineRow(
                        $supId,
                        $line->getPoRefNorm(),
                        $line->getPoLineRefNorm()
                    );
                    $resolvedPoLineIds[$line->getInvoiceLineRefNorm()] = $poLineRow !== null ? (int) $poLineRow['id'] : null;
                }

                $invoiceId = $this->invoices->insertInvoiceWithLines(
                    $supId,
                    $invoice,
                    $draftEntry['raw_skus'],
                    $resolvedPoLineIds,
                    $cleanHeaderFile,
                    $cleanLineFile,
                    $utcNow
                );
                $insertedIds[] = $invoiceId;
            }

            return [
                'status' => 'COMMITTED',
                'inserted_ids' => $insertedIds,
                'inserted_count' => count($insertedIds),
                'skipped_count' => $skippedCount,
            ];
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function parseAndInspect(string $headerBytes, string $lineBytes): array
    {
        $hRows = $this->reader->parseBytes($headerBytes, CsvContract::INVOICE_HEADERS_HEADERS);
        $lRows = $this->reader->parseBytes($lineBytes, CsvContract::INVOICE_LINES_HEADERS);

        $headersByKey = [];
        $suppliersInBatch = [];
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

            if (!isset($suppliersInBatch[$supNorm])) {
                $suppliersInBatch[$supNorm] = [
                    'raw' => trim($r['supplier_code']),
                    'currency' => $currency,
                ];
            }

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
                'raw_skus' => [],
                'source_row_no' => $rowNo,
            ];
        }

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

            $rowHash = hash('sha256', implode("\x1f", [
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
            ]));

            $headersByKey[$key]['raw_skus'][$invLineNorm] = substr(trim($r['sku']), 0, 100);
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

        $items = [];
        $draftInvoices = [];
        $newCount = 0;
        $warningCount = 0;
        $skipCount = 0;
        $conflictCount = 0;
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

            $supRow = $this->suppliers->findByCodeNorm($supNorm);
            $supId = $supRow !== null ? (int) $supRow['id'] : 0;
            $existingInv = $supId > 0 ? $this->invoices->findByNaturalKey($supId, $hdr['invoice_ref_norm']) : null;

            if ($existingInv !== null) {
                if ($existingInv['business_fingerprint_hex'] === $fp) {
                    $skipCount++;
                    $items[] = [
                        'supplier_code' => $supNorm,
                        'invoice_ref' => $hdr['invoice_ref_norm'],
                        'invoice_date' => $hdr['invoice_date'],
                        'currency' => $hdr['currency'],
                        'total_amount' => Rational::formatMinorInteger($hdr['total_minor'], $hdr['scale']),
                        'line_count' => count($hdr['lines']),
                        'action' => 'IDEMPOTENT_SKIP',
                        'notices' => ['DUPLICATE_INVOICE_EXACT'],
                    ];
                    continue;
                }
                $conflictCount++;
                $items[] = [
                    'supplier_code' => $supNorm,
                    'invoice_ref' => $hdr['invoice_ref_norm'],
                    'invoice_date' => $hdr['invoice_date'],
                    'currency' => $hdr['currency'],
                    'total_amount' => Rational::formatMinorInteger($hdr['total_minor'], $hdr['scale']),
                    'line_count' => count($hdr['lines']),
                    'action' => 'CONFLICT',
                    'notices' => ['DUPLICATE_INVOICE_REF_CONFLICT'],
                ];
                continue;
            }

            $notices = [];
            if (
                ($supId > 0 && $this->invoices->hasAnyWithFingerprint($supId, $fp))
                || (isset($batchFpSeen[$supNorm]) && $batchFpSeen[$supNorm] === $fp)
            ) {
                $notices[] = 'DUPLICATE_BUSINESS_FINGERPRINT';
            }
            $batchFpSeen[$supNorm] = $fp;

            foreach ($hdr['lines'] as $line) {
                $poLine = $supId > 0
                    ? $this->pos->findPoLineRow($supId, $line->getPoRefNorm(), $line->getPoLineRefNorm())
                    : null;
                if ($poLine === null) {
                    $notices[] = 'PO_LINE_NOT_FOUND:' . $line->getPoRefNorm() . '/' . $line->getPoLineRefNorm();
                }
            }

            if ($notices !== []) {
                $warningCount++;
                $action = 'WARNING';
            } else {
                $newCount++;
                $action = 'NEW';
            }

            $items[] = [
                'supplier_code' => $supNorm,
                'invoice_ref' => $hdr['invoice_ref_norm'],
                'invoice_date' => $hdr['invoice_date'],
                'currency' => $hdr['currency'],
                'total_amount' => Rational::formatMinorInteger($hdr['total_minor'], $hdr['scale']),
                'line_count' => count($hdr['lines']),
                'action' => $action,
                'notices' => array_values(array_unique($notices)),
            ];

            $draftInvoices[] = [
                'raw_skus' => $hdr['raw_skus'],
                'invoice' => new Invoice(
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
                ),
            ];
        }

        return [
            'new_count' => $newCount,
            'warning_count' => $warningCount,
            'skip_count' => $skipCount,
            'conflict_count' => $conflictCount,
            'items' => $items,
            'draft_invoices' => $draftInvoices,
            'suppliers_in_batch' => $suppliersInBatch,
        ];
    }

    private static function transientKey(int $userId, string $token): string
    {
        return 'smatch_inv_prev_' . $userId . '_' . $token;
    }
}
