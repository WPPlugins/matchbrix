<?php

declare(strict_types=1);

namespace SupplierMatch\Domain;

use SupplierMatch\Domain\Math\BigInt;
use SupplierMatch\Domain\Math\Rational;
use SupplierMatch\Domain\Model\InvoiceLine;

/**
 * Computes versioned smatch:inv-fp:v1 SHA-256 business fingerprints.
 */
final class InvoiceFingerprint
{
    public const VERSION = 1;

    /**
     * @param InvoiceLine[] $lines
     */
    public static function computeHex(
        string $supplierCodeNorm,
        string $invoiceDate,
        string $currency,
        int $scale,
        BigInt $subtotalMinor,
        BigInt $taxMinor,
        BigInt $shippingMinor,
        BigInt $totalMinor,
        array $lines
    ): string {
        $canonicalLines = [];
        foreach ($lines as $line) {
            $qtyCanonStr = $line->getQtyCanonical()->formatFixed(6);
            $unitPriceCanon = $line->getUnitPriceUom()->div($line->getPackFactor());
            $amtStr = Rational::formatMinorInteger($line->getBilledMinor(), $scale);
            $canonicalLines[] = sprintf(
                'po=%s|line=%s|qty_canon=%s|unit_price_canon=%s|amount=%s',
                $line->getPoRefNorm(),
                $line->getPoLineRefNorm(),
                $qtyCanonStr,
                $unitPriceCanon->toFractionString(),
                $amtStr
            );
        }

        sort($canonicalLines, SORT_STRING);

        $payloadParts = array_merge(
            [
                'smatch:inv-fp:v1',
                'supplier=' . $supplierCodeNorm,
                'date=' . $invoiceDate,
                'currency=' . $currency,
                'subtotal=' . Rational::formatMinorInteger($subtotalMinor, $scale),
                'tax=' . Rational::formatMinorInteger($taxMinor, $scale),
                'shipping=' . Rational::formatMinorInteger($shippingMinor, $scale),
                'total=' . Rational::formatMinorInteger($totalMinor, $scale),
                'lines=' . count($canonicalLines),
            ],
            $canonicalLines
        );

        return hash('sha256', implode("\n", $payloadParts));
    }

    public static function computeRawBytes(
        string $supplierCodeNorm,
        string $invoiceDate,
        string $currency,
        int $scale,
        BigInt $subtotalMinor,
        BigInt $taxMinor,
        BigInt $shippingMinor,
        BigInt $totalMinor,
        array $lines
    ): string {
        $hex = self::computeHex(
            $supplierCodeNorm,
            $invoiceDate,
            $currency,
            $scale,
            $subtotalMinor,
            $taxMinor,
            $shippingMinor,
            $totalMinor,
            $lines
        );
        return (string) hex2bin($hex);
    }
}
