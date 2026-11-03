<?php

declare(strict_types=1);

namespace Trellis\Tests\Safeguards\Support;

use Closure;
use InvalidArgumentException;
use Trellis\Safeguards\YamlCost;

/**
 * The worst YAML text per cost dimension of {@see YamlCost}, and the largest of each that the model still lets through. The shapes
 * are the ones the grid of docs/parity/safeguards.md found worst for the dimension. No upstream peer.
 */
final class YamlShapes
{
    /** The dimensions of the model, each with the shape that is dominated by it. */
    public const TERMS = ['bytes', 'lines', 'flow', 'runWork', 'depthLines', 'depthBytes', 'merge', 'aliasList', 'tags'];

    /**
     * The shape of `$term` with `$n` units.
     */
    public static function text(string $term, int $n): string
    {
        return match ($term) {
            // one comment line
            'bytes' => '#' . str_repeat('x', $n) . "\n",
            // many short lines
            'lines' => implode('', array_map(static fn(int $i): string => "k{$i}: v\n", range(1, $n))),
            // (commas + brackets) times bytes
            'flow' => 'a: [' . implode(',', array_fill(0, $n, '"x"')) . "]\n",
            // one run of blanks
            'runWork' => 'a' . str_repeat(' ', $n) . "b\n",
            // lines times the levels they are nested in: 8 nested keys over a block of short keys
            'depthLines' => self::nested(8, $n, 'v'),
            // bytes times the levels: 64 nested keys over a block of long values
            'depthBytes' => self::nested(64, $n, str_repeat('v', 120)),
            // an anchored block of 1,000 entries merged $n times
            'merge' => "b: &b\n" . implode('', array_map(static fn(int $i): string => "  k{$i}: v\n", range(1, 1000))) . implode('', array_map(static fn(int $i): string => "m{$i}:\n  <<: *b\n", range(1, $n))),
            // one merge key with a list of $n aliases of a block of 40,000 entries
            'aliasList' => "b: &b\n" . implode('', array_map(static fn(int $i): string => "  k{$i}: 1\n", range(1, 40000))) . "m:\n  <<: [" . implode(', ', array_fill(0, $n, '*b')) . "]\n",
            // a tag at the start of every line
            'tags' => str_repeat("- !a x\n", $n),
            default => throw new InvalidArgumentException($term),
        };
    }

    /**
     * The shape with the largest `$n` for which the model lets it through: the one that is just under the limits of a file.
     */
    public static function atLimit(string $term): string
    {
        return self::text($term, self::largest(static fn(int $n): string => self::text($term, $n)));
    }

    /** One step more than {@see self::atLimit()}: the same shape, refused. */
    public static function overLimit(string $term): string
    {
        $n = 1;
        while (self::passes(self::text($term, $n)) && $n < 4_000_000) {
            $n *= 2;
        }

        return self::text($term, $n);
    }

    /**
     * The largest size for which the model lets the text of `$shape` through (found by doubling from 1, then by halving the gap).
     *
     * @param Closure(int): string $shape the text of a size
     */
    public static function largest(Closure $shape): int
    {
        [$low, $high] = [1, 1];
        while (self::passes($shape($high)) && $high < 4_000_000) {
            $low = $high;
            $high *= 2;
        }
        while ($high - $low > 1) {
            $mid = intdiv($low + $high, 2);
            if (self::passes($shape($mid))) {
                $low = $mid;
            } else {
                $high = $mid;
            }
        }

        return $low;
    }

    /** Whether the cost model lets the text through. */
    private static function passes(string $text): bool
    {
        return YamlCost::refusal(YamlCost::profile($text)) === null;
    }

    /** `$depth` nested keys over a block of `$lines` keys with value `$value`. */
    private static function nested(int $depth, int $lines, string $value): string
    {
        $text = '';
        for ($i = 0; $i < $depth; $i++) {
            $text .= str_repeat(' ', $i) . "n{$i}:\n";
        }
        $pad = str_repeat(' ', $depth);
        for ($i = 0; $i < $lines; $i++) {
            $text .= "{$pad}k{$i}: {$value}\n";
        }

        return $text;
    }
}
