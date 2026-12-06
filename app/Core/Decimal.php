<?php
declare(strict_types=1);

namespace Procura\Core;

use InvalidArgumentException;

/**
 * Exact arithmetic for DECIMAL(18,4) quantities without BCMath or floats.
 * Values are represented internally as 18-digit, four-decimal scaled strings.
 */
final class Decimal
{
    private const SCALE = 4;
    private const MAX_DIGITS = 18;

    public static function normalize(mixed $value): string
    {
        if (!is_string($value) && !is_int($value)) {
            throw new CodedInvalidArgumentException('common.error.quantity_numeric', 'Quantity must be a decimal string or number.');
        }
        $raw = trim((string) $value);
        if (!preg_match('/^(?:0|[1-9]\d{0,13})(?:\.\d{1,4})?$/D', $raw)) {
            throw new CodedInvalidArgumentException('common.error.quantity_precision', 'Quantity must have at most 14 integer and 4 fractional digits.');
        }
        [$whole, $fraction] = array_pad(explode('.', $raw, 2), 2, '');
        return str_pad($whole, 14, '0', STR_PAD_LEFT)
            . str_pad($fraction, self::SCALE, '0');
    }

    public static function format(string $scaled): string
    {
        self::assertScaled($scaled);
        $whole = ltrim(substr($scaled, 0, 14), '0');
        $fraction = substr($scaled, 14, 4);
        return ($whole === '' ? '0' : $whole) . '.' . $fraction;
    }

    /**
     * Format a decimal quantity for Serbian-language UI without converting
     * through float, preserving exact DECIMAL(18,4) precision.
     */
    public static function formatLocalized(string|int $value): string
    {
        $normalized = self::normalize($value);
        $formatted = self::format($normalized);
        [$whole, $fraction] = explode('.', $formatted, 2);
        $whole = preg_replace('/\\B(?=(\\d{3})+(?!\\d))/', '.', $whole) ?? $whole;
        $fraction = rtrim($fraction, '0');

        return $whole . ($fraction !== '' ? ',' . $fraction : '');
    }

    public static function isPositive(string $value): bool
    {
        return self::normalize($value) !== str_repeat('0', self::MAX_DIGITS);
    }

    public static function compare(string $left, string $right): int
    {
        return strcmp(self::normalize($left), self::normalize($right)) <=> 0;
    }

    public static function add(string $left, string $right): string
    {
        $sum = self::addDigits(self::normalize($left), self::normalize($right));
        if (strlen($sum) > self::MAX_DIGITS) {
            throw new CodedInvalidArgumentException('common.error.quantity_precision', 'Resulting quantity exceeds DECIMAL(18,4).');
        }
        return self::format(str_pad($sum, self::MAX_DIGITS, '0', STR_PAD_LEFT));
    }

    public static function subtract(string $left, string $right): string
    {
        $a = self::normalize($left);
        $b = self::normalize($right);
        if (strcmp($a, $b) < 0) {
            throw new CodedInvalidArgumentException('common.error.validation', 'Quantity arithmetic would become negative.');
        }
        return self::format(self::subtractDigits($a, $b));
    }

    private static function addDigits(string $a, string $b): string
    {
        $carry = 0;
        $result = '';
        for ($i = strlen($a) - 1; $i >= 0; --$i) {
            $sum = (int) $a[$i] + (int) $b[$i] + $carry;
            $result = (string) ($sum % 10) . $result;
            $carry = intdiv($sum, 10);
        }
        return ($carry ? (string) $carry : '') . $result;
    }

    private static function subtractDigits(string $a, string $b): string
    {
        $borrow = 0;
        $result = '';
        for ($i = strlen($a) - 1; $i >= 0; --$i) {
            $digit = (int) $a[$i] - (int) $b[$i] - $borrow;
            $borrow = $digit < 0 ? 1 : 0;
            if ($borrow) { $digit += 10; }
            $result = (string) $digit . $result;
        }
        return str_pad(ltrim($result, '0'), self::MAX_DIGITS, '0', STR_PAD_LEFT);
    }

    private static function assertScaled(string $value): void
    {
        if (!preg_match('/^\d{18}$/D', $value)) {
            throw new CodedInvalidArgumentException('common.error.validation', 'Invalid scaled decimal value.');
        }
    }
}
