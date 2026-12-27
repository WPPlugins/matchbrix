<?php

declare(strict_types=1);

namespace SupplierMatch\Infrastructure\Database;

if (!defined('ABSPATH')) {
    exit;
}

use RuntimeException;

/**
 * Prepared $wpdb repository for {$wpdb->prefix}smatch_suppliers.
 */
final class SupplierRepository
{
    /** @var object $wpdb */
    private $wpdb;

    /** @var string */
    private $table;

    /** @var string */
    private $prefix;

    public function __construct($wpdb)
    {
        $this->wpdb = $wpdb;
        $this->prefix = $wpdb->prefix . 'smatch_';
        $this->table = $this->prefix . 'suppliers';
    }

    public function findByCodeNorm(string $supplierCodeNorm): ?array
    {
        $wpdb = $this->wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin-owned smatch_suppliers table
        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT id, supplier_code, supplier_code_norm, name, default_currency, status, created_at, updated_at
                 FROM %i
                 WHERE supplier_code_norm = %s
                 LIMIT 1',
                $this->table,
                $supplierCodeNorm
            ),
            'ARRAY_A'
        );
        return is_array($row) ? $row : null;
    }

    public function lockById(int $supplierId): ?array
    {
        $wpdb = $this->wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin-owned smatch_suppliers transactional lock
        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT id, supplier_code, supplier_code_norm, name, default_currency, status
                 FROM %i
                 WHERE id = %d
                 FOR UPDATE',
                $this->table,
                $supplierId
            ),
            'ARRAY_A'
        );
        return is_array($row) ? $row : null;
    }

    /**
     * Lock multiple supplier rows in ascending id order per docs/schema.md locking hierarchy.
     *
     * @param int[] $supplierIds
     */
    public function lockByIdsAsc(array $supplierIds): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $supplierIds), static function (int $id): bool {
            return $id > 0;
        })));
        if ($ids === []) {
            return;
        }
        sort($ids, SORT_NUMERIC);
        $wpdb = $this->wpdb;
        foreach ($ids as $id) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin-owned smatch_suppliers transactional lock
            $wpdb->get_row(
                $wpdb->prepare(
                    'SELECT id FROM %i WHERE id = %d FOR UPDATE',
                    $this->table,
                    $id
                ),
                'ARRAY_A'
            );
        }
    }

    public function findOrCreate(
        string $supplierCode,
        string $supplierCodeNorm,
        string $name,
        string $defaultCurrency,
        string $utcNow
    ): int {
        $existing = $this->findByCodeNorm($supplierCodeNorm);
        if ($existing !== null) {
            return (int) $existing['id'];
        }

        $wpdb = $this->wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin-owned smatch_suppliers table insert
        $inserted = $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO %i
                 (supplier_code, supplier_code_norm, name, default_currency, status, created_at, updated_at)
                 VALUES (%s, %s, %s, %s, %s, %s, %s)',
                $this->table,
                $supplierCode,
                $supplierCodeNorm,
                $name,
                $defaultCurrency,
                'ACTIVE',
                $utcNow,
                $utcNow
            )
        );

        if ($inserted === false) {
            $retry = $this->findByCodeNorm($supplierCodeNorm);
            if ($retry !== null) {
                return (int) $retry['id'];
            }
            throw new RuntimeException('Failed to create supplier: ' . esc_html((string) $wpdb->last_error));
        }

        return (int) $wpdb->insert_id;
    }

    public function listAll(int $limit = 100): array
    {
        $wpdb = $this->wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin-owned smatch_suppliers table listing
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT id, supplier_code, supplier_code_norm, name, default_currency, status, created_at
                 FROM %i
                 ORDER BY supplier_code_norm ASC
                 LIMIT %d',
                $this->table,
                $limit
            ),
            'ARRAY_A'
        );
        return is_array($rows) ? $rows : [];
    }

    /**
     * Permanently remove ONLY the seeded SUP-SAMPLE supplier and its child records.
     * Must be executed inside an active DbTransaction.
     *
     * @return array<string, mixed>
     */
    public function deleteSampleSupplierData(): array
    {
        $wpdb = $this->wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom plugin-owned smatch_suppliers sample lock
        $sample = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT id, supplier_code_norm
                 FROM %i
                 WHERE supplier_code_norm = %s
                 LIMIT 1
                 FOR UPDATE',
                $this->table,
                'SUP-SAMPLE'
            ),
            'ARRAY_A'
        );

        if (!is_array($sample) || (string) $sample['supplier_code_norm'] !== 'SUP-SAMPLE') {
            return ['removed' => false, 'po_removed' => 0, 'receipt_removed' => 0, 'invoice_removed' => 0];
        }

        $sampleId = (int) $sample['id'];

        // smatch_allocation has no supplier_id column; delete via JOIN through smatch_match_run first.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Authorized sample allocation teardown scoped to SUP-SAMPLE
        $allocRes = $wpdb->query(
            $wpdb->prepare(
                'DELETE a FROM %i a INNER JOIN %i mr ON mr.id = a.match_run_id WHERE mr.supplier_id = %d',
                $this->prefix . 'allocation',
                $this->prefix . 'match_run',
                $sampleId
            )
        );
        if ($allocRes === false) {
            throw new RuntimeException('Failed to remove sample allocations: ' . esc_html((string) $wpdb->last_error));
        }

        $childTables = [
            'match_run' => $this->prefix . 'match_run',
            'invoice_line' => $this->prefix . 'invoice_line',
            'invoice' => $this->prefix . 'invoice',
            'receipt' => $this->prefix . 'receipt',
            'po_line' => $this->prefix . 'po_line',
            'po' => $this->prefix . 'po',
        ];

        $deletedCounts = [];
        foreach ($childTables as $key => $table) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Authorized sample data teardown scoped to SUP-SAMPLE
            $res = $wpdb->query(
                $wpdb->prepare(
                    'DELETE FROM %i WHERE supplier_id = %d',
                    $table,
                    $sampleId
                )
            );
            if ($res === false) {
                throw new RuntimeException(
                    sprintf(
                        'Failed to remove sample %s records: %s',
                        esc_html((string) $key),
                        esc_html((string) $wpdb->last_error)
                    )
                );
            }
            $deletedCounts[$key] = is_int($res) ? $res : 0;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Authorized sample supplier deletion scoped to SUP-SAMPLE
        $supRes = $wpdb->query(
            $wpdb->prepare(
                'DELETE FROM %i WHERE id = %d AND supplier_code_norm = %s',
                $this->table,
                $sampleId,
                'SUP-SAMPLE'
            )
        );
        if ($supRes === false) {
            throw new RuntimeException('Failed to remove sample supplier record: ' . esc_html((string) $wpdb->last_error));
        }

        return [
            'removed' => true,
            'po_removed' => $deletedCounts['po'],
            'receipt_removed' => $deletedCounts['receipt'],
            'invoice_removed' => $deletedCounts['invoice'],
        ];
    }
}
