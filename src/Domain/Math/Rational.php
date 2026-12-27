<?php

declare(strict_types=1);

namespace SupplierMatch\Domain\Math;

use InvalidArgumentException;
use SupplierMatch\Domain\Exception\InvalidInputException;

/**
 * Immutable exact rational number backed by BigInt numerator / BigInt denominator.
 *
 * Strictly normalized with denominator > 0 and gcd(|numerator|, denominator) = 1.
 */
final class Rational
{
    /** @var BigInt */
    private $num;

    /** @var BigInt */
    private $den;

    private function __construct(BigInt $num, BigInt $den)
    {
        if ($den->isZero()) {
            throw new InvalidArgumentException('Rational denominator cannot be zero');
        }
        if ($num->isZero()) {
            $this->num = BigInt::zero();
            $this->den = BigInt::one();
            return;
        }
        if ($den->isNegative()) {
            $num = $num->negate();
            $den = $den->negate();
        }
        $g = $num->gcd($den);
        if (!$g->equals(BigInt::one())) {
            [$num] = $num->divMod($g);
            [$den] = $den->divMod($g);
        }
        $this->num = $num;
        $this->den = $den;
    }

    public static function zero(): self
    {
        return new self(BigInt::zero(), BigInt::one());
    }

    public static function one(): self
    {
        return new self(BigInt::one(), BigInt::one());
    }

    public static function of(BigInt $num, BigInt $den): self
    {
        return new self($num, $den);
    }

    public static function fromInt(int $value): self
    {
        return new self(BigInt::fromInt($value), BigInt::one());
    }

    public static function fromBigInt(BigInt $value): self
    {
        return new self($value, BigInt::one());
    }

    /**
     * Parse strict canonical decimal string (/^-?\d+(?:\.\d{1,6})?$/).
     */
    public static function fromDecimalString(string $raw, int $rowNo = 0, string $fieldName = ''): self
    {
        if (!preg_match('/^(-?)(\d+)(?:\.(\d{1,6}))?$/', $raw, $m)) {
            throw new InvalidInputException(
                'INVALID_DECIMAL',
                'Invalid decimal numeric string',
                (int) $rowNo
            );
        }
        $sign = $m[1];
        $whole = $m[2];
        $frac = isset($m[3]) ? $m[3] : '';
        $scale = strlen($frac);
        $combined = ($sign === '-' ? '-' : '') . $whole . $frac;
        $num = BigInt::fromString($combined);
        $den = BigInt::pow10($scale);
        return new self($num, $den);
    }

    public function getNumerator(): BigInt
    {
        return $this->num;
    }

    public function getDenominator(): BigInt
    {
        return $this->den;
    }

    public function isInteger(): bool
    {
        return $this->den->equals(BigInt::one());
    }

    public function isZero(): bool
    {
        return $this->num->isZero();
    }

    public function isPositive(): bool
    {
        return $this->num->isPositive();
    }

    public function isNegative(): bool
    {
        return $this->num->isNegative();
    }

    public function abs(): self
    {
        return $this->num->isNegative() ? new self($this->num->negate(), $this->den) : $this;
    }

    public function negate(): self
    {
        return $this->num->isZero() ? $this : new self($this->num->negate(), $this->den);
    }

    public function add(self $other): self
    {
        return new self(
            $this->num->mul($other->den)->add($other->num->mul($this->den)),
            $this->den->mul($other->den)
        );
    }

    public function sub(self $other): self
    {
        return new self(
            $this->num->mul($other->den)->sub($other->num->mul($this->den)),
            $this->den->mul($other->den)
        );
    }

    public function mul(self $other): self
    {
        return new self($this->num->mul($other->num), $this->den->mul($other->den));
    }

    public function div(self $other): self
    {
        if ($other->isZero()) {
            throw new InvalidArgumentException('Division by zero in Rational::div');
        }
        return new self($this->num->mul($other->den), $this->den->mul($other->num));
    }

    public function compare(self $other): int
    {
        $left = $this->num->mul($other->den);
        $right = $other->num->mul($this->den);
        return $left->compare($right);
    }

    public function equals(self $other): bool
    {
        return $this->num->equals($other->num) && $this->den->equals($other->den);
    }

    public function min(self $other): self
    {
        return $this->compare($other) <= 0 ? $this : $other;
    }

    public function max(self $other): self
    {
        return $this->compare($other) >= 0 ? $this : $other;
    }

    /**
     * Round half-up (away from zero on exact 0.5 ties) to integer minor units at 10^scale.
     */
    public function roundHalfUpMinor(int $scale): BigInt
    {
        $factor = BigInt::pow10($scale);
        $scaled = $this->mul(self::fromBigInt($factor));
        $absNum = $scaled->num->abs();
        $den = $scaled->den;
        [$q, $rem] = $absNum->divMod($den);
        $twiceRem = $rem->mul(BigInt::fromInt(2));
        if ($twiceRem->compare($den) >= 0) {
            $q = $q->add(BigInt::one());
        }
        return $scaled->num->isNegative() ? $q->negate() : $q;
    }

    /**
     * Return [floor, ceil] integer minor bounds for fractional products at 10^scale.
     *
     * @return array{0: BigInt, 1: BigInt}
     */
    public function floorCeilMinor(int $scale): array
    {
        $factor = BigInt::pow10($scale);
        $scaled = $this->mul(self::fromBigInt($factor));
        if ($scaled->isInteger()) {
            return [$scaled->num, $scaled->num];
        }
        [$q, $rem] = $scaled->num->divMod($scaled->den);
        if ($scaled->num->isNegative() && !$rem->isZero()) {
            $fl = $q->sub(BigInt::one());
            return [$fl, $q];
        }
        return [$q, $q->add(BigInt::one())];
    }

    public function formatFixed(int $scale): string
    {
        $minor = $this->roundHalfUpMinor($scale);
        return self::formatMinorInteger($minor, $scale);
    }

    public static function formatMinorInteger(BigInt $minor, int $scale): string
    {
        $sign = $minor->isNegative() ? '-' : '';
        $mag = $minor->abs();
        if ($scale === 0) {
            return $sign . $mag->toString();
        }
        $factor = BigInt::pow10($scale);
        [$whole, $frac] = $mag->divMod($factor);
        $fracStr = str_pad($frac->toString(), $scale, '0', STR_PAD_LEFT);
        return $sign . $whole->toString() . '.' . $fracStr;
    }

    public function toFractionString(): string
    {
        return $this->num->toString() . '/' . $this->den->toString();
    }
}
