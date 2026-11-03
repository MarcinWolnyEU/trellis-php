<?php

declare(strict_types=1);

namespace Corpus\Dilution\Clean;

/** Clean module: small, varied, branch-free helpers (the "large clean addition"). */
final class Helpers
{
    public static function pad2(int $value): string
    {
        $text = (string) $value;
        return strlen($text) === 1 ? '0' . $text : $text;
    }

    public static function clampPositive(float $value): float
    {
        return max(0.0, $value);
    }

    public static function midpoint(float $a, float $b): float
    {
        return ($a + $b) / 2;
    }

    public static function hypotenuse(float $a, float $b): float
    {
        return sqrt($a * $a + $b * $b);
    }

    /** @param list<string> $parts */
    public static function joinPath(array $parts): string
    {
        return implode('/', array_filter($parts, static fn (string $part): bool => $part !== ''));
    }

    /** @param list<float> $values */
    public static function sumList(array $values): float
    {
        return array_sum($values);
    }

    public static function repeatText(string $text, int $times): string
    {
        return str_repeat($text, max(0, $times));
    }

    public static function invertFlag(bool $flag): bool
    {
        return !$flag;
    }

    public static function celsiusToKelvin(float $celsius): float
    {
        return $celsius + 273.15;
    }

    public static function areaOfCircle(float $radius): float
    {
        return M_PI * $radius ** 2;
    }

    public static function initials(string $name): string
    {
        $letters = array_map(
            static fn (string $part): string => strtoupper(substr($part, 0, 1)),
            explode(' ', $name),
        );
        return implode('', $letters);
    }

    public static function percentage(float $part, float $whole): float
    {
        return $part / $whole * 100;
    }

    public static function snakeCase(string $text): string
    {
        return implode('_', preg_split('/\s+/', strtolower(trim($text))));
    }

    public static function pluralize(string $word, int $count): string
    {
        return $count === 1 ? $word : $word . 's';
    }

    /** @return list<int> */
    public static function rangeList(int $size): array
    {
        return array_keys(array_fill(0, max(0, $size), true));
    }

    /** @param list<mixed> $items */
    public static function lastOf(array $items): mixed
    {
        return $items === [] ? null : $items[array_key_last($items)];
    }

    /**
     * @param list<string> $items
     * @return list<string>
     */
    public static function uniqueTexts(array $items): array
    {
        return array_values(array_unique($items));
    }

    /** @param list<float> $values */
    public static function average(array $values): float
    {
        return $values === [] ? 0.0 : self::sumList($values) / count($values);
    }

    public static function wrapInBrackets(string $text): string
    {
        return '[' . $text . ']';
    }

    public static function isEven(int $value): bool
    {
        return $value % 2 === 0;
    }

    public static function milesToKm(float $miles): float
    {
        return $miles * 1.609344;
    }

    public static function truncate(string $text, int $max): string
    {
        return mb_strlen($text) <= $max ? $text : mb_substr($text, 0, $max) . '…';
    }
}
