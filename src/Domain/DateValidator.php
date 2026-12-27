<?php

declare(strict_types=1);

namespace SupplierMatch\Domain;

use SupplierMatch\Domain\Exception\InvalidInputException;

/**
 * Strict ISO 8601 calendar date validator (YYYY-MM-DD).
 */
final class DateValidator
{
    public static function validateIsoDate(string $value, int $rowNo = 0, string $fieldName = 'date'): string
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m)) {
            throw new InvalidInputException(
                'INVALID_DATE',
                'Invalid ISO calendar date format',
                (int) $rowNo
            );
        }
        $year = (int) $m[1];
        $month = (int) $m[2];
        $day = (int) $m[3];
        if (!checkdate($month, $day, $year)) {
            throw new InvalidInputException(
                'INVALID_DATE',
                'Non-existent calendar date',
                (int) $rowNo
            );
        }
        return $value;
    }
}
