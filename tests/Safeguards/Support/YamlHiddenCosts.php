<?php

declare(strict_types=1);

namespace Trellis\Tests\Safeguards\Support;

use Closure;

/**
 * YAML texts that hide a cost from a scan that reads quotes, anchors or separators, each a generator of a text from one size
 * parameter. The cost model was not fitted to them, and each is priced by raw counts only. {@see self::atLimit()} is the largest
 * one the model lets through. No upstream peer.
 */
final class YamlHiddenCosts
{
    /** The shapes that the tests of the limits run in a child PHP: one or two of each way of hiding a cost. */
    public const FAMILIES = [
        'hide-sq-quoted', 'hide-map-quoted', 'hide-key-quote', 'hide-multiline', 'hide-brackets', 'hide-brackets-open',
        'nocomma-seqs', 'nocomma-qmap-tight', 'nocomma-quoted-tight', 'nocomma-mapvals',
        'merge-hidden-alias2', 'merge-flowanchor', 'merge-unindented', 'merge-name-collision', 'merge-redefine', 'merge-same-line',
        'chain', 'chainwide', 'seqmerge', 'alias-list',
        'dash-ff', 'dash-nbsp', 'unindent-chain', 'seqkey-chain', 'alloc-nest-seq', 'run-keys',
    ];

    /**
     * @return array<string, Closure(int): string>
     */
    public static function all(): array
    {
        return [
            // alias lists: one merge key, many aliases, each copied entry by entry
            'alias-list' => static fn(int $n): string => "b: &b\n" . self::lines("  k%d: 1\n", 40000) . "m:\n  <<: [" . implode(', ', array_fill(0, $n, '*b')) . "]\n",
            // quote parity hides commas from YamlScan::quoted (a plain element with a quote in it)
            'hide-sq-quoted' => self::listed("a: [x',", '"x"', "]\n"),
            'hide-dq-quoted' => self::listed('a: [x",', '"x"', "]\n"),
            'hide-sq-plain' => self::listed("a: [x',", 'x', "]\n"),
            'hide-map-quoted' => self::numbered("a: {z: x',", ',', '"k%d": "v"', "}\n"),
            'hide-key-quote' => self::listed("x'y: [", '"x"', "]\n"),
            'hide-multiline' => self::repeated("a: [x',\n", "  \"x\",\n", "  \"x\"]\n"),
            'plain-visible' => self::listed('a: [', '"x"', "]\n"),
            // brackets hidden the same way (matters on 7.3, which has no nesting limit)
            'hide-brackets' => static fn(int $n): string => "a: [x', " . str_repeat('[', $n) . str_repeat(']', $n) . "]\n",
            'hide-brackets-open' => self::repeated("a: [x', ", '[', "\n"),
            // flow elements without commas
            'nocomma-seqs' => self::repeated('a: [', '[x] ', "]\n"),
            'nocomma-empty' => self::repeated('a: [', '[] ', "]\n"),
            'nocomma-maps' => self::repeated('a: [', '{a: b} ', "]\n"),
            'nocomma-mapvals' => self::numbered('a: {', ' ', 'k%d: [x]', "}\n"),
            'nocomma-quoted' => self::repeated('a: [', '["x"] ', "]\n"),
            'nocomma-quoted-tight' => self::repeated('a: [', '["x"]', "]\n"),
            'nocomma-qmap' => self::repeated('a: [', '{"k": "v"} ', "]\n"),
            'nocomma-qmap-tight' => self::repeated('a: [', '{"k":"v"}', "]\n"),
            'nocomma-mapkeys' => self::numbered('a: {', ' ', '"k%d": []', "}\n"),
            'merge-hidden-alias2' => self::merged("b: &b\n", "  k%d: 1\n", '', "m%d: {z: a', <<: *b, y: c'}\n"),
            // merges: anchored flow mapping counts as one line
            'merge-flowanchor' => static fn(int $n): string => 'b: &b {' . self::flowKeys($n) . "}\n" . self::lines("m%d:\n  <<: *b\n", $n),
            'merge-flowanchor-ml' => self::merged("b: &b {\n", "k%d: 1,\n", "z: 1}\n", "m%d:\n  <<: *b\n"),
            // unindented sequence closes the anchor at once
            'merge-unindented' => self::merged("b: &b\n", "- x\n", '', "m%d:\n  <<: *b\n"),
            // alias hidden behind a quote in a flow mapping
            'merge-hidden-alias' => self::merged("b: &b\n", "  k%d: 1\n", '', "m%d: {z: a', <<: *b}\n"),
            // chains (the known family)
            'chain' => static fn(int $n): string => "a0: &a0\n  k0: 1\n" . self::lines("a%1\$d: &a%1\$d\n  <<: *a%2\$d\n  k%1\$d: 1\n", $n - 1, 1),
            'seqmerge' => static fn(int $n): string => "a0: &a0\n  k0: 1\n" . self::lines("a%1\$d: &a%1\$d\n  <<: [*a%2\$d]\n  k%1\$d: 1\n", $n - 1, 1),
            'chainwide' => static fn(int $n): string => "b: &b\n" . self::lines("  k%d: 1\n", 2000) . ($n > 0 ? "m0: &m0\n  <<: *b\n  z0: 1\n" : '')
                . self::lines("m%1\$d: &m%1\$d\n  <<: *m%2\$d\n  z%1\$d: 1\n", $n - 1, 1),
            // anchor redefinition: the alias sees a small block on the scan but a large one at parse time, or a block whose end the scan misreads
            'merge-redefine' => self::merged("b: &b\n", "  k%d: 1\n", "c: &c\n  <<: *b\n", "m%d:\n  <<: *c\n"),
            // depth: dash separators the scan does not treat as a level
            'dash-ff' => self::dashed(str_repeat("-\f", 100), 200),
            'dash-nbsp' => self::dashed(str_repeat("-\u{A0}", 100), 300),
            'dash-sp' => self::dashed(str_repeat('- ', 100), 200),
            'dash-anchor' => self::dashed(self::lines('- &a%d ', 100), 200),
            'dash-tag' => self::dashed(str_repeat('- !t ', 100), 200),
            'merge-name-collision' => self::merged("b: &x,1\n", "  k%d: 1\n", "c: &x,2\n  z: 1\n", "m%d:\n  <<: *x,1\n"),
            'merge-same-line' => static fn(int $n): string => 'b: [&b {' . self::flowKeys($n) . '}' . self::lines(', {<<: *b, m: %d}', $n) . "]\n",
            'merge-seq-of-aliases' => static function (int $n): string {
                $text = "b: &b\n" . self::lines("  k%d: 1\n", 3000) . self::lines("c%1\$d: &c%1\$d\n  <<: *b\n", 100);
                for ($i = 0; $i < $n; $i++) {
                    $text .= "m{$i}:\n  <<: *c" . ($i % 100) . "\n";
                }

                return $text;
            },
            // unindented sequences under keys: two real levels per scanned level
            'unindent-chain' => self::nested(40, "- k%d\n"),
            'seqkey-chain' => self::nested(60, "k%d: 1\n"),
            // allocations per byte
            'alloc-nest-seq' => self::repeated('', '- ' . str_repeat('[', 60) . 'x' . str_repeat(']', 60) . "\n", ''),
            'alloc-nest-map' => self::repeated('', '- ' . str_repeat('{a: ', 60) . 'x' . str_repeat('}', 60) . "\n", ''),
            'alloc-seq1' => self::repeated('', "- [x]\n", ''),
            'alloc-map1' => self::repeated('', "- {a: b}\n", ''),
            'alloc-tag' => self::repeated('', "- !a x\n", ''),
            'alloc-tag-flow' => self::listed('a: [', '!a x', "]\n"),
            'alloc-longkeys' => static fn(int $n): string => self::lines("k%1\$06d: %1\$d\n", $n),
            // time per flow element
            'flow-map-quoted' => self::numbered('a: {', ',', '"k%d":"v"', "}\n"),
            'flow-tag' => self::listed('a: [', '!a x', "]\n"),
            'flow-anchor' => self::numbered('a: [', ',', '&a%d x', "]\n"),
            'flow-utf8' => self::listed('a: [', '"é"', "]\n"),
            'flow-nested' => self::listed('a: [', '[{a: "x"}]', "]\n"),
            'flow-numbers' => self::listed('a: [', '1e3', "]\n"),
            'flow-dates' => self::listed('a: [', '2001-12-14', "]\n"),
            // runs of blanks (key regex) under the accepted limit
            'run-key' => self::repeated('a', ' ', "b: 1\n"),
            'run-keys' => static fn(int $n): string => self::lines('k%d' . str_repeat(' ', $n) . "b: 1\n", 60),
            'run-hash' => self::repeated('a: b', ' ', "c#\n"),
            'run-seq' => self::repeated('- a', ' ', "b: 1\n"),
            'run-tab' => self::repeated('a', "\t", "b: 1\n"),
            'run-ws-mix' => static fn(int $n): string => 'a: b' . str_repeat(" \t", (int) ($n / 2)) . "c#\n",
            // other regex paths: ones the scan counts nothing for
            'vt-run' => self::repeated('- ', "\x0B", "x\n"),
            'nbsp-run' => self::repeated('- a', "\u{A0}", "b: 1\n"),
            'long-tag' => self::repeated('a: !', 't', " x\n"),
            'many-colons' => self::repeated('a', ':a', "\n"),
            'colon-space-plain' => self::repeated('a', ' a', ": 1\n"),
            'hash-plain' => self::repeated('a: b', '#', "\n"),
            'quote-plain' => self::repeated('a: b', "'", "\n"),
            'quoted-key-escape' => self::repeated('"', '\\"', "\": 1\n"),
            'sq-key-escape' => self::repeated("'", "''", "': 1\n"),
            'percent-run' => self::repeated('%YAML 1.1', ' ', "x\n---\na: 1\n"),
            'doc-dots' => self::repeated("a: 1\n...", ' ', "\n"),
            'dashes-only' => self::repeated('', '-', "\n"),
            'multi-doc-marker' => self::repeated('--- ', 'x ', "\n"),
            'block-indent-header' => self::repeated('a: |', ' ', "x\n  b\n"),
            'folded-blanks' => self::repeated("a: >\n", "  x\n\n", ''),
            'literal-blanks' => self::repeated("a: |\n  x\n", "\n", "  y\n"),
            'comment-after-keys' => static fn(int $n): string => self::lines("k%d:\n#\n#\n#\n#\n", $n),
            'comment-run-keys' => static fn(int $n): string => str_repeat("#\n", $n) . self::lines("k%d:\n", 2000) . str_repeat("#\n", $n),
            'empty-keys-comment-run' => static fn(int $n): string => self::lines("k%d:\n" . str_repeat("# c\n", $n), 500),
        ];
    }

    /** The largest parameter of `$name` that the cost model lets through. */
    public static function atLimit(string $name): int
    {
        return YamlShapes::largest(self::all()[$name]);
    }

    /** @return Closure(int): string `$unit` `$n` times, between two texts */
    private static function repeated(string $before, string $unit, string $after): Closure
    {
        return static fn(int $n): string => $before . str_repeat($unit, $n) . $after;
    }

    /** @return Closure(int): string a flow collection of `$n` times `$item`, between two texts */
    private static function listed(string $before, string $item, string $after): Closure
    {
        return static fn(int $n): string => $before . implode(',', array_fill(0, $n, $item)) . $after;
    }

    /** @return Closure(int): string the items of `$format` (a `sprintf()` format of one number) for 1 to `$n`, joined by `$glue` between two texts */
    private static function numbered(string $before, string $glue, string $format, string $after): Closure
    {
        return static fn(int $n): string => $before . implode($glue, array_map(static fn(int $i): string => sprintf($format, $i), range(1, $n))) . $after;
    }

    /** @return Closure(int): string an anchored block of `$n` entries after `$head`, then `$between` and `$n` merges of it */
    private static function merged(string $head, string $entry, string $between, string $merge): Closure
    {
        return static fn(int $n): string => $head . self::lines($entry, $n) . $between . self::lines($merge, $n);
    }

    /** @return Closure(int): string `$n` keys, the first after `$dashes` and the others at `$indent` spaces */
    private static function dashed(string $dashes, int $indent): Closure
    {
        return static fn(int $n): string => $dashes . "k0: 1\n" . self::lines(str_repeat(' ', $indent) . "k%d: 1\n", $n - 1, 1);
    }

    /** @return Closure(int): string `$n` entries of `$entry` under `$depth` nested `- a:` */
    private static function nested(int $depth, string $entry): Closure
    {
        $head = '';
        for ($level = 0; $level < $depth; $level++) {
            $head .= str_repeat(' ', $level * 2) . "- a:\n";
        }

        return static fn(int $n): string => $head . self::lines(str_repeat(' ', $depth * 2) . $entry, $n);
    }

    /** `$n` flow mapping entries `k<i>: 1`, from 0. */
    private static function flowKeys(int $n): string
    {
        return substr(self::lines(', k%d: 1', $n), 2);
    }

    /** `$format` (a `sprintf()` format of a number and of the number before it) for `$count` numbers from `$from`. */
    private static function lines(string $format, int $count, int $from = 0): string
    {
        $text = '';
        for ($i = $from; $i < $from + $count; $i++) {
            $text .= sprintf($format, $i, $i - 1);
        }

        return $text;
    }
}
