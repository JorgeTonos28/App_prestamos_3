<?php

declare(strict_types=1);

// Preserve the declared scale, including four-digit SMS costs. Never round input.
final class MinorUnits
{
    public static function parse(mixed $decimal, int $scale = 2): int
    {
        if ($scale < 1 || $scale > 4 || !is_string($decimal)
            || !preg_match('/^(-?)([0-9]+)(?:\.([0-9]+))?$/D', $decimal, $parts)
            || strlen($parts[3] ?? '') > $scale) {
            throw new InvalidArgumentException('Invalid decimal representation.');
        }
        $digits = ltrim($parts[2].str_pad($parts[3] ?? '', $scale, '0'), '0');
        if ($digits === '') return 0;
        $limit = (string) PHP_INT_MAX;
        if (strlen($digits) > strlen($limit) || (strlen($digits) === strlen($limit) && strcmp($digits, $limit) > 0)) {
            throw new OverflowException('Decimal exceeds integer range.');
        }
        $value = (int) $digits;
        return $parts[1] === '-' ? -$value : $value;
    }

    public static function sum(int ...$values): int
    {
        $total = 0;
        foreach ($values as $value) {
            if (($value > 0 && $total > PHP_INT_MAX - $value)
                || ($value < 0 && $total < PHP_INT_MIN - $value)) {
                throw new OverflowException('Minor-unit sum exceeds integer range.');
            }
            $total += $value;
        }
        return $total;
    }
}
