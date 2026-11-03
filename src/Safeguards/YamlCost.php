<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * The cost of parsing a YAML text with symfony/yaml, estimated before the parser starts (no upstream file).
 *
 * {@see self::profile()} counts the bytes of the text once ({@see YamlScan}: raw counts, none of which depends on what the
 * parser makes of the text); {@see self::price()} turns the counts into an estimated time and an estimated peak memory;
 * {@see self::refusal()} compares them with the limits. The dimensions and the lines of `vendor/symfony/yaml` each bounds
 * are in {@see YamlScan} and, with the measurements, in docs/parity/safeguards.md.
 *
 * @phpstan-type Profile array{bytes: int, lines: int, flow: int, tokens: int, entries: int, merges: int, aliasMerges: int, anchorEntries: int, stars: int, tags: int, maxDepth: int, depthLines: int, depthBytes: int, runWork: int}
 * @phpstan-type Priced array{bytes: int, lines: int, flow: int, tokens: int, entries?: int, merges: int, aliasMerges?: int, anchorEntries?: int, stars: int, tags: int, maxDepth: int, depthLines: int, depthBytes: int, runWork: int}
 */
final class YamlCost
{
    /** The message of every refusal: it names no dimension and carries no text of the file. */
    public const TOO_COMPLEX = 'too complex to parse safely (the YAML budget of this inspection is spent or the file is too large)';
    /** The largest YAML text that is parsed, in bytes (512 KiB; the largest real YAML file is 156 KB, the largest generated workflow seen 371 KB). */
    public const MAX_BYTES = 524_288;
    /** The longest estimated parse of one file, in seconds, profile pass included (the real corpus peaks at 0.69 for a 156 KB file that parses in 0.03). */
    public const MAX_SECONDS = 3.5;
    /** The largest estimated peak memory of one parse, in bytes (64 MiB; the real corpus peaks at 12.5 MiB). */
    public const MAX_MEMORY = 67_108_864;
    /** The estimated parse time summed over the files of one inspection, in seconds (the real corpus peaks at 3.55, summing all 63 YAML files of one repository). */
    public const MAX_SECONDS_TOTAL = 20.0;

    /**
     * Seconds per unit of each dimension (`flow` and `aliasWork` per unit of the product named), fitted to the grids of
     * docs/parity/safeguards.md. Measured maximum of measured over estimated time (rows of 0.1 s or more): 0.81 on a
     * sweep of 119 shapes at their limit and 0.78 on the 760-row grid (Windows and Linux), 1.00 on the reviewer's own
     * machine; the estimate is a bound for the machine it was fitted on, not a proof for any other.
     */
    private const SECONDS = [
        'bytes' => 1.0e-6,
        'lines' => 2.0e-5,
        'depthBytes' => 2.0e-8,
        'depthLines' => 6.5e-6,
        'flow' => 7.0e-10,
        'runWork' => 6.0e-10,
        'tags' => 3.0e-5,
        'aliasWork' => 1.0e-8,
    ];

    /**
     * Bytes of peak memory per unit (`mergeEntries` is the entries the merge keys copy, {@see self::mergeEntries()}: 96 because a
     * table of 2^n + 1 entries costs up to 80 bytes an entry, 36 a slot and 2^(n+1) slots, measured on PHP 8.3 and 8.4; it was 70
     * while an entry was priced at two or more tokens). `depthBytes` is 6.5 because 5.5 was 9% short on
     * a text of 60 nested `- a:` levels over 2,000-byte leaf lines (measured 68 MB against 63.2 MB estimated). Measured
     * maximum of peak over estimated memory (rows of 16 MB or more): 0.95 on the 119-shape sweep and 0.79 on the grid
     * (Windows and Linux). The peak includes the 4 to 6 MB the process holds before the parse.
     */
    private const MEMORY = [
        'bytes' => 36,
        'lines' => 36,
        'depthBytes' => 6.5,
        'depthLines' => 70,
        'mergeEntries' => 96,
    ];

    /**
     * The profile of `$text`: one linear pass ({@see YamlScan}).
     *
     * @return Profile
     */
    public static function profile(string $text): array
    {
        return (new YamlScan($text))->counts();
    }

    /**
     * The estimated cost of parsing a text with this profile.
     *
     * @param Priced $profile
     * @return array{seconds: float, memory: int}
     */
    public static function price(array $profile): array
    {
        $seconds = self::SECONDS['bytes'] * $profile['bytes']
            + self::SECONDS['lines'] * $profile['lines']
            + self::SECONDS['depthBytes'] * $profile['depthBytes']
            + self::SECONDS['depthLines'] * $profile['depthLines']
            + self::SECONDS['flow'] * $profile['flow'] * $profile['bytes']
            + self::SECONDS['runWork'] * $profile['runWork']
            + self::SECONDS['tags'] * $profile['tags']
            + self::SECONDS['aliasWork'] * $profile['stars'] * $profile['tokens'];
        $memory = self::MEMORY['bytes'] * $profile['bytes']
            + self::MEMORY['lines'] * $profile['lines']
            + self::MEMORY['depthBytes'] * $profile['depthBytes']
            + self::MEMORY['depthLines'] * $profile['depthLines']
            + self::MEMORY['mergeEntries'] * self::mergeEntries($profile);

        return ['seconds' => $seconds, 'memory' => (int) $memory];
    }

    /**
     * The entries the merge keys of the text can copy. A merge copies the top level of the value it names (`$data += $refValue`,
     * `Parser::doParse` 319; the nested values are shared, arrays being copy-on-write): at most the `entries` of the text, or, for
     * a merge of one alias that {@see YamlAnchors} bounds, at most the `anchorEntries` of the largest anchored block.
     *
     * @param Priced $profile
     */
    private static function mergeEntries(array $profile): int
    {
        $entries = $profile['entries'] ?? $profile['tokens'];
        $aliases = min($profile['merges'], $profile['aliasMerges'] ?? 0);

        return $aliases * ($profile['anchorEntries'] ?? $entries) + ($profile['merges'] - $aliases) * $entries;
    }

    /**
     * Why a text with this profile is not parsed (a fixed message), or `null`: it is over {@see self::MAX_BYTES}, or its
     * estimated time or memory is over the limit of one file.
     *
     * @param Priced $profile
     */
    public static function refusal(array $profile): ?string
    {
        if ($profile['bytes'] > self::MAX_BYTES) {
            return self::TOO_COMPLEX;
        }
        $price = self::price($profile);

        return $price['seconds'] > self::MAX_SECONDS || $price['memory'] > self::MAX_MEMORY ? self::TOO_COMPLEX : null;
    }
}
