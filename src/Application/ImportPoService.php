<?php

declare(strict_types=1);

namespace SupplierMatch\Application;

if (!defined('ABSPATH')) {
    exit;
}

use SupplierMatch\Domain\CurrencyRegistry;
use SupplierMatch\Domain\DateValidator;
use SupplierMatch\Domain\Exception\InvalidInputException;
use SupplierMatch\Domain\Math\Rational;
use SupplierMatch\Domain\Model\PoLine;
use SupplierMatch\Domain\ReferenceNormalizer;
use SupplierMatch\Infrastructure\Csv\CsvContract;
use SupplierMatch\Infrastructure\Csv\StrictCsvReader;
use SupplierMatch\Infrastructure\Database\DbTransaction;
use SupplierMatch\Infrastructure\Database\PurchaseOrderRepository;
use SupplierMatch\Infrastructure\Database\SupplierRepository;

/**
 * Validates and imports po_lines.csv with dry-run preview and atomic commit.
 */
final class ImportPoService
{
    /** @var StrictCsvReader */
    private $reader;

    /** @var DbTransaction */
    private $tx;

    /** @var SupplierRepository */
    private $suppliers;

    /** @var PurchaseOrderRepository */
    private $pos;

    public function __construct(
        StrictCsvReader $reader,
        DbTransaction $tx,
        SupplierRepository $suppliers,
        PurchaseOrderRepository $pos
    ) {
        $this->reader = $reader;
        $this->tx = $tx;
        $this->suppliers = $suppliers;
        $this->pos = $pos;
    }

    /**
     * @return array<string, mixed>
     */
    public function import(string $csvBytes, string $sourceFile, bool $dryRun = false): array
    {
        $rows = $this->reader->parseBytes($csvBytes, CsvContract::PO_LINES_HEADERS);
        $batchHashHex = hash('sha256', $csvBytes);
        $cleanFile = self::sanitizeFilename($sourceFile);
        $utcNow = gmdate('Y-m-d H:i:s');

        $stagedSuppliers = [];
        $stagedPos = [];
        $stagedLines = [];
        $fileLineKeys = [];

        foreach ($rows as $entry) {
            $rowNo = $entry['row_no'];
            $r = $entry['fields'];

            $supNorm = ReferenceNormalizer::normalize($r['supplier_code'], $rowNo, 'supplier_code');
            $supRaw = trim($r['supplier_code']);
            $supName = trim($r['supplier_name']);
            $existingSupplier = $this->suppliers->findByCodeNorm($supNorm);
            if ($existingSupplier === null && !isset($stagedSuppliers[$supNorm])) {
                if ($supName === '' || strlen($supName) > 191) {
                    throw new InvalidInputException(
                        'INVALID_INPUT',
                        'supplier_name is required for new suppliers',
                        (int) $rowNo,
                        'supplier_name'
                    );
                }
                $stagedSuppliers[$supNorm] = [
                    'code' => $supRaw,
                    'name' => $supName,
                ];
            }

            $poNorm = ReferenceNormalizer::normalize($r['po_ref'], $rowNo, 'po_ref');
            $poRaw = trim($r['po_ref']);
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

            if (isset($stagedSuppliers[$supNorm]) && !isset($stagedSuppliers[$supNorm]['currency'])) {
                $stagedSuppliers[$supNorm]['currency'] = $currency;
            }

            $poKey = $supNorm . "\x1f" . $poNorm;
            if (isset($stagedPos[$poKey]) && ($stagedPos[$poKey]['po_date'] !== $poDate || $stagedPos[$poKey]['currency'] !== $currency)) {
                throw new InvalidInputException('PO_HEADER_INCONSISTENCY', 'Inconsistent po_date/currency within PO batch', (int) $rowNo);
            }
            if ($existingSupplier !== null) {
                $existingPo = $this->pos->findPoRow((int) $existingSupplier['id'], $poNorm);
                if ($existingPo !== null && ($existingPo['po_date'] !== $poDate || $existingPo['currency'] !== $currency)) {
                    throw new InvalidInputException('PO_HEADER_INCONSISTENCY', 'Conflicts with existing PO header in database', (int) $rowNo);
                }
            }
            $stagedPos[$poKey] = [
                'sup_norm' => $supNorm,
                'po_ref' => $poRaw,
                'po_ref_norm' => $poNorm,
                'po_date' => $poDate,
                'currency' => $currency,
            ];

            $lineKey = $supNorm . "\x1f" . $poNorm . "\x1f" . $poLineNorm;
            if (isset($fileLineKeys[$lineKey])) {
                throw new InvalidInputException('PO_HEADER_INCONSISTENCY', 'Duplicate PO line in CSV', (int) $rowNo, 'po_line_ref');
            }
            $fileLineKeys[$lineKey] = true;

            $rowHashHex = hash('sha256', implode("\x1f", [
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
            ]));

            $domainLine = new PoLine(
                $supNorm,
                $poRaw,
                $poNorm,
                trim($r['po_line_ref']),
                $poLineNorm,
                $skuNorm,
                substr(trim($r['description']), 0, 255),
                $uomNorm,
                $canonUomNorm,
                $packFactor,
                $qtyUom,
                $unitPrice,
                $rowHashHex,
                $rowNo
            );

            $action = 'NEW';
            if ($existingSupplier !== null) {
                $existingLine = $this->pos->findPoLineRow((int) $existingSupplier['id'], $poNorm, $poLineNorm);
                if ($existingLine !== null) {
                    if ($existingLine['source_row_hash_hex'] === $rowHashHex) {
                        $action = 'IDEMPOTENT_SKIP';
                    } else {
                        throw new InvalidInputException(
                            'PO_LINE_IMMUTABLE_WITH_ACTIVITY',
                            sprintf(
                                'PO line %s/%s already exists with a different payload',
                                esc_html((string) $poNorm),
                                esc_html((string) $poLineNorm)
                            ),
                            (int) $rowNo
                        );
                    }
                }
            }

            $stagedLines[] = [
                'action' => $action,
                'po_key' => $poKey,
                'line' => $domainLine,
                'raw_sku' => substr(trim($r['sku']), 0, 100),
            ];
        }

        $newCount = 0;
        $skipCount = 0;
        foreach ($stagedLines as $item) {
            if ($item['action'] === 'NEW') {
                $newCount++;
            } else {
                $skipCount++;
            }
        }

        if ($dryRun) {
            return [
                'status' => 'DRY_RUN',
                'total_rows' => count($stagedLines),
                'new_count' => $newCount,
                'skip_count' => $skipCount,
            ];
        }

        $committed = $this->tx->run(function () use ($stagedSuppliers, $stagedPos, $stagedLines, $batchHashHex, $cleanFile, $utcNow): array {
            $supplierIdsByNorm = [];
            $existingIdsToLock = [];
            foreach ($stagedPos as $poMeta) {
                $existing = $this->suppliers->findByCodeNorm($poMeta['sup_norm']);
                if ($existing !== null) {
                    $existingIdsToLock[] = (int) $existing['id'];
                    $supplierIdsByNorm[$poMeta['sup_norm']] = (int) $existing['id'];
                }
            }
            $this->suppliers->lockByIdsAsc($existingIdsToLock);

            foreach ($stagedSuppliers as $supNorm => $sMeta) {
                $supplierIdsByNorm[$supNorm] = $this->suppliers->findOrCreate(
                    $sMeta['code'],
                    $supNorm,
                    $sMeta['name'],
                    isset($sMeta['currency']) ? $sMeta['currency'] : 'USD',
                    $utcNow
                );
            }

            $poIdsByKey = [];
            foreach ($stagedPos as $poKey => $poMeta) {
                $supId = $supplierIdsByNorm[$poMeta['sup_norm']];
                $poIdsByKey[$poKey] = $this->pos->insertPoHeader(
                    $supId,
                    $poMeta['po_ref'],
                    $poMeta['po_ref_norm'],
                    $poMeta['po_date'],
                    $poMeta['currency'],
                    $batchHashHex,
                    $utcNow
                );
            }
            $this->pos->lockPosByIdsAsc(array_values($poIdsByKey));

            $actualNew = 0;
            $actualSkip = 0;
            foreach ($stagedLines as $item) {
                /** @var PoLine $line */
                $line = $item['line'];
                $poId = $poIdsByKey[$item['po_key']];
                $supId = $supplierIdsByNorm[$line->getSupplierCodeNorm()];
                $resAction = $this->pos->insertOrSkipPoLine(
                    $poId,
                    $supId,
                    $line,
                    $item['raw_sku'],
                    $cleanFile,
                    $utcNow
                );
                if ($resAction === 'NEW') {
                    $actualNew++;
                } else {
                    $actualSkip++;
                }
            }

            return [
                'status' => 'COMMITTED',
                'total_rows' => count($stagedLines),
                'new_count' => $actualNew,
                'skip_count' => $actualSkip,
            ];
        });

        return $committed;
    }

    private static function sanitizeFilename(string $filename): string
    {
        $base = basename(str_replace('\\', '/', $filename));
        return substr($base, 0, 191);
    }
}
