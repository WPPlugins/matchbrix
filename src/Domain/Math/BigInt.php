<?php

declare(strict_types=1);

namespace SupplierMatch\Domain\Math;

use InvalidArgumentException;

/**
 * Pure-PHP immutable arbitrary-precision signed integer.
 *
 * Operates exclusively on canonical base-10 digit strings with zero float
 * arithmetic and zero required PHP math extensions (works even without bcmath/gmp).
 */
final class BigInt
{
    /** @var int -1, 0, or 1 */
    private $sign;

    /** @var string Non-negative base-10 digits without leading zeros ('0' when zero) */
    private $digits;

    private function __construct(int $sign, string $digits)
    {
        if ($digits === '0' || $digits === '') {
            $this->sign = 0;
            $this->digits = '0';
        } else {
            $this->sign = $sign < 0 ? -1 : 1;
            $this->digits = $digits;
        }
    }

    public static function zero(): self
    {
        return new self(0, '0');
    }

    public static function one(): self
    {
        return new self(1, '1');
    }

    public static function fromInt(int $value): self
    {
        return self::fromString((string) $value);
    }

    public static function fromString(string $raw): self
    {
        if (!preg_match('/^(-?)(\d+)$/', $raw, $m)) {
            throw new InvalidArgumentException('Invalid BigInt string');
        }
        $digits = ltrim($m[2], '0');
        if ($digits === '') {
            return self::zero();
        }
        $sign = $m[1] === '-' ? -1 : 1;
        return new self($sign, $digits);
    }

    public static function pow10(int $exponent): self
    {
        if ($exponent < 0) {
            throw new InvalidArgumentException('Negative exponent for pow10');
        }
        if ($exponent === 0) {
            return self::one();
        }
        return new self(1, '1' . str_repeat('0', $exponent));
    }

    public function isZero(): bool
    {
        return $this->sign === 0;
    }

    public function isPositive(): bool
    {
        return $this->sign > 0;
    }

    public function isNegative(): bool
    {
        return $this->sign < 0;
    }

    public function sign(): int
    {
        return $this->sign;
    }

    public function abs(): self
    {
        return $this->sign < 0 ? new self(1, $this->digits) : $this;
    }

    public function negate(): self
    {
        return $this->sign === 0 ? $this : new self(-$this->sign, $this->digits);
    }

    public function toString(): string
    {
        return ($this->sign < 0 ? '-' : '') . $this->digits;
    }

    public function toInt(): int
    {
        $s = $this->toString();
        $minStr = (string) PHP_INT_MIN;
        $maxStr = (string) PHP_INT_MAX;
        if ($this->sign >= 0) {
            if (self::cmpAbsDigits($this->digits, $maxStr) > 0) {
                throw new InvalidArgumentException('BigInt exceeds PHP_INT_MAX');
            }
            return (int) $s;
        }
        $minAbs = substr($minStr, 1);
        if (self::cmpAbsDigits($this->digits, $minAbs) > 0) {
            throw new InvalidArgumentException('BigInt below PHP_INT_MIN');
        }
        return (int) $s;
    }

    public function equals(self $other): bool
    {
        return $this->sign === $other->sign && $this->digits === $other->digits;
    }

    public function compare(self $other): int
    {
        if ($this->sign !== $other->sign) {
            return $this->sign < $other->sign ? -1 : 1;
        }
        if ($this->sign === 0) {
            return 0;
        }
        $cmp = self::cmpAbsDigits($this->digits, $other->digits);
        return $this->sign > 0 ? $cmp : -$cmp;
    }

    public function add(self $other): self
    {
        if ($this->sign === 0) {
            return $other;
        }
        if ($other->sign === 0) {
            return $this;
        }
        if ($this->sign === $other->sign) {
            return new self($this->sign, self::addAbsDigits($this->digits, $other->digits));
        }
        $cmp = self::cmpAbsDigits($this->digits, $other->digits);
        if ($cmp === 0) {
            return self::zero();
        }
        if ($cmp > 0) {
            return new self($this->sign, self::subAbsDigits($this->digits, $other->digits));
        }
        return new self($other->sign, self::subAbsDigits($other->digits, $this->digits));
    }

    public function sub(self $other): self
    {
        return $this->add($other->negate());
    }

    public function mul(self $other): self
    {
        if ($this->sign === 0 || $other->sign === 0) {
            return self::zero();
        }
        $sign = $this->sign * $other->sign;
        if ($this->digits === '1') {
            return new self($sign, $other->digits);
        }
        if ($other->digits === '1') {
            return new self($sign, $this->digits);
        }
        return new self($sign, self::mulAbsDigits($this->digits, $other->digits));
    }

    /**
     * Truncated Euclidean/truncating divmod: returns [quotient, remainder]
     * where $a = q * $b + r and sign(r) follows sign($a) (like PHP/C for non-negative).
     *
     * @return array{0: BigInt, 1: BigInt}
     */
    public function divMod(self $divisor): array
    {
        if ($divisor->sign === 0) {
            throw new InvalidArgumentException('Division by zero');
        }
        if ($this->sign === 0) {
            return [self::zero(), self::zero()];
        }
        [$qDigits, $rDigits] = self::divModAbsDigits($this->digits, $divisor->digits);
        $qSign = $this->sign * $divisor->sign;
        $q = new self($qSign, $qDigits);
        $r = new self($this->sign, $rDigits);
        return [$q, $r];
    }

    public function gcd(self $other): self
    {
        $a = $this->abs();
        $b = $other->abs();
        while (!$b->isZero()) {
            [, $rem] = $a->divMod($b);
            $a = $b;
            $b = $rem;
        }
        return $a;
    }

    private static function cmpAbsDigits(string $a, string $b): int
    {
        $la = strlen($a);
        $lb = strlen($b);
        if ($la !== $lb) {
            return $la < $lb ? -1 : 1;
        }
        if ($a === $b) {
            return 0;
        }
        return $a < $b ? -1 : 1;
    }

    private static function addAbsDigits(string $a, string $b): string
    {
        $i = strlen($a) - 1;
        $j = strlen($b) - 1;
        $carry = 0;
        $res = '';
        while ($i >= 0 || $j >= 0 || $carry > 0) {
            $da = $i >= 0 ? (int) $a[$i] : 0;
            $db = $j >= 0 ? (int) $b[$j] : 0;
            $sum = $da + $db + $carry;
            $res .= (string) ($sum % 10);
            $carry = intdiv($sum, 10);
            $i--;
            $j--;
        }
        return strrev($res);
    }

    /** Assumes $a >= $b (non-negative). */
    private static function subAbsDigits(string $a, string $b): string
    {
        $i = strlen($a) - 1;
        $j = strlen($b) - 1;
        $borrow = 0;
        $res = '';
        while ($i >= 0) {
            $da = (int) $a[$i] - $borrow;
            $db = $j >= 0 ? (int) $b[$j] : 0;
            if ($da < $db) {
                $da += 10;
                $borrow = 1;
            } else {
                $borrow = 0;
            }
            $res .= (string) ($da - $db);
            $i--;
            $j--;
        }
        $trimmed = ltrim(strrev($res), '0');
        return $trimmed === '' ? '0' : $trimmed;
    }

    private static function mulAbsDigits(string $a, string $b): string
    {
        $la = strlen($a);
        $lb = strlen($b);
        $pos = array_fill(0, $la + $lb, 0);
        for ($i = $la - 1; $i >= 0; $i--) {
            $da = (int) $a[$i];
            for ($j = $lb - 1; $j >= 0; $j--) {
                $p1 = $i + $j;
                $p2 = $p1 + 1;
                $sum = ($da * (int) $b[$j]) + $pos[$p2];
                $pos[$p2] = $sum % 10;
                $pos[$p1] += intdiv($sum, 10);
            }
        }
        $out = '';
        foreach ($pos as $digit) {
            if ($out === '' && $digit === 0) {
                continue;
            }
            $out .= (string) $digit;
        }
        return $out === '' ? '0' : $out;
    }

    /**
     * Long division over non-negative digit strings.
     *
     * @return array{0: string, 1: string} [quotient, remainder]
     */
    private static function divModAbsDigits(string $a, string $b): array
    {
        $cmp = self::cmpAbsDigits($a, $b);
        if ($cmp < 0) {
            return ['0', $a];
        }
        if ($cmp === 0) {
            return ['1', '0'];
        }
        if ($b === '1') {
            return [$a, '0'];
        }

        // Fast path when divisor fits well inside 32-bit int (e.g. <= 10^9) so PHP integer division stays exact
        if (strlen($b) <= 8) {
            $div = (int) $b;
            $rem = 0;
            $q = '';
            $len = strlen($a);
            for ($i = 0; $i < $len; $i++) {
                $cur = $rem * 10 + (int) $a[$i];
                $digit = intdiv($cur, $div);
                $rem = $cur % $div;
                if ($q !== '' || $digit !== 0) {
                    $q .= (string) $digit;
                }
            }
            return [$q === '' ? '0' : $q, (string) $rem];
        }

        // General arbitrary-precision base-10 long division
        $len = strlen($a);
        $rem = '0';
        $q = '';
        for ($i = 0; $i < $len; $i++) {
            $rem = $rem === '0' ? $a[$i] : ($rem . $a[$i]);
            $rem = ltrim($rem, '0');
            if ($rem === '') {
                $rem = '0';
            }
            $digit = 0;
            if (self::cmpAbsDigits($rem, $b) >= 0) {
                // Binary search quotient digit 1..9
                $lo = 1;
                $hi = 9;
                while ($lo <= $hi) {
                    $mid = intdiv($lo + $hi, 2);
                    $prod = self::mulAbsDigits($b, (string) $mid);
                    $c = self::cmpAbsDigits($prod, $rem);
                    if ($c === 0) {
                        $digit = $mid;
                        break;
                    }
                    if ($c < 0) {
                        $digit = $mid;
                        $lo = $mid + 1;
                    } else {
                        $hi = $mid - 1;
                    }
                }
                if ($digit > 0) {
                    $rem = self::subAbsDigits($rem, self::mulAbsDigits($b, (string) $digit));
                }
            }
            if ($q !== '' || $digit !== 0) {
                $q .= (string) $digit;
            }
        }
        return [$q === '' ? '0' : $q, $rem === '' ? '0' : $rem];
    }
}
