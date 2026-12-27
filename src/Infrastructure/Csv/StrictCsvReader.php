<?php

declare(strict_types=1);

namespace SupplierMatch\Infrastructure\Csv;

if (!defined('ABSPATH')) {
    exit;
}

use SupplierMatch\Domain\Exception\InvalidInputException;
use SupplierMatch\Domain\ReferenceNormalizer;

/**
 * Strict RFC 4180 UTF-8 CSV reader enforcing byte limits, BOM stripping,
 * exact ordered headers, ragged-row rejection, and schema_version checks.
 */
final class StrictCsvReader
{
    /**
     * @param string[] $expectedHeaders
     * @return array<int, array{row_no: int, fields: array<string, string>}>
     */
    public function parseBytes(string $rawBytes, array $expectedHeaders): array
    {
        $byteLen = strlen($rawBytes);
        if ($byteLen > CsvContract::MAX_BYTES) {
            throw new InvalidInputException(
                'FILE_TOO_LARGE',
                sprintf('File size %d exceeds %s bytes', (int) $byteLen, esc_html((string) CsvContract::MAX_BYTES))
            );
        }

        // Reject UTF-16 / UTF-32 BOMs
        $bom4 = substr($rawBytes, 0, 4);
        $bom2 = substr($rawBytes, 0, 2);
        if (
            $bom4 === "\x00\x00\xFE\xFF"
            || $bom4 === "\xFF\xFE\x00\x00"
            || $bom2 === "\xFE\xFF"
            || $bom2 === "\xFF\xFE"
        ) {
            throw new InvalidInputException('INVALID_UTF8', 'Unsupported UTF-16/UTF-32 BOM');
        }

        // Strip UTF-8 BOM once if present
        if (strncmp($rawBytes, "\xEF\xBB\xBF", 3) === 0) {
            $rawBytes = substr($rawBytes, 3);
        }

        if (!ReferenceNormalizer::isValidUtf8($rawBytes)) {
            throw new InvalidInputException('INVALID_UTF8', 'Invalid UTF-8 byte sequence');
        }

        $rowsRaw = $this->parseRfc4180Rows($rawBytes);

        if ($rowsRaw === []) {
            throw new InvalidInputException('EMPTY_CSV', 'CSV has no header row');
        }

        $headers = $rowsRaw[0];
        if ($headers !== $expectedHeaders) {
            $expectedList = implode(', ', $expectedHeaders);
            throw new InvalidInputException(
                'INVALID_CSV_HEADERS',
                sprintf('CSV headers do not match contract. Expected columns: %s', esc_html($expectedList)),
                1
            );
        }

        $dataRows = array_slice($rowsRaw, 1);
        $dataCount = count($dataRows);
        if ($dataCount === 0) {
            throw new InvalidInputException('EMPTY_CSV', 'CSV contains zero data rows');
        }
        if ($dataCount > CsvContract::MAX_DATA_ROWS) {
            $limitRowNo = CsvContract::MAX_DATA_ROWS + 2;
            throw new InvalidInputException(
                'ROW_LIMIT_EXCEEDED',
                sprintf('CSV data rows %d exceed limit %s', (int) $dataCount, esc_html((string) CsvContract::MAX_DATA_ROWS)),
                (int) $limitRowNo
            );
        }

        $expectedCount = count($expectedHeaders);
        $parsed = [];
        foreach ($dataRows as $index => $row) {
            $rowNo = $index + 2;
            $actualCount = count($row);
            if ($actualCount !== $expectedCount) {
                throw new InvalidInputException(
                    'RAGGED_ROW',
                    sprintf('Expected %d columns, got %d', (int) $expectedCount, (int) $actualCount),
                    (int) $rowNo
                );
            }

            /** @var array<string, string> $record */
            $record = array_combine($expectedHeaders, $row);
            if ($record['schema_version'] !== CsvContract::SCHEMA_VERSION) {
                throw new InvalidInputException(
                    'INVALID_SCHEMA_VERSION',
                    sprintf("Unsupported schema_version '%s'", esc_html((string) $record['schema_version'])),
                    (int) $rowNo,
                    'schema_version'
                );
            }

            $parsed[] = [
                'row_no' => $rowNo,
                'fields' => $record,
            ];
        }

        return $parsed;
    }

    /**
     * Parse UTF-8 CSV bytes strictly according to RFC 4180 without filesystem/stream handles.
     *
     * @return array<int, string[]>
     */
    private function parseRfc4180Rows(string $bytes): array
    {
        $len = strlen($bytes);
        $rows = [];
        $row = [];
        $field = '';
        $inQuotes = false;
        $atFieldStart = true;
        $i = 0;

        while ($i < $len) {
            if ($inQuotes) {
                $span = strcspn($bytes, '"', $i);
                if ($span > 0) {
                    $field .= substr($bytes, $i, $span);
                    $i += $span;
                }
                if ($i >= $len) {
                    break;
                }
                if ($i + 1 < $len && $bytes[$i + 1] === '"') {
                    $field .= '"';
                    $i += 2;
                } else {
                    $inQuotes = false;
                    $i++;
                }
                continue;
            }

            $span = strcspn($bytes, ",\"\r\n", $i);
            if ($span > 0) {
                $field .= substr($bytes, $i, $span);
                $i += $span;
                $atFieldStart = false;
            }
            if ($i >= $len) {
                break;
            }

            $ch = $bytes[$i];
            if ($ch === '"') {
                if ($atFieldStart) {
                    $inQuotes = true;
                    $atFieldStart = false;
                } else {
                    $field .= '"';
                }
                $i++;
                continue;
            }

            if ($ch === ',') {
                $row[] = $field;
                $field = '';
                $atFieldStart = true;
                $i++;
                continue;
            }

            // Handle CRLF, LF, or CR line terminators
            if ($ch === "\r" && $i + 1 < $len && $bytes[$i + 1] === "\n") {
                $i += 2;
            } else {
                $i++;
            }

            if ($row === [] && $field === '' && $atFieldStart) {
                $rows[] = [];
            } else {
                $row[] = $field;
                $rows[] = $row;
            }
            $row = [];
            $field = '';
            $atFieldStart = true;
        }

        if ($inQuotes) {
            $errRowNo = count($rows) + 1;
            throw new InvalidInputException('RAGGED_ROW', 'Unclosed quoted field in CSV', (int) $errRowNo);
        }

        if ($row !== [] || $field !== '' || !$atFieldStart) {
            $row[] = $field;
            $rows[] = $row;
        }

        return $rows;
    }
}
