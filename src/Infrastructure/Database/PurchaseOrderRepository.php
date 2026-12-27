<?php

declare(strict_types=1);

namespace SupplierMatch\Infrastructure\Database;

if (!defined('ABSPATH')) {
    exit;
}

use RuntimeException;
use SupplierMatch\Domain\Exception\InvalidInputException;
use SupplierMatch\Domain\Math\Rational;
use SupplierMatch\Domain\Model\PoLine;
use SupplierMatch\Domain\Model\PurchaseOrder;

/**
 * Prepared $wpdb repository for smatch_po and smatch_po_line with per-PO locking.
 */
final class PurchaseOrderRepository
{
    /** @var object $wpdb */
    private $wpdb;

    /** @var string */
    private $poTable;

    /** @var string */
    private $poLineTable;

    /** @var string */
    private $supplierTable;

    /** @var string */
    private $receiptTable;

    /** @var string */
    private $allocTable;

    public function __construct($wpdb)
    {
        $this->wpdb = $wpdb;
        $p = $wpdb->prefix . 'smatch_';
        $this->poTable = $p . 'po';
        $this->poLineTable = $p . 'po_line';
        $this->supplierTable = $p . 'suppliers';
        $this->receiptTable = $p . 'receipt';
        $this->allocTable = $p . 'allocation';
    }

    public function findPoRow(int $supplierId, string $poRefNorm): ?array
    {
        $wpdb = $this->wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin-owned smatch_po table
        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT id, supplier_id, po_ref, po_ref_norm, po_date, currency, status, created_at
                 FROM %i
                 WHERE supplier_id = %d AND po_ref_norm = %s
                 LIMIT 1',
                $this->poTable,
                $supplierId,
                $poRefNorm
            ),
            'ARRAY_A'
        );
        return is_array($row) ? $row : null;
    }

    public function findPoLineRow(int $supplierId, string $poRefNorm, string $poLineRefNorm): ?array
    {
        $wpdb = $this->wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin-owned smatch_po_line table
        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT pl.id, pl.po_id, pl.supplier_id, pl.po_line_ref, pl.po_line_ref_norm,
                        pl.sku, pl.sku_norm, pl.description, pl.ordered_uom, pl.canonical_uom,
                        pl.pack_factor, pl.qty_ordered_uom, pl.qty_ordered_canonical,
                        pl.unit_price_ordered, pl.line_amount_ordered,
                        LOWER(HEX(pl.source_row_hash)) AS source_row_hash_hex,
                        p.po_ref, p.po_ref_norm, p.po_date, p.currency, p.status AS po_status
                 FROM %i pl
                 INNER JOIN %i p ON p.id = pl.po_id
                 WHERE pl.supplier_id = %d AND p.po_ref_norm = %s AND pl.po_line_ref_norm = %s
                 LIMIT 1',
                $this->poLineTable,
                $this->poTable,
                $supplierId,
                $poRefNorm,
                $poLineRefNorm
            ),
            'ARRAY_A'
        );
        return is_array($row) ? $row : null;
    }

    /**
     * Acquire per-PO mutex locks strictly in ascending id order.
     *
     * @param int[] $poIds
     * @return array<int, array<string, mixed>>
     */
    public function lockPosByIdsAsc(array $poIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $poIds), static function (int $id): bool {
            return $id > 0;
        })));
        if ($ids === []) {
            return [];
        }
        sort($ids, SORT_NUMERIC);
        $wpdb = $this->wpdb;
        $indexed = [];
        foreach ($ids as $id) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin-owned smatch_po transactional lock
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    'SELECT id, supplier_id, po_ref, po_ref_norm, po_date, currency, status
                     FROM %i
                     WHERE id = %d
                     FOR UPDATE',
                    $this->poTable,
                    $id
                ),
                'ARRAY_A'
            );
            if (is_array($row)) {
                $indexed[(int) $row['id']] = $row;
            }
        }
        return $indexed;
    }

    /**
     * @param int[] $poLineIds
     * @return array<int, array<string, mixed>>
     */
    public function lockPoLinesByIdsAsc(array $poLineIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $poLineIds), static function (int $id): bool {
            return $id > 0;
        })));
        if ($ids === []) {
            return [];
        }
        sort($ids, SORT_NUMERIC);
        $wpdb = $this->wpdb;
        $indexed = [];
        foreach ($ids as $id) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin-owned smatch_po_line transactional lock
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    'SELECT pl.id, pl.po_id, pl.supplier_id, pl.po_line_ref, pl.po_line_ref_norm,
                            pl.sku, pl.sku_norm, pl.description, pl.ordered_uom, pl.canonical_uom,
                            pl.pack_factor, pl.qty_ordered_uom, pl.qty_ordered_canonical,
                            pl.unit_price_ordered, pl.line_amount_ordered,
                            LOWER(HEX(pl.source_row_hash)) AS source_row_hash_hex
                     FROM %i pl
                     WHERE pl.id = %d
                     FOR UPDATE',
                    $this->poLineTable,
                    $id
                ),
                'ARRAY_A'
            );
            if (is_array($row)) {
                $indexed[(int) $row['id']] = $row;
            }
        }
        return $indexed;
    }

    public function hasLineActivity(int $poLineId): bool
    {
        $wpdb = $this->wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin-owned smatch_receipt table check
        $rcptCount = (int) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(*) FROM %i WHERE po_line_id = %d',
                $this->receiptTable,
                $poLineId
            )
        );
        if ($rcptCount > 0) {
            return true;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin-owned smatch_allocation table check
        $allocCount = (int) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(*) FROM %i WHERE po_line_id = %d',
                $this->allocTable,
                $poLineId
            )
        );
        return $allocCount > 0;
    }

    public function insertPoHeader(
        int $supplierId,
        string $poRef,
        string $poRefNorm,
        string $poDate,
        string $currency,
        ?string $batchHashHex,
        string $utcNow
    ): int {
        $existing = $this->findPoRow($supplierId, $poRefNorm);
        if ($existing !== null) {
            if ($existing['po_date'] !== $poDate || $existing['currency'] !== $currency) {
                throw new InvalidInputException(
                    'PO_HEADER_INCONSISTENCY',
                    sprintf('PO %s conflicts with existing header date/currency', esc_html((string) $poRefNorm))
                );
            }
            return (int) $existing['id'];
        }

        $wpdb = $this->wpdb;
        if ($batchHashHex !== null && preg_match('/^[0-9a-f]{64}$/i', $batchHashHex) === 1) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin-owned smatch_po table insert
            $ok = $wpdb->query(
                $wpdb->prepare(
                    'INSERT INTO %i
                     (supplier_id, po_ref, po_ref_norm, po_date, currency, status, source_batch_hash, created_at, updated_at)
                     VALUES (%d, %s, %s, %s, %s, %s, UNHEX(%s), %s, %s)',
                    $this->poTable,
                    $supplierId,
                    $poRef,
                    $poRefNorm,
                    $poDate,
                    $currency,
                    'OPEN',
                    $batchHashHex,
                    $utcNow,
                    $utcNow
                )
            );
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin-owned smatch_po table insert
            $ok = $wpdb->query(
                $wpdb->prepare(
                    'INSERT INTO %i
                     (supplier_id, po_ref, po_ref_norm, po_date, currency, status, created_at, updated_at)
                     VALUES (%d, %s, %s, %s, %s, %s, %s, %s)',
                    $this->poTable,
                    $supplierId,
                    $poRef,
                    $poRefNorm,
                    $poDate,
                    $currency,
                    'OPEN',
                    $utcNow,
                    $utcNow
                )
            );
        }

        if ($ok === false) {
            throw new RuntimeException('Failed to insert PO header: ' . esc_html((string) $wpdb->last_error));
        }
        return (int) $wpdb->insert_id;
    }

    /**
     * Insert or idempotently skip a PO line inside an active PO lock.
     *
     * @return string 'NEW' or 'IDEMPOTENT_SKIP'
     */
    public function insertOrSkipPoLine(
        int $poId,
        int $supplierId,
        PoLine $line,
        string $rawSku,
        string $sourceFile,
        string $utcNow
    ): string {
        $wpdb = $this->wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin-owned smatch_po_line transactional check
        $existing = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT id, LOWER(HEX(source_row_hash)) AS source_row_hash_hex
                 FROM %i
                 WHERE po_id = %d AND po_line_ref_norm = %s
                 LIMIT 1
                 FOR UPDATE',
                $this->poLineTable,
                $poId,
                $line->getPoLineRefNorm()
            ),
            'ARRAY_A'
        );

        if (is_array($existing)) {
            if ($existing['source_row_hash_hex'] === $line->getSourceRowHashHex()) {
                return 'IDEMPOTENT_SKIP';
            }
            $lineRowNo = $line->getSourceRowNo();
            throw new InvalidInputException(
                'PO_LINE_IMMUTABLE_WITH_ACTIVITY',
                sprintf(
                    'PO line %s/%s already exists with different payload',
                    esc_html((string) $line->getPoRefNorm()),
                    esc_html((string) $line->getPoLineRefNorm())
                ),
                (int) $lineRowNo
            );
        }

        $lineAmount = $line->getQtyOrderedUom()->mul($line->getUnitPriceOrdered())->formatFixed(6);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin-owned smatch_po_line table insert
        $ok = $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO %i
                 (po_id, supplier_id, po_line_ref, po_line_ref_norm, sku, sku_norm, description,
                  ordered_uom, canonical_uom, pack_factor, qty_ordered_uom, qty_ordered_canonical,
                  unit_price_ordered, line_amount_ordered, source_row_hash, source_file, source_row_no,
                  created_at, updated_at)
                 VALUES (%d, %d, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, UNHEX(%s), %s, %d, %s, %s)',
                $this->poLineTable,
                $poId,
                $supplierId,
                $line->getPoLineRef(),
                $line->getPoLineRefNorm(),
                $rawSku,
                $line->getSkuNorm(),
                $line->getDescription(),
                $line->getOrderedUomNorm(),
                $line->getCanonicalUomNorm(),
                $line->getPackFactor()->formatFixed(6),
                $line->getQtyOrderedUom()->formatFixed(6),
                $line->getQtyOrderedCanonical()->formatFixed(6),
                $line->getUnitPriceOrdered()->formatFixed(6),
                $lineAmount,
                $line->getSourceRowHashHex(),
                $sourceFile,
                $line->getSourceRowNo(),
                $utcNow,
                $utcNow
            )
        );

        if ($ok === false) {
            throw new RuntimeException('Failed to insert PO line: ' . esc_html((string) $wpdb->last_error));
        }
        return 'NEW';
    }

    public static function rowToDomainPo(string $supplierCodeNorm, array $row): PurchaseOrder
    {
        return new PurchaseOrder(
            $supplierCodeNorm,
            (string) $row['po_ref_norm'],
            (string) $row['po_date'],
            (string) $row['currency'],
            (string) $row['status']
        );
    }

    public static function rowToDomainPoLine(string $supplierCodeNorm, string $poRef, string $poRefNorm, array $row): PoLine
    {
        return new PoLine(
            $supplierCodeNorm,
            $poRef,
            $poRefNorm,
            (string) $row['po_line_ref'],
            (string) $row['po_line_ref_norm'],
            (string) $row['sku_norm'],
            (string) $row['description'],
            (string) $row['ordered_uom'],
            (string) $row['canonical_uom'],
            Rational::fromDecimalString((string) $row['pack_factor']),
            Rational::fromDecimalString((string) $row['qty_ordered_uom']),
            Rational::fromDecimalString((string) $row['unit_price_ordered']),
            isset($row['source_row_hash_hex']) ? (string) $row['source_row_hash_hex'] : '',
            isset($row['source_row_no']) ? (int) $row['source_row_no'] : 0
        );
    }

    public function listPosWithSummary(int $limit = 100, int $offset = 0): array
    {
        $wpdb = $this->wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin-owned smatch_po table listing
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT p.id, p.po_ref, p.po_ref_norm, p.po_date, p.currency, p.status, p.created_at,
                        s.supplier_code, s.name AS supplier_name,
                        COUNT(pl.id) AS line_count,
                        COALESCE(SUM(pl.line_amount_ordered), 0) AS ordered_total
                 FROM %i p
                 INNER JOIN %i s ON s.id = p.supplier_id
                 LEFT JOIN %i pl ON pl.po_id = p.id
                 GROUP BY p.id
                 ORDER BY p.id DESC
                 LIMIT %d OFFSET %d',
                $this->poTable,
                $this->supplierTable,
                $this->poLineTable,
                $limit,
                $offset
            ),
            'ARRAY_A'
        );
        return is_array($rows) ? $rows : [];
    }

    public function listRecentLines(int $limit = 100): array
    {
        $wpdb = $this->wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin-owned smatch_po_line table listing
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT pl.id, p.po_ref, pl.po_line_ref, pl.sku, pl.ordered_uom, pl.canonical_uom,
                        pl.pack_factor, pl.qty_ordered_uom, pl.qty_ordered_canonical,
                        pl.unit_price_ordered, pl.line_amount_ordered, p.currency,
                        s.supplier_code
                 FROM %i pl
                 INNER JOIN %i p ON p.id = pl.po_id
                 INNER JOIN %i s ON s.id = pl.supplier_id
                 ORDER BY pl.id DESC
                 LIMIT %d',
                $this->poLineTable,
                $this->poTable,
                $this->supplierTable,
                $limit
            ),
            'ARRAY_A'
        );
        return is_array($rows) ? $rows : [];
    }

    public function countPos(): int
    {
        $wpdb = $this->wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin-owned smatch_po table count
        return (int) $wpdb->get_var(
            $wpdb->prepare('SELECT COUNT(*) FROM %i', $this->poTable)
        );
    }
}
