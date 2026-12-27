<?php

declare(strict_types=1);

namespace SupplierMatch\Infrastructure\Csv;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * CWE-1236 formula-safe RFC 4180 CSV exporter per docs/csv-contract.md section 6.
 */
final class FormulaSafeCsvExporter
{
    public function sanitizeCell(string $value, bool $isNumericColumn = false): string
    {
        $cleaned = str_replace("\x00", '', $value);
        if ($isNumericColumn && preg_match('/^-?\d+(?:\.\d{1,6})?$/', $cleaned) === 1) {
            return $cleaned;
        }

        $cleaned = str_replace(["\r", "\n"], [' ', ' '], $cleaned);
        $trimmed = preg_replace('/^[\p{Z}\s]+/u', '', $cleaned);
        if ($trimmed === null) {
            $trimmed = ltrim($cleaned);
        }

        if (self::startsWithFormulaTrigger($cleaned) || self::startsWithFormulaTrigger($trimmed)) {
            return "'" . $cleaned;
        }

        return $cleaned;
    }

    /**
     * @param string[] $headers
     * @param array<int, array<string, string>> $rows
     * @param string[] $numericColumns
     */
    public function export(array $headers, array $rows, array $numericColumns = [], bool $includeBom = false): string
    {
        $numericLookup = array_flip($numericColumns);
        $lines = [$this->formatCsvLine($headers)];

        foreach ($rows as $row) {
            $cells = [];
            foreach ($headers as $col) {
                $raw = isset($row[$col]) ? (string) $row[$col] : '';
                $cells[] = $this->sanitizeCell($raw, isset($numericLookup[$col]));
            }
            $lines[] = $this->formatCsvLine($cells);
        }

        $contents = implode('', $lines);

        return $includeBom ? ("\xEF\xBB\xBF" . $contents) : $contents;
    }

    /**
     * @param string[] $fields
     */
    private function formatCsvLine(array $fields): string
    {
        $encoded = [];
        foreach ($fields as $field) {
            $needsQuote = strpbrk($field, ",\"\r\n") !== false;
            if ($needsQuote) {
                $encoded[] = '"' . str_replace('"', '""', $field) . '"';
            } else {
                $encoded[] = $field;
            }
        }
        return implode(',', $encoded) . "\r\n";
    }

    private static function startsWithFormulaTrigger(string $value): bool
    {
        if ($value === '') {
            return false;
        }
        $first = $value[0];
        return $first === '='
            || $first === '+'
            || $first === '-'
            || $first === '@'
            || $first === "\t"
            || $first === "\r";
    }
}
