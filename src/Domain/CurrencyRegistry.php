<?php

declare(strict_types=1);

namespace SupplierMatch\Domain;

use SupplierMatch\Domain\Exception\InvalidInputException;
use SupplierMatch\Domain\Math\BigInt;
use SupplierMatch\Domain\Math\Rational;

/**
 * ISO 4217 minor-unit scale registry and exact monetary minor-unit parser.
 */
final class CurrencyRegistry
{
    /** @var array<string, int> */
    private const SCALES = [
        // 0-decimal currencies
        'BIF' => 0,
        'CLP' => 0,
        'DJF' => 0,
        'GNF' => 0,
        'ISK' => 0,
        'JPY' => 0,
        'KMF' => 0,
        'KRW' => 0,
        'MGA' => 0,
        'PYG' => 0,
        'RWF' => 0,
        'UGX' => 0,
        'VND' => 0,
        'VUV' => 0,
        'XAF' => 0,
        'XOF' => 0,
        'XPF' => 0,
        // 2-decimal currencies
        'AED' => 2,
        'AUD' => 2,
        'BRL' => 2,
        'CAD' => 2,
        'CHF' => 2,
        'CNY' => 2,
        'CZK' => 2,
        'DKK' => 2,
        'EUR' => 2,
        'GBP' => 2,
        'HKD' => 2,
        'HUF' => 2,
        'IDR' => 2,
        'ILS' => 2,
        'INR' => 2,
        'MXN' => 2,
        'MYR' => 2,
        'NOK' => 2,
        'NZD' => 2,
        'PHP' => 2,
        'PLN' => 2,
        'QAR' => 2,
        'RON' => 2,
        'SAR' => 2,
        'SEK' => 2,
        'SGD' => 2,
        'THB' => 2,
        'TRY' => 2,
        'TWD' => 2,
        'USD' => 2,
        'ZAR' => 2,
        // 3-decimal currencies
        'BHD' => 3,
        'IQD' => 3,
        'JOD' => 3,
        'KWD' => 3,
        'LYD' => 3,
        'OMR' => 3,
        'TND' => 3,
    ];

    public static function validateAndScale(string $rawCode, int $rowNo = 0): array
    {
        $code = ReferenceNormalizer::normalize($rawCode, $rowNo, 'currency', false, 3);
        if (!isset(self::SCALES[$code])) {
            throw new InvalidInputException(
                'INVALID_CURRENCY',
                'Unsupported ISO 4217 currency code',
                (int) $rowNo,
                'currency'
            );
        }
        return [$code, self::SCALES[$code]];
    }

    public static function scaleFor(string $currencyCode): int
    {
        $norm = ReferenceNormalizer::normalize($currencyCode, 0, 'currency', false, 3);
        if (!isset(self::SCALES[$norm])) {
            throw new InvalidInputException(
                'INVALID_CURRENCY',
                'Unsupported ISO 4217 currency code',
                0,
                'currency'
            );
        }
        return self::SCALES[$norm];
    }

    public static function parseMinorAmount(string $raw, int $scale, int $rowNo = 0, string $fieldName = ''): BigInt
    {
        $frac = Rational::fromDecimalString($raw, $rowNo, $fieldName);
        if ($frac->isNegative()) {
            throw new InvalidInputException(
                'NEGATIVE_AMOUNT',
                'Negative monetary amount is not allowed',
                (int) $rowNo
            );
        }
        $scaled = $frac->mul(Rational::fromBigInt(BigInt::pow10($scale)));
        if (!$scaled->isInteger()) {
            throw new InvalidInputException(
                'INVALID_CURRENCY_PRECISION',
                'Monetary amount exceeds allowed decimal places',
                (int) $rowNo
            );
        }
        return $scaled->getNumerator();
    }
}
