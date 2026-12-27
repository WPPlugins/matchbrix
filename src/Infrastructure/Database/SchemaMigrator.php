<?php

declare(strict_types=1);

namespace SupplierMatch\Infrastructure\Database;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Idempotent dbDelta() schema migrator for the 8 plugin-owned smatch_* InnoDB tables.
 */
final class SchemaMigrator
{
    public const DB_VERSION = '1.0.0';
    public const SCHEMA_VERSION = self::DB_VERSION;
    public const VERSION_OPTION = 'smatch_db_version';

    /** @var object $wpdb WordPress wpdb instance (or test double) */
    private $wpdb;

    public function __construct($wpdb)
    {
        $this->wpdb = $wpdb;
    }

    /**
     * @return array<string, string>
     */
    public function getTableNames(): array
    {
        $prefix = $this->wpdb->prefix . 'smatch_';
        return [
            'suppliers' => $prefix . 'suppliers',
            'po' => $prefix . 'po',
            'po_line' => $prefix . 'po_line',
            'receipt' => $prefix . 'receipt',
            'invoice' => $prefix . 'invoice',
            'invoice_line' => $prefix . 'invoice_line',
            'match_run' => $prefix . 'match_run',
            'allocation' => $prefix . 'allocation',
        ];
    }

    /**
     * Build dbDelta()-compliant CREATE TABLE SQL for all 8 smatch_* tables.
     *
     * @return array<string, string>
     */
    public function getTableSqlDefinitions(): array
    {
        $tables = $this->getTableNames();
        $charsetCollate = method_exists($this->wpdb, 'get_charset_collate')
            ? $this->wpdb->get_charset_collate()
            : 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';

        return [
            'suppliers' => "CREATE TABLE {$tables['suppliers']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  supplier_code varchar(64) NOT NULL,
  supplier_code_norm varchar(64) NOT NULL,
  name varchar(191) NOT NULL,
  default_currency char(3) NOT NULL DEFAULT 'USD',
  status varchar(20) NOT NULL DEFAULT 'ACTIVE',
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY uq_supplier_code_norm (supplier_code_norm),
  KEY idx_supplier_status (status)
) ENGINE=InnoDB {$charsetCollate};",

            'po' => "CREATE TABLE {$tables['po']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  supplier_id bigint(20) unsigned NOT NULL,
  po_ref varchar(64) NOT NULL,
  po_ref_norm varchar(64) NOT NULL,
  po_date date NOT NULL,
  currency char(3) NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'OPEN',
  source_batch_hash binary(32) NULL DEFAULT NULL,
  notes varchar(255) NULL DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY uq_supplier_po_ref (supplier_id, po_ref_norm),
  KEY idx_po_date (po_date),
  KEY idx_po_status (status)
) ENGINE=InnoDB {$charsetCollate};",

            'po_line' => "CREATE TABLE {$tables['po_line']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  po_id bigint(20) unsigned NOT NULL,
  supplier_id bigint(20) unsigned NOT NULL,
  po_line_ref varchar(64) NOT NULL,
  po_line_ref_norm varchar(64) NOT NULL,
  sku varchar(100) NOT NULL DEFAULT '',
  sku_norm varchar(100) NOT NULL DEFAULT '',
  description varchar(255) NOT NULL DEFAULT '',
  ordered_uom varchar(16) NOT NULL DEFAULT 'EA',
  canonical_uom varchar(16) NOT NULL DEFAULT 'EA',
  pack_factor decimal(18,6) NOT NULL DEFAULT 1.000000,
  qty_ordered_uom decimal(18,6) NOT NULL,
  qty_ordered_canonical decimal(18,6) NOT NULL,
  unit_price_ordered decimal(20,6) NOT NULL,
  line_amount_ordered decimal(20,6) NOT NULL,
  source_row_hash binary(32) NOT NULL,
  source_file varchar(191) NOT NULL DEFAULT '',
  source_row_no bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY uq_po_line_ref (po_id, po_line_ref_norm),
  KEY idx_po_line_supplier_sku (supplier_id, sku_norm),
  KEY idx_po_line_po_sku (po_id, sku_norm)
) ENGINE=InnoDB {$charsetCollate};",

            'receipt' => "CREATE TABLE {$tables['receipt']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  supplier_id bigint(20) unsigned NOT NULL,
  po_id bigint(20) unsigned NOT NULL,
  po_line_id bigint(20) unsigned NOT NULL,
  receipt_ref varchar(64) NOT NULL,
  receipt_ref_norm varchar(64) NOT NULL,
  receipt_line_ref varchar(64) NOT NULL,
  receipt_line_ref_norm varchar(64) NOT NULL,
  receipt_date date NOT NULL,
  event_type varchar(16) NOT NULL,
  reverses_receipt_id bigint(20) unsigned NULL DEFAULT NULL,
  uom varchar(16) NOT NULL,
  pack_factor decimal(18,6) NOT NULL,
  qty_uom decimal(18,6) NOT NULL,
  qty_canonical decimal(18,6) NOT NULL,
  event_hash binary(32) NOT NULL,
  source_file varchar(191) NOT NULL DEFAULT '',
  source_row_no bigint(20) unsigned NOT NULL DEFAULT 0,
  recorded_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY uq_supplier_receipt_line (supplier_id, receipt_ref_norm, receipt_line_ref_norm),
  KEY idx_receipt_po_line_fifo (po_line_id, id),
  KEY idx_receipt_po (po_id, id),
  KEY idx_receipt_reverses (reverses_receipt_id),
  KEY idx_receipt_date (receipt_date)
) ENGINE=InnoDB {$charsetCollate};",

            'invoice' => "CREATE TABLE {$tables['invoice']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  supplier_id bigint(20) unsigned NOT NULL,
  invoice_ref varchar(64) NOT NULL,
  invoice_ref_norm varchar(64) NOT NULL,
  invoice_date date NOT NULL,
  currency char(3) NOT NULL,
  subtotal_amount decimal(20,6) NOT NULL,
  tax_amount decimal(20,6) NOT NULL DEFAULT 0.000000,
  shipping_amount decimal(20,6) NOT NULL DEFAULT 0.000000,
  total_amount decimal(20,6) NOT NULL,
  business_fingerprint binary(32) NOT NULL,
  fingerprint_version smallint(5) unsigned NOT NULL DEFAULT 1,
  status varchar(32) NOT NULL DEFAULT 'PENDING',
  latest_match_run_id bigint(20) unsigned NULL DEFAULT NULL,
  source_file varchar(191) NOT NULL DEFAULT '',
  source_row_no bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY uq_supplier_invoice_ref (supplier_id, invoice_ref_norm),
  KEY idx_invoice_fingerprint (supplier_id, business_fingerprint),
  KEY idx_invoice_status (status),
  KEY idx_invoice_date (invoice_date)
) ENGINE=InnoDB {$charsetCollate};",

            'invoice_line' => "CREATE TABLE {$tables['invoice_line']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  invoice_id bigint(20) unsigned NOT NULL,
  supplier_id bigint(20) unsigned NOT NULL,
  invoice_line_ref varchar(64) NOT NULL,
  invoice_line_ref_norm varchar(64) NOT NULL,
  po_ref varchar(64) NOT NULL,
  po_ref_norm varchar(64) NOT NULL,
  po_line_ref varchar(64) NOT NULL,
  po_line_ref_norm varchar(64) NOT NULL,
  po_line_id bigint(20) unsigned NULL DEFAULT NULL,
  sku varchar(100) NOT NULL DEFAULT '',
  sku_norm varchar(100) NOT NULL DEFAULT '',
  uom varchar(16) NOT NULL DEFAULT 'EA',
  pack_factor decimal(18,6) NOT NULL DEFAULT 1.000000,
  qty_uom decimal(18,6) NOT NULL,
  qty_canonical decimal(18,6) NOT NULL,
  unit_price_uom decimal(20,6) NOT NULL,
  line_amount decimal(20,6) NOT NULL,
  source_row_hash binary(32) NOT NULL,
  source_file varchar(191) NOT NULL DEFAULT '',
  source_row_no bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY uq_invoice_line_ref (invoice_id, invoice_line_ref_norm),
  KEY idx_inv_line_po_line (po_line_id),
  KEY idx_inv_line_po_ref (supplier_id, po_ref_norm, po_line_ref_norm)
) ENGINE=InnoDB {$charsetCollate};",

            'match_run' => "CREATE TABLE {$tables['match_run']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  invoice_id bigint(20) unsigned NOT NULL,
  supplier_id bigint(20) unsigned NOT NULL,
  rules_version varchar(16) NOT NULL,
  outcome varchar(32) NOT NULL,
  currency char(3) NOT NULL,
  minor_unit_scale tinyint(3) unsigned NOT NULL,
  invoice_subtotal_minor bigint(20) NOT NULL,
  expected_subtotal_minor bigint(20) NOT NULL,
  net_rounding_delta_minor bigint(20) NOT NULL,
  evidence_json longtext NOT NULL,
  input_snapshot_hash binary(32) NOT NULL,
  triggered_by_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY idx_match_run_invoice (invoice_id, id),
  KEY idx_match_run_outcome (outcome, created_at),
  KEY idx_match_run_supplier (supplier_id, created_at)
) ENGINE=InnoDB {$charsetCollate};",

            'allocation' => "CREATE TABLE {$tables['allocation']} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  match_run_id bigint(20) unsigned NOT NULL,
  invoice_id bigint(20) unsigned NOT NULL,
  invoice_line_id bigint(20) unsigned NOT NULL,
  po_id bigint(20) unsigned NOT NULL,
  po_line_id bigint(20) unsigned NOT NULL,
  receipt_id bigint(20) unsigned NOT NULL,
  qty_allocated_canonical decimal(18,6) NOT NULL,
  amount_allocated decimal(20,6) NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY uq_match_inv_line_receipt (match_run_id, invoice_line_id, receipt_id),
  KEY idx_alloc_receipt (receipt_id),
  KEY idx_alloc_po_line (po_line_id, receipt_id),
  KEY idx_alloc_invoice (invoice_id)
) ENGINE=InnoDB {$charsetCollate};",
        ];
    }

    public function isInnoDbAvailable(): bool
    {
        $wpdb = $this->wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- InnoDB engine preflight check
        $rows = $wpdb->get_results('SHOW ENGINES', 'ARRAY_A');
        if (!is_array($rows)) {
            return false;
        }
        foreach ($rows as $row) {
            if (
                isset($row['Engine'], $row['Support'])
                && strtoupper((string) $row['Engine']) === 'INNODB'
                && in_array(strtoupper((string) $row['Support']), ['YES', 'DEFAULT'], true)
            ) {
                return true;
            }
        }
        return false;
    }

    public function migrate(): bool
    {
        $wpdb = $this->wpdb;
        if (!function_exists('dbDelta') && defined('ABSPATH')) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        }

        if (property_exists($wpdb, 'last_error')) {
            $wpdb->last_error = '';
        }

        $definitions = $this->getTableSqlDefinitions();
        foreach ($definitions as $sql) {
            if (function_exists('dbDelta')) {
                dbDelta($sql);
            }
            if (isset($wpdb->last_error) && (string) $wpdb->last_error !== '') {
                return false;
            }
        }

        foreach ($this->getTableNames() as $tableName) {
            $like = method_exists($wpdb, 'esc_like')
                ? $wpdb->esc_like($tableName)
                : addcslashes($tableName, '\\%_');
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verifying plugin-owned smatch_* table creation after dbDelta
            $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $like));
            if (isset($wpdb->last_error) && (string) $wpdb->last_error !== '') {
                return false;
            }
            if (!is_string($found) || strtolower($found) !== strtolower($tableName)) {
                return false;
            }
        }

        if (function_exists('update_option')) {
            update_option(self::VERSION_OPTION, self::DB_VERSION, false);
        }

        return true;
    }

    public function maybeUpgrade(): bool
    {
        if (function_exists('get_option') && get_option(self::VERSION_OPTION, '') === self::DB_VERSION) {
            return true;
        }
        if (!$this->isInnoDbAvailable()) {
            return false;
        }
        return $this->migrate();
    }

    public function dropAllTables(): void
    {
        $wpdb = $this->wpdb;
        $tables = $this->getTableNames();
        $dropOrder = [
            $tables['allocation'],
            $tables['match_run'],
            $tables['invoice_line'],
            $tables['invoice'],
            $tables['receipt'],
            $tables['po_line'],
            $tables['po'],
            $tables['suppliers'],
        ];
        foreach ($dropOrder as $tableName) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned smatch_* table teardown on authorized opt-in uninstall
            $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $tableName));
        }
    }
}
