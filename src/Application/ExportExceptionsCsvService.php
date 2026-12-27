<?php

declare(strict_types=1);

namespace SupplierMatch\Application;

if (!defined('ABSPATH')) {
    exit;
}

use SupplierMatch\Domain\CurrencyRegistry;
use SupplierMatch\Domain\Math\BigInt;
use SupplierMatch\Domain\Math\Rational;
use SupplierMatch\Infrastructure\Csv\FormulaSafeCsvExporter;
use SupplierMatch\Infrastructure\Database\MatchRunRepository;
use Throwable;

/**
 * Exports held invoice discrepancy evidence using CWE-1236 formula neutralization
 * and human-readable currency decimals.
 */
final class ExportExceptionsCsvService
{
    /** @var MatchRunRepository */
    private $matchRuns;

    /** @var FormulaSafeCsvExporter */
    private $exporter;

    public function __construct(MatchRunRepository $matchRuns, ?FormulaSafeCsvExporter $exporter = null)
    {
        $this->matchRuns = $matchRuns;
        $this->exporter = $exporter !== null ? $exporter : new FormulaSafeCsvExporter();
    }

    public function generateCsvBytes(int $limit = 500): string
    {
        $rows = $this->matchRuns->listHeldExceptions($limit);
        $headers = [
            'match_run_id',
            'supplier_code',
            'supplier_name',
            'invoice_ref',
            'invoice_date',
            'currency',
            'billed_subtotal_amount',
            'expected_subtotal_amount',
            'net_rounding_delta_amount',
            'total_amount',
            'blocking_codes',
            'info_codes',
            'evaluated_at_utc',
        ];

        $numericColumns = [
            'match_run_id',
            'billed_subtotal_amount',
            'expected_subtotal_amount',
            'net_rounding_delta_amount',
            'total_amount',
        ];

        $exportRows = [];
        foreach ($rows as $row) {
            $currency = (string) $row['currency'];
            try {
                $scale = CurrencyRegistry::scaleFor($currency);
            } catch (Throwable $exc) {
                $scale = 2;
            }

            $evidence = json_decode((string) $row['evidence_json'], true);
            $blocking = is_array($evidence) && isset($evidence['blocking_codes']) && is_array($evidence['blocking_codes'])
                ? implode('; ', $evidence['blocking_codes'])
                : '';
            $info = is_array($evidence) && isset($evidence['info_codes']) && is_array($evidence['info_codes'])
                ? implode('; ', $evidence['info_codes'])
                : '';

            if (is_array($evidence) && isset($evidence['invoice_subtotal_minor'])) {
                $billedSub = Rational::formatMinorInteger(BigInt::fromInt((int) $evidence['invoice_subtotal_minor']), $scale);
            } else {
                $billedSub = $this->safeFormatDecimal((string) $row['subtotal_amount'], $scale);
            }

            if (is_array($evidence) && array_key_exists('expected_invoice_net_minor', $evidence)) {
                if ($evidence['expected_invoice_net_minor'] === null) {
                    $expectedSub = '';
                    $netDelta = '';
                } else {
                    $expectedSub = Rational::formatMinorInteger(BigInt::fromInt((int) $evidence['expected_invoice_net_minor']), $scale);
                    $deltaMinor = isset($evidence['header_vs_expected_net_delta_minor'])
                        ? (int) $evidence['header_vs_expected_net_delta_minor']
                        : (int) $row['net_rounding_delta_minor'];
                    $netDelta = Rational::formatMinorInteger(BigInt::fromInt($deltaMinor), $scale);
                }
            } else {
                $expectedSub = '';
                $netDelta = Rational::formatMinorInteger(BigInt::fromInt((int) $row['net_rounding_delta_minor']), $scale);
            }

            $exportRows[] = [
                'match_run_id' => (string) $row['match_run_id'],
                'supplier_code' => (string) $row['supplier_code'],
                'supplier_name' => (string) $row['supplier_name'],
                'invoice_ref' => (string) $row['invoice_ref'],
                'invoice_date' => (string) $row['invoice_date'],
                'currency' => $currency,
                'billed_subtotal_amount' => $billedSub,
                'expected_subtotal_amount' => $expectedSub,
                'net_rounding_delta_amount' => $netDelta,
                'total_amount' => $this->safeFormatDecimal((string) $row['total_amount'], $scale),
                'blocking_codes' => $blocking,
                'info_codes' => $info,
                'evaluated_at_utc' => (string) $row['created_at'],
            ];
        }

        return $this->exporter->export($headers, $exportRows, $numericColumns, true);
    }

    private function safeFormatDecimal(string $rawDecimal, int $scale): string
    {
        try {
            return Rational::fromDecimalString($rawDecimal)->formatFixed($scale);
        } catch (Throwable $exc) {
            return $rawDecimal;
        }
    }
}
