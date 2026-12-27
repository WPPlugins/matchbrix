<?php

declare(strict_types=1);

namespace SupplierMatch\Infrastructure\Database;

if (!defined('ABSPATH')) {
    exit;
}

use RuntimeException;
use SupplierMatch\Domain\Math\Rational;
use SupplierMatch\Domain\Model\ReceiptEvent;

/**
 * Strictly append-only prepared $wpdb repository for {$wpdb->prefix}smatch_receipt.
 *
 * Exposes zero UPDATE or DELETE methods by contract (immutable ledger).
 */
final class ReceiptRepository
{
    /** @var object $wpdb */
    private $wpdb;

    /** @var string */
    private $receiptTable;

    /** @var string */
    private $poTable;

    /** @var string */
    private $poLineTable;

    /** @var string */
    private $supplierTable;

    public function __construct($wpdb)
    {
        $this->wpdb = $wpdb;
        $p = $wpdb->prefix . 'smatch_';
        $this->receiptTable = $p . 'receipt';
        $this->poTable = $p . 'po';
        $this->poLineTable = $p . 'po_line';
        $this->supplierTable = $p . 'suppliers';
    }

    public function findByNaturalKey(int $supplierId, string $receiptRefNorm, string $receiptLineRefNorm): ?array
    {
        $wpdb = $this->wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin-owned smatch_receipt table
        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT id, supplier_id, po_id, po_line_id, receipt_ref, receipt_ref_norm,
                        receipt_line_ref, receipt_line_ref_norm, receipt_date, event_type,
                        reverses_receipt_id, uom, pack_factor, qty_uom, qty_canonical,
                        LOWER(HEX(event_hash)) AS event_hash_hex
                 FROM %i
                 WHERE supplier_id = %d AND receipt_ref_norm = %s AND receipt_line_ref_norm = %s
                 LIMIT 1',
                $this->receiptTable,
                $supplierId,
                $receiptRefNorm,
                $receiptLineRefNorm
            ),
            'ARRAY_A'
        );
        return is_array($row) ? $row : null;
    }

    public function getReversedQtyForReceipt(int $receiptId): Rational
    {
        $wpdb = $this->wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin-owned smatch_receipt table
        $rows = $wpdb->get_col(
            $wpdb->prepare(
                'SELECT qty_canonical FROM %i WHERE reverses_receipt_id = %d',
                $this->receiptTable,
                $receiptId
            )
        );
        $total = Rational::zero();
        if (is_array($rows)) {
            foreach ($rows as $qty) {
                $total = $total->add(Rational::fromDecimalString((string) $qty)->abs());
            }
        }
        return $total;
    }

    /**
     * Lock receipt ledger rows for the given po_line_ids in deterministic FIFO order.
     *
     * @param int[] $poLineIds
     * @return array<int, ReceiptEvent[]> Map of po_line_id => ReceiptEvent[] ordered by id ASC
     */
    public function lockByPoLineIdsAsc(array $poLineIds, string $supplierCodeNorm, array $poLinesById): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $poLineIds), static function (int $id): bool {
            return $id > 0;
        })));
        if ($ids === []) {
            return [];
        }
        sort($ids, SORT_NUMERIC);
        $wpdb = $this->wpdb;
        $grouped = [];
        foreach ($ids as $poLineId) {
            if (!isset($poLinesById[$poLineId])) {
                continue;
            }
            $poLine = $poLinesById[$poLineId];

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin-owned smatch_receipt transactional FIFO lock
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT id, supplier_id, po_id, po_line_id, receipt_ref, receipt_ref_norm,
                            receipt_line_ref, receipt_line_ref_norm, receipt_date, event_type,
                            reverses_receipt_id, uom, pack_factor, qty_uom, qty_canonical,
                            LOWER(HEX(event_hash)) AS event_hash_hex, source_row_no
                     FROM %i
                     WHERE po_line_id = %d
                     ORDER BY id ASC
                     FOR UPDATE',
                    $this->receiptTable,
                    $poLineId
                ),
                'ARRAY_A'
            );

            if (!is_array($rows)) {
                continue;
            }

            foreach ($rows as $row) {
                $grouped[$poLineId][] = new ReceiptEvent(
                    (int) $row['id'],
                    $supplierCodeNorm,
                    (string) $row['receipt_ref'],
                    (string) $row['receipt_ref_norm'],
                    (string) $row['receipt_line_ref'],
                    (string) $row['receipt_line_ref_norm'],
                    (string) $poLine['po_ref_norm'],
                    (string) $poLine['po_line_ref_norm'],
                    (string) $row['receipt_date'],
                    (string) $row['event_type'],
                    $row['reverses_receipt_id'] !== null ? (int) $row['reverses_receipt_id'] : null,
                    (string) $row['uom'],
                    Rational::fromDecimalString((string) $row['pack_factor']),
                    Rational::fromDecimalString((string) $row['qty_uom']),
                    (string) $row['event_hash_hex'],
                    (int) $row['source_row_no']
                );
            }
        }
        return $grouped;
    }

    public function appendEvent(
        int $supplierId,
        int $poId,
        int $poLineId,
        string $receiptRef,
        string $receiptRefNorm,
        string $receiptLineRef,
        string $receiptLineRefNorm,
        string $receiptDate,
        string $eventType,
        ?int $reversesReceiptId,
        string $uomNorm,
        Rational $packFactor,
        Rational $qtyUom,
        string $eventHashHex,
        string $sourceFile,
        int $sourceRowNo,
        string $utcNow
    ): int {
        $qtyCanon = $qtyUom->mul($packFactor);
        $wpdb = $this->wpdb;

        if ($reversesReceiptId !== null) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin-owned smatch_receipt append-only insert
            $ok = $wpdb->query(
                $wpdb->prepare(
                    'INSERT INTO %i
                     (supplier_id, po_id, po_line_id, receipt_ref, receipt_ref_norm,
                      receipt_line_ref, receipt_line_ref_norm, receipt_date, event_type,
                      reverses_receipt_id, uom, pack_factor, qty_uom, qty_canonical,
                      event_hash, source_file, source_row_no, recorded_at)
                     VALUES (%d, %d, %d, %s, %s, %s, %s, %s, %s, %d, %s, %s, %s, %s, UNHEX(%s), %s, %d, %s)',
                    $this->receiptTable,
                    $supplierId,
                    $poId,
                    $poLineId,
                    $receiptRef,
                    $receiptRefNorm,
                    $receiptLineRef,
                    $receiptLineRefNorm,
                    $receiptDate,
                    $eventType,
                    $reversesReceiptId,
                    $uomNorm,
                    $packFactor->formatFixed(6),
                    $qtyUom->formatFixed(6),
                    $qtyCanon->formatFixed(6),
                    $eventHashHex,
                    $sourceFile,
                    $sourceRowNo,
                    $utcNow
                )
            );
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin-owned smatch_receipt append-only insert
            $ok = $wpdb->query(
                $wpdb->prepare(
                    'INSERT INTO %i
                     (supplier_id, po_id, po_line_id, receipt_ref, receipt_ref_norm,
                      receipt_line_ref, receipt_line_ref_norm, receipt_date, event_type,
                      reverses_receipt_id, uom, pack_factor, qty_uom, qty_canonical,
                      event_hash, source_file, source_row_no, recorded_at)
                     VALUES (%d, %d, %d, %s, %s, %s, %s, %s, %s, NULL, %s, %s, %s, %s, UNHEX(%s), %s, %d, %s)',
                    $this->receiptTable,
                    $supplierId,
                    $poId,
                    $poLineId,
                    $receiptRef,
                    $receiptRefNorm,
                    $receiptLineRef,
                    $receiptLineRefNorm,
                    $receiptDate,
                    $eventType,
                    $uomNorm,
                    $packFactor->formatFixed(6),
                    $qtyUom->formatFixed(6),
                    $qtyCanon->formatFixed(6),
                    $eventHashHex,
                    $sourceFile,
                    $sourceRowNo,
                    $utcNow
                )
            );
        }

        if ($ok === false) {
            throw new RuntimeException('Failed to append receipt ledger event: ' . esc_html((string) $wpdb->last_error));
        }

        return (int) $wpdb->insert_id;
    }

    public function listRecent(int $limit = 100, int $offset = 0): array
    {
        $wpdb = $this->wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin-owned smatch_receipt ledger listing
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT r.id, r.receipt_ref, r.receipt_line_ref, r.receipt_date, r.event_type,
                        r.reverses_receipt_id, r.uom, r.pack_factor, r.qty_uom, r.qty_canonical,
                        r.recorded_at, s.supplier_code, p.po_ref, pl.po_line_ref, pl.canonical_uom
                 FROM %i r
                 INNER JOIN %i s ON s.id = r.supplier_id
                 INNER JOIN %i p ON p.id = r.po_id
                 INNER JOIN %i pl ON pl.id = r.po_line_id
                 ORDER BY r.id DESC
                 LIMIT %d OFFSET %d',
                $this->receiptTable,
                $this->supplierTable,
                $this->poTable,
                $this->poLineTable,
                $limit,
                $offset
            ),
            'ARRAY_A'
        );
        return is_array($rows) ? $rows : [];
    }

    public function countAll(): int
    {
        $wpdb = $this->wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin-owned smatch_receipt table count
        return (int) $wpdb->get_var(
            $wpdb->prepare('SELECT COUNT(*) FROM %i', $this->receiptTable)
        );
    }
}
