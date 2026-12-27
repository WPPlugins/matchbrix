<?php

declare(strict_types=1);

namespace SupplierMatch\Infrastructure\Database;

if (!defined('ABSPATH')) {
    exit;
}

use RuntimeException;
use SupplierMatch\Domain\CurrencyRegistry;
use SupplierMatch\Domain\Math\Rational;
use SupplierMatch\Domain\Model\Invoice;
use SupplierMatch\Domain\Model\InvoiceLine;

/**
 * Prepared $wpdb repository for smatch_invoice and smatch_invoice_line.
 */
final class InvoiceRepository
{
    /** @var object $wpdb */
    private $wpdb;

    /** @var string */
    private $invoiceTable;

    /** @var string */
    private $lineTable;

    /** @var string */
    private $supplierTable;

    /** @var string */
    private $matchRunTable;

    public function __construct($wpdb)
    {
        $this->wpdb = $wpdb;
        $p = $wpdb->prefix . 'smatch_';
        $this->invoiceTable = $p . 'invoice';
        $this->lineTable = $p . 'invoice_line';
        $this->supplierTable = $p . 'suppliers';
        $this->matchRunTable = $p . 'match_run';
    }

    public function findByNaturalKey(int $supplierId, string $invoiceRefNorm): ?array
    {
        $wpdb = $this->wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin-owned smatch_invoice table
        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT id, supplier_id, invoice_ref, invoice_ref_norm, invoice_date, currency,
                        subtotal_amount, tax_amount, shipping_amount, total_amount,
                        LOWER(HEX(business_fingerprint)) AS business_fingerprint_hex,
                        fingerprint_version, status, latest_match_run_id
                 FROM %i
                 WHERE supplier_id = %d AND invoice_ref_norm = %s
                 LIMIT 1',
                $this->invoiceTable,
                $supplierId,
                $invoiceRefNorm
            ),
            'ARRAY_A'
        );
        return is_array($row) ? $row : null;
    }

    public function hasAnyWithFingerprint(int $supplierId, string $fingerprintHex): bool
    {
        $wpdb = $this->wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin-owned smatch_invoice table
        $count = (int) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(*) FROM %i
                 WHERE supplier_id = %d AND business_fingerprint = UNHEX(%s)',
                $this->invoiceTable,
                $supplierId,
                $fingerprintHex
            )
        );
        return $count > 0;
    }

    public function hasEarlierWithFingerprint(int $supplierId, int $currentInvoiceId, string $fingerprintHex): bool
    {
        $wpdb = $this->wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin-owned smatch_invoice table
        $count = (int) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(*) FROM %i
                 WHERE supplier_id = %d AND id < %d AND business_fingerprint = UNHEX(%s)',
                $this->invoiceTable,
                $supplierId,
                $currentInvoiceId,
                $fingerprintHex
            )
        );
        return $count > 0;
    }

    public function findById(int $invoiceId): ?array
    {
        $wpdb = $this->wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin-owned smatch_invoice table
        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT i.id, i.supplier_id, i.invoice_ref, i.invoice_ref_norm, i.invoice_date,
                        i.currency, i.subtotal_amount, i.tax_amount, i.shipping_amount, i.total_amount,
                        LOWER(HEX(i.business_fingerprint)) AS business_fingerprint_hex,
                        i.status, i.latest_match_run_id, i.source_row_no,
                        s.supplier_code_norm
                 FROM %i i
                 INNER JOIN %i s ON s.id = i.supplier_id
                 WHERE i.id = %d
                 LIMIT 1',
                $this->invoiceTable,
                $this->supplierTable,
                $invoiceId
            ),
            'ARRAY_A'
        );
        return is_array($row) ? $row : null;
    }

    public function lockInvoiceById(int $invoiceId): ?array
    {
        $wpdb = $this->wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin-owned smatch_invoice transactional lock
        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT i.id, i.supplier_id, i.invoice_ref, i.invoice_ref_norm, i.invoice_date,
                        i.currency, i.subtotal_amount, i.tax_amount, i.shipping_amount, i.total_amount,
                        LOWER(HEX(i.business_fingerprint)) AS business_fingerprint_hex,
                        i.status, i.latest_match_run_id, i.source_row_no,
                        s.supplier_code_norm
                 FROM %i i
                 INNER JOIN %i s ON s.id = i.supplier_id
                 WHERE i.id = %d
                 FOR UPDATE',
                $this->invoiceTable,
                $this->supplierTable,
                $invoiceId
            ),
            'ARRAY_A'
        );
        return is_array($row) ? $row : null;
    }

    public function getLinesForInvoice(int $invoiceId, bool $forUpdate = false): array
    {
        $wpdb = $this->wpdb;
        if ($forUpdate) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin-owned smatch_invoice_line transactional lock
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT id, invoice_id, supplier_id, invoice_line_ref, invoice_line_ref_norm,
                            po_ref, po_ref_norm, po_line_ref, po_line_ref_norm, po_line_id,
                            sku, sku_norm, uom, pack_factor, qty_uom, qty_canonical,
                            unit_price_uom, line_amount,
                            LOWER(HEX(source_row_hash)) AS source_row_hash_hex,
                            source_row_no
                     FROM %i
                     WHERE invoice_id = %d
                     ORDER BY id ASC
                     FOR UPDATE',
                    $this->lineTable,
                    $invoiceId
                ),
                'ARRAY_A'
            );
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin-owned smatch_invoice_line table
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT id, invoice_id, supplier_id, invoice_line_ref, invoice_line_ref_norm,
                            po_ref, po_ref_norm, po_line_ref, po_line_ref_norm, po_line_id,
                            sku, sku_norm, uom, pack_factor, qty_uom, qty_canonical,
                            unit_price_uom, line_amount,
                            LOWER(HEX(source_row_hash)) AS source_row_hash_hex,
                            source_row_no
                     FROM %i
                     WHERE invoice_id = %d
                     ORDER BY id ASC',
                    $this->lineTable,
                    $invoiceId
                ),
                'ARRAY_A'
            );
        }
        return is_array($rows) ? $rows : [];
    }

    /**
     * @param array<int, ?int> $resolvedPoLineIdsByLineRef
     */
    public function insertInvoiceWithLines(
        int $supplierId,
        Invoice $invoice,
        array $rawSkusByLineRef,
        array $resolvedPoLineIdsByLineRef,
        string $headerSourceFile,
        string $lineSourceFile,
        string $utcNow
    ): int {
        $wpdb = $this->wpdb;
        $scale = $invoice->getScale();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin-owned smatch_invoice table insert
        $ok = $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO %i
                 (supplier_id, invoice_ref, invoice_ref_norm, invoice_date, currency,
                  subtotal_amount, tax_amount, shipping_amount, total_amount,
                  business_fingerprint, fingerprint_version, status, latest_match_run_id,
                  source_file, source_row_no, created_at, updated_at)
                 VALUES (%d, %s, %s, %s, %s, %s, %s, %s, %s, UNHEX(%s), %d, %s, NULL, %s, %d, %s, %s)',
                $this->invoiceTable,
                $supplierId,
                $invoice->getInvoiceRef(),
                $invoice->getInvoiceRefNorm(),
                $invoice->getInvoiceDate(),
                $invoice->getCurrency(),
                Rational::formatMinorInteger($invoice->getSubtotalMinor(), $scale),
                Rational::formatMinorInteger($invoice->getTaxMinor(), $scale),
                Rational::formatMinorInteger($invoice->getShippingMinor(), $scale),
                Rational::formatMinorInteger($invoice->getTotalMinor(), $scale),
                $invoice->getBusinessFingerprintHex(),
                1,
                Invoice::STATUS_PENDING,
                $headerSourceFile,
                $invoice->getSourceRowNo(),
                $utcNow,
                $utcNow
            )
        );

        if ($ok === false) {
            throw new RuntimeException('Failed to insert invoice header: ' . esc_html((string) $wpdb->last_error));
        }

        $invoiceId = (int) $wpdb->insert_id;

        foreach ($invoice->getLines() as $line) {
            $refNorm = $line->getInvoiceLineRefNorm();
            $poLineId = isset($resolvedPoLineIdsByLineRef[$refNorm]) ? $resolvedPoLineIdsByLineRef[$refNorm] : null;
            $rawSku = isset($rawSkusByLineRef[$refNorm]) ? (string) $rawSkusByLineRef[$refNorm] : $line->getSkuNorm();
            $lineAmount = Rational::formatMinorInteger($line->getBilledMinor(), $scale);

            if ($poLineId !== null) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin-owned smatch_invoice_line table insert
                $lineOk = $wpdb->query(
                    $wpdb->prepare(
                        'INSERT INTO %i
                         (invoice_id, supplier_id, invoice_line_ref, invoice_line_ref_norm,
                          po_ref, po_ref_norm, po_line_ref, po_line_ref_norm, po_line_id,
                          sku, sku_norm, uom, pack_factor, qty_uom, qty_canonical,
                          unit_price_uom, line_amount, source_row_hash, source_file, source_row_no, created_at)
                         VALUES (%d, %d, %s, %s, %s, %s, %s, %s, %d, %s, %s, %s, %s, %s, %s, %s, %s, UNHEX(%s), %s, %d, %s)',
                        $this->lineTable,
                        $invoiceId,
                        $supplierId,
                        $line->getInvoiceLineRef(),
                        $refNorm,
                        $line->getPoRefNorm(),
                        $line->getPoRefNorm(),
                        $line->getPoLineRefNorm(),
                        $line->getPoLineRefNorm(),
                        $poLineId,
                        $rawSku,
                        $line->getSkuNorm(),
                        $line->getUomNorm(),
                        $line->getPackFactor()->formatFixed(6),
                        $line->getQtyUom()->formatFixed(6),
                        $line->getQtyCanonical()->formatFixed(6),
                        $line->getUnitPriceUom()->formatFixed(6),
                        $lineAmount,
                        $line->getSourceRowHashHex(),
                        $lineSourceFile,
                        $line->getSourceRowNo(),
                        $utcNow
                    )
                );
            } else {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin-owned smatch_invoice_line table insert
                $lineOk = $wpdb->query(
                    $wpdb->prepare(
                        'INSERT INTO %i
                         (invoice_id, supplier_id, invoice_line_ref, invoice_line_ref_norm,
                          po_ref, po_ref_norm, po_line_ref, po_line_ref_norm, po_line_id,
                          sku, sku_norm, uom, pack_factor, qty_uom, qty_canonical,
                          unit_price_uom, line_amount, source_row_hash, source_file, source_row_no, created_at)
                         VALUES (%d, %d, %s, %s, %s, %s, %s, %s, NULL, %s, %s, %s, %s, %s, %s, %s, %s, UNHEX(%s), %s, %d, %s)',
                        $this->lineTable,
                        $invoiceId,
                        $supplierId,
                        $line->getInvoiceLineRef(),
                        $refNorm,
                        $line->getPoRefNorm(),
                        $line->getPoRefNorm(),
                        $line->getPoLineRefNorm(),
                        $line->getPoLineRefNorm(),
                        $rawSku,
                        $line->getSkuNorm(),
                        $line->getUomNorm(),
                        $line->getPackFactor()->formatFixed(6),
                        $line->getQtyUom()->formatFixed(6),
                        $line->getQtyCanonical()->formatFixed(6),
                        $line->getUnitPriceUom()->formatFixed(6),
                        $lineAmount,
                        $line->getSourceRowHashHex(),
                        $lineSourceFile,
                        $line->getSourceRowNo(),
                        $utcNow
                    )
                );
            }

            if ($lineOk === false) {
                throw new RuntimeException('Failed to insert invoice line: ' . esc_html((string) $wpdb->last_error));
            }
        }

        return $invoiceId;
    }

    public function updateMatchOutcome(int $invoiceId, string $status, int $matchRunId, string $utcNow): void
    {
        $wpdb = $this->wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin-owned smatch_invoice status update
        $ok = $wpdb->query(
            $wpdb->prepare(
                'UPDATE %i
                 SET status = %s, latest_match_run_id = %d, updated_at = %s
                 WHERE id = %d',
                $this->invoiceTable,
                $status,
                $matchRunId,
                $utcNow,
                $invoiceId
            )
        );
        if ($ok === false) {
            throw new RuntimeException('Failed to update invoice match status: ' . esc_html((string) $wpdb->last_error));
        }
    }

    public function rowsToDomainInvoice(array $invRow, array $lineRows): Invoice
    {
        $currency = (string) $invRow['currency'];
        $scale = CurrencyRegistry::scaleFor($currency);
        $lines = [];
        foreach ($lineRows as $lr) {
            $lines[] = new InvoiceLine(
                (string) $lr['invoice_line_ref'],
                (string) $lr['invoice_line_ref_norm'],
                (string) $lr['po_ref_norm'],
                (string) $lr['po_line_ref_norm'],
                (string) $lr['sku_norm'],
                (string) $lr['uom'],
                Rational::fromDecimalString((string) $lr['pack_factor']),
                Rational::fromDecimalString((string) $lr['qty_uom']),
                Rational::fromDecimalString((string) $lr['unit_price_uom']),
                CurrencyRegistry::parseMinorAmount((string) $lr['line_amount'], $scale),
                isset($lr['source_row_hash_hex']) ? (string) $lr['source_row_hash_hex'] : '',
                isset($lr['source_row_no']) ? (int) $lr['source_row_no'] : 0
            );
        }

        return new Invoice(
            (int) $invRow['id'],
            (string) $invRow['supplier_code_norm'],
            (string) $invRow['invoice_ref'],
            (string) $invRow['invoice_ref_norm'],
            (string) $invRow['invoice_date'],
            $currency,
            $scale,
            CurrencyRegistry::parseMinorAmount((string) $invRow['subtotal_amount'], $scale),
            CurrencyRegistry::parseMinorAmount((string) $invRow['tax_amount'], $scale),
            CurrencyRegistry::parseMinorAmount((string) $invRow['shipping_amount'], $scale),
            CurrencyRegistry::parseMinorAmount((string) $invRow['total_amount'], $scale),
            (string) $invRow['business_fingerprint_hex'],
            (string) $invRow['status'],
            $lines,
            (int) $invRow['source_row_no']
        );
    }

    public function listInvoices(int $limit = 100, int $offset = 0): array
    {
        $wpdb = $this->wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin-owned smatch_invoice table listing
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT i.id, i.invoice_ref, i.invoice_date, i.currency, i.subtotal_amount,
                        i.tax_amount, i.shipping_amount, i.total_amount, i.status,
                        i.latest_match_run_id, s.supplier_code, s.name AS supplier_name,
                        mr.evidence_json
                 FROM %i i
                 INNER JOIN %i s ON s.id = i.supplier_id
                 LEFT JOIN %i mr ON mr.id = i.latest_match_run_id
                 ORDER BY i.id DESC
                 LIMIT %d OFFSET %d',
                $this->invoiceTable,
                $this->supplierTable,
                $this->matchRunTable,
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
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin-owned smatch_invoice table count
        return (int) $wpdb->get_var(
            $wpdb->prepare('SELECT COUNT(*) FROM %i', $this->invoiceTable)
        );
    }
}
