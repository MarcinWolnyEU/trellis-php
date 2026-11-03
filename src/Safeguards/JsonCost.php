<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * The cost of decoding a JSON text, estimated before `json_decode` starts (no upstream file): the peer of
 * {@see YamlCost} for the JSON configs (`composer.json`, `captainhook.json`, `.claude/settings.json`,
 * `infection.json`, …). Raw counts of the bytes of the text only: its size, its `[` and `{` (every container
 * of the decoded value starts with one, quoted ones included: an upper bound), its `,` (every element after
 * the first of any container follows one) and its `:` (every key of an object is followed by one). Measured on PHP 8.3: a PHP array
 * of one element takes about 240 bytes, an object of one key about 440, a million nested pairs `[[0]]` 82 MB, so a 1 MiB text of
 * small containers decodes to 60 to 117 MB; and a flat object of 32,933 unique short keys (262 KB, one `,` and one `:` each)
 * to 5.2 MB, 158 bytes a key, as the table doubles past 32,768 entries.
 *
 * The estimate is `MEMORY_OPEN` per container, `MEMORY_COMMA` per element, `MEMORY_COLON` per key and `MEMORY_BYTE` per byte. It is an
 * upper bound for the shapes that cost most per byte: the measured size of each stays under 0.9 of it (a flat object of unique keys
 * 0.85, an array of one-key objects 0.63, a nested chain of objects 0.70, an array of one-element arrays 0.39; a test measures
 * them). A text is refused over
 * {@see self::MAX_BYTES} (the real JSON configs are a few KB: the largest `composer.json` of the 988-repository
 * corpus is 32 KB), over {@see self::MAX_MEMORY} estimated, or when the inspection's total ({@see self::MAX_MEMORY_TOTAL})
 * would be passed. The refusal is a fixed message and the file is `unknown`.
 */
final class JsonCost
{
    public const TOO_COMPLEX = 'too complex to parse safely (the JSON budget of this inspection is spent or the file is too large)';
    /** The largest JSON text that is decoded (256 KiB; the largest real one is 32 KB). */
    public const MAX_BYTES = 262_144;
    /** The largest estimated decoded size of one text (24 MiB; the real corpus peaks at 0.44 MiB). */
    public const MAX_MEMORY = 25_165_824;
    /** The estimated decoded size summed over one inspection (64 MiB). */
    public const MAX_MEMORY_TOTAL = 67_108_864;
    /** Bytes of memory per `[` or `{`, per `,`, per `:` and per byte of text. */
    public const MEMORY_OPEN = 480;
    public const MEMORY_COMMA = 60;
    public const MEMORY_COLON = 32;
    public const MEMORY_BYTE = 12;

    private static int $total = 0;

    /**
     * The estimated decoded size of `$text`, from raw counts.
     */
    public static function price(string $text): int
    {
        return self::MEMORY_OPEN * (substr_count($text, '[') + substr_count($text, '{'))
            + self::MEMORY_COMMA * substr_count($text, ',')
            + self::MEMORY_COLON * substr_count($text, ':')
            + self::MEMORY_BYTE * strlen($text);
    }

    /**
     * Charge `$text` to the inspection: the fixed refusal message when it is over a limit (nothing is charged then), else `null`.
     */
    public static function charge(string $text): ?string
    {
        $price = self::price($text);
        if (strlen($text) > self::MAX_BYTES || $price > self::MAX_MEMORY || self::$total + $price > self::MAX_MEMORY_TOTAL) {
            return self::TOO_COMPLEX;
        }
        self::$total += $price;

        return null;
    }

    /** Start an inspection with an unspent JSON budget. */
    public static function reset(): void
    {
        self::$total = 0;
    }
}
