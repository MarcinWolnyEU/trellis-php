<?php

declare(strict_types=1);

namespace Trellis\Support;

use InvalidArgumentException;

/**
 * Numeric helpers with JavaScript semantics where PHP differs.
 */
final class Num
{
    /**
     * `Math.round(x)`: round half toward +∞. PHP's `round()` rounds half
     * away from zero, which differs for negative halves; the naive
     * `floor(x + 0.5)` differs for 0.49999999999999994 (the addition rounds
     * up to 1.0). `x - floor(x)` is exact in binary floating point.
     */
    public static function roundHalfUp(float|int $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        $floor = floor($value);

        return (int) ($value - $floor >= 0.5 ? $floor + 1 : $floor);
    }

    /**
     * `Number.prototype.toFixed(digits)` exactly (0 ≤ digits ≤ 20): the
     * decimal nearest to the double's exact binary value, an exact tie going
     * to the larger magnitude. `sprintf('%.Nf')` is correctly rounded except
     * on exact ties, which it rounds half-even. A tie at N decimals is exactly
     * a double whose `× 2^(N+1)` is an odd integer; those are computed with
     * Values with magnitude ≥ 1e21 print as `String(value)`, as in JS.
     */
    public static function toFixed(float|int $value, int $digits): string
    {
        if ($digits < 0 || $digits > 20) {
            throw new InvalidArgumentException('toFixed() digits must be between 0 and 20');
        }
        $value = (float) $value;
        if (!is_finite($value) || abs($value) >= 1e21) {
            return self::jsString($value);
        }
        $abs = abs($value);
        $scaled = $abs * (2 ** ($digits + 1)); // exact: power-of-two scaling
        if ($scaled === floor($scaled) && fmod($scaled, 2.0) === 1.0) {
            // The exact decimal of a tie has digits+1 places and ends in 5: drop that 5 and round the magnitude up.
            $exact = sprintf('%.' . ($digits + 1) . 'f', $abs);
            $text = self::incrementDecimal(rtrim(substr($exact, 0, -1), '.'));
        } else {
            $text = sprintf('%.' . $digits . 'f', $abs);
        }
        // JS keeps the sign even when the digits round to zero: (-1e-9).toFixed(2) === "-0.00".
        return ($value < 0 ? '-' : '') . $text;
    }

    /** `$text` (digits and at most one '.') plus one unit in its last digit: "9.9" becomes "10.0", "2." becomes "3". */
    private static function incrementDecimal(string $text): string
    {
        $i = strlen($text) - 1;
        while ($i >= 0) {
            if ($text[$i] === '.') {
                $i--;
                continue;
            }
            if ($text[$i] !== '9') {
                $text[$i] = chr((ord($text[$i]) + 1) & 0xFF); // a digit below '9': the next character, in the byte range chr() takes

                return $text;
            }
            $text[$i] = '0';
            $i--;
        }

        return '1' . $text;
    }

    /**
     * `String(number)` — JavaScript's shortest round-trip number text
     * (ECMAScript Number::toString): plain decimals for exponents in
     * [-7, 21), exponent notation outside, `-0` printed as `0`.
     */
    public static function jsString(float|int $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_nan($value)) {
            return 'NaN';
        }
        if (is_infinite($value)) {
            return $value > 0 ? 'Infinity' : '-Infinity';
        }
        if ($value == 0.0) {
            return '0';
        }
        [$digits, $n] = self::shortestDigits(abs($value));

        return ($value < 0 ? '-' : '') . self::placeDigits($digits, $n);
    }

    /**
     * The digits `s` and decimal exponent `n` of Number::toString for a finite
     * positive double (`value = 0.s × 10^n`): the fewest significant digits,
     * at most 17, that round-trip to the same double.
     *
     * @return array{string, int}
     */
    private static function shortestDigits(float $abs): array
    {
        $mantissa = '';
        $exponent = 0;
        for ($precision = 0; $precision < 17; $precision++) {
            $text = sprintf('%.' . $precision . 'e', $abs);
            if ((float) $text === $abs || $precision === 16) {
                [$mantissa, $exp] = explode('e', $text);
                $exponent = (int) $exp;
                break;
            }
        }
        $digits = rtrim(str_replace('.', '', $mantissa), '0');

        return [$digits === '' ? '0' : $digits, $exponent + 1];
    }

    /**
     * Number::toString's layout of digits `s` at decimal exponent `n`: plain
     * decimals for `n` in (-6, 21], exponent notation outside.
     */
    private static function placeDigits(string $digits, int $n): string
    {
        $k = strlen($digits);
        if ($k <= $n && $n <= 21) {
            return $digits . str_repeat('0', $n - $k);
        }
        if (0 < $n && $n <= 21) {
            return substr($digits, 0, $n) . '.' . substr($digits, $n);
        }
        if (-6 < $n && $n <= 0) {
            return '0.' . str_repeat('0', -$n) . $digits;
        }

        return self::exponentNotation($digits, $n - 1);
    }

    /** Number::toString's exponent form: `d[.ddd]e±x`, the exponent `$e` always signed. */
    private static function exponentNotation(string $digits, int $e): string
    {
        $expText = ($e < 0 ? '-' : '+') . abs($e);
        $head = substr($digits, 0, 1);
        $tail = substr($digits, 1);

        return $head . ($tail === '' ? '' : '.' . $tail) . 'e' . $expText;
    }

    /** True for an int, or a float that is neither NaN nor ±INF. */
    public static function isFinite(mixed $value): bool
    {
        return is_int($value) || (is_float($value) && is_finite($value));
    }

    /**
     * Normalize an integral float to int (JS has one number type; JSON from
     * PHP prints `2` either way, but strict comparisons in PHP do not).
     */
    public static function normalize(float|int $value): float|int
    {
        if (is_float($value) && is_finite($value) && floor($value) === $value && abs($value) < 2 ** 53) {
            return (int) $value;
        }

        return $value;
    }
}
