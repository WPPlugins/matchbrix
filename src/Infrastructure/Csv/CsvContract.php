<?php

declare(strict_types=1);

namespace SupplierMatch\Infrastructure\Csv;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Versioned CSV contract headers and DoS safety limits per docs/csv-contract.md.
 */
final class CsvContract
{
    public const SCHEMA_VERSION = '1.0';
    public const MAX_BYTES = 5242880; // 5 MiB
    public const MAX_DATA_ROWS = 5000;

    /** @var string[] */
    public const PO_LINES_HEADERS = [
        'schema_version',
        'supplier_code',
        'supplier_name',
        'po_ref',
        'po_date',
        'currency',
        'po_line_ref',
        'sku',
        'description',
        'uom',
        'pack_factor',
        'canonical_uom',
        'qty',
        'unit_price',
    ];

    /** @var string[] */
    public const RECEIPT_EVENTS_HEADERS = [
        'schema_version',
        'supplier_code',
        'receipt_ref',
        'receipt_line_ref',
        'po_ref',
        'po_line_ref',
        'receipt_date',
        'event_type',
        'reverses_receipt_ref',
        'reverses_receipt_line_ref',
        'uom',
        'pack_factor',
        'qty',
    ];

    /** @var string[] */
    public const INVOICE_HEADERS_HEADERS = [
        'schema_version',
        'supplier_code',
        'invoice_ref',
        'invoice_date',
        'currency',
        'subtotal_amount',
        'tax_amount',
        'shipping_amount',
        'total_amount',
    ];

    /** @var string[] */
    public const INVOICE_LINES_HEADERS = [
        'schema_version',
        'supplier_code',
        'invoice_ref',
        'invoice_line_ref',
        'po_ref',
        'po_line_ref',
        'sku',
        'uom',
        'pack_factor',
        'qty',
        'unit_price',
        'line_amount',
    ];
}
