<?php

declare(strict_types=1);

namespace SupplierMatch\Domain;

use Normalizer;
use SupplierMatch\Domain\Exception\InvalidInputException;

/**
 * Conservative reference normalizer per docs/rules.md section 3.1.
 *
 * Preserves hyphens, slashes, underscores, dots, and leading zeros while
 * rejecting control/zero-width characters and folding ASCII a-z -> A-Z.
 */
final class ReferenceNormalizer
{
    public static function normalize(
        string $raw,
        int $rowNo = 0,
        string $fieldName = '',
        bool $allowEmpty = false,
        int $maxLen = 64
    ): string {
        if (!self::isValidUtf8($raw)) {
            throw new InvalidInputException(
                'INVALID_UTF8',
                'Invalid UTF-8 encoding',
                (int) $rowNo
            );
        }

        $nfc = $raw;
        if (class_exists('Normalizer')) {
            $normalized = Normalizer::normalize($raw, Normalizer::FORM_C);
            if ($normalized !== false) {
                $nfc = $normalized;
            }
        }

        // Reject ASCII control chars (0x00-0x1F, 0x7F) and zero-width invisible codepoints
        if (preg_match('/[\x00-\x1F\x7F]|\x{200B}|\x{200C}|\x{200D}|\x{FEFF}/u', $nfc) === 1) {
            throw new InvalidInputException(
                'CONTROL_CHAR_IN_FIELD',
                'Disallowed control or zero-width character in field',
                (int) $rowNo
            );
        }

        // Collapse Unicode whitespace separators to a single ASCII space and trim
        $collapsed = preg_replace('/[\p{Z}\s]+/u', ' ', $nfc);
        if ($collapsed === null) {
            throw new InvalidInputException('INVALID_UTF8', 'Regex failure on UTF-8 input', (int) $rowNo);
        }
        $trimmed = trim($collapsed, ' ');

        // Locale-independent ASCII case folding
        $folded = strtr($trimmed, 'abcdefghijklmnopqrstuvwxyz', 'ABCDEFGHIJKLMNOPQRSTUVWXYZ');

        if (!$allowEmpty && $folded === '') {
            throw new InvalidInputException(
                'INVALID_CSV_HEADERS',
                'Missing required field value',
                (int) $rowNo
            );
        }

        if (self::utf8Length($folded) > $maxLen) {
            throw new InvalidInputException(
                'INVALID_INPUT',
                'Field exceeds maximum allowed length',
                (int) $rowNo
            );
        }

        return $folded;
    }

    public static function isValidUtf8(string $bytes): bool
    {
        if (function_exists('mb_check_encoding')) {
            return mb_check_encoding($bytes, 'UTF-8');
        }
        return preg_match('//u', $bytes) === 1;
    }

    private static function utf8Length(string $text): int
    {
        if (function_exists('mb_strlen')) {
            return mb_strlen($text, 'UTF-8');
        }
        $count = preg_match_all('/./us', $text);
        return $count === false ? strlen($text) : $count;
    }
}
