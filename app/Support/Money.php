<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Money is kept as integer nanodollars (1e-9 USD). Pixelforge reports costs
 * with exactly nine decimal places, so this is lossless and never drifts.
 */
final class Money
{
    public const NANOS_PER_DOLLAR = 1_000_000_000;

    /** Parse an exact decimal dollar string such as "0.046125000" or "5.00". */
    public static function fromDecimal(string $dollars): int
    {
        if (! preg_match('/^(-)?(\d+)(?:\.(\d{1,9}))?$/', trim($dollars), $m)) {
            throw new InvalidArgumentException("Not an exact dollar amount: [{$dollars}]");
        }

        $nanos = (int) $m[2] * self::NANOS_PER_DOLLAR + (int) str_pad($m[3] ?? '', 9, '0');

        return $m[1] === '-' ? -$nanos : $nanos;
    }

    /** Format nanodollars as an exact decimal string with nine decimal places. */
    public static function toDecimal(int $nanos): string
    {
        $sign = $nanos < 0 ? '-' : '';
        $nanos = abs($nanos);

        return sprintf('%s%d.%09d', $sign, intdiv($nanos, self::NANOS_PER_DOLLAR), $nanos % self::NANOS_PER_DOLLAR);
    }

    public static function fromDollars(int $dollars): int
    {
        return $dollars * self::NANOS_PER_DOLLAR;
    }

    /**
     * Add the markup we charge users. A fraction of a nanodollar is rounded up,
     * so we never charge less than cost plus markup.
     */
    public static function withMarkup(int $nanos, int $percent): int
    {
        return intdiv($nanos * (100 + $percent) + 99, 100);
    }
}
