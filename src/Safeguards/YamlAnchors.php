<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

use Generator;

/**
 * The entries a merge key `<<: *name` can copy, bounded without reading what the parser reads (no upstream file).
 *
 * {@see YamlScan} prices every `<<` at the whole file (`entries`), the only bound that needs no anchor to be read. A
 * GitLab file with 300 jobs that each merge the same three-key `&defaults` is refused by it, because each merge is priced as
 * a copy of the file, while the parser copies only the top level of the anchored value (`$data += $refValue`,
 * `Parser::doParse` 319; arrays are copy-on-write, so the nested values are shared). This class prices a merge at its anchor,
 * and only when the text is of a form in which the extent of an anchored value is a fact about indentation:
 *
 * - **the anchors**: every `&` that can start an anchor (at the start of a value: after `:`, `-`, `,`, `[`, `{`, the start of
 *   the line, a tag, or another anchor) must be the last word of a line of the form `[- ]*[key: ]&name [# comment]`. The value is
 *   then the block that follows (`getNextEmbedBlock`, `Parser` 645-740: the lines indented more than the line, blank and
 *   comment lines inside), so its entries are at most the `:`, `,`, `-` and lines of that block. One more `&` of any other form,
 *   `&name value`, `{a: &x 1}`, makes the text unfit and the whole-file bound stands;
 * - **the blocks**: a block that holds a `*` or a `<<` (an alias, a merge of another anchor: its entries are those of that
 *   anchor too), and a block that is followed by a sequence at its own column (`a: &x` then `- b`: the unindented
 *   collection of `isNextLineUnIndentedCollection`, which the indentation does not show), is priced at the whole file;
 * - **the flow collections**: a flow collection is lexed across lines whatever their indentation
 *   (`lexInlineSequence`, `lexInlineMapping`), so its extent is not the block's. A bracket that starts a value must be closed
 *   on its own line, and the line must have no quote and no `#` (that could hide a closer), or the text is unfit;
 * - **the merges**: only a line `[- ]*<<: *name [# comment]` is priced at its anchor, at the largest block of the text (names are
 *   not resolved, so a redefined name, the latest of which the parser uses, cannot be missed). Any other `<<` is priced at the
 *   whole file.
 *
 * Nothing here reads a quote or a value: a `&` or a `<<` inside a quote is counted as the parser could count it, and can only
 * make the text unfit or a block larger. The measured peaks are in docs/parity/safeguards.md.
 */
final class YamlAnchors
{
    /** `[- ]*[key: ]&name [# comment]`: a block anchor, with nothing after the name. */
    private const ANCHOR_LINE = '~^ *+(?:- ++)*+(?:[^"\'\[\]{}&#:\x00-\x1f]++: ++)?&[A-Za-z0-9_.-]++ *+(?:#.*)?$~';
    /** `[- ]*<<: *name [# comment]`: a merge of one alias. */
    private const ALIAS_MERGE = '~^ *+(?:- ++)*+<<: ++\*[^\s,\[\]{}"\'#]++ *+(?:#.*)?$~';

    /** The entries bound (`:` + `,` + `-` + `[` + `{` + lines, {@see YamlScan}) of the text before the line being read. */
    private int $entries = 0;
    /** The lines before the line being read that hold a `*` or a `<<`. */
    private int $risks = 0;
    private int $aliasMerges = 0;
    private int $largest = 0;
    private bool $fit = true;
    /**
     * The open anchors, outermost first: the column, the entries and the risky lines before the anchor line, and whether the
     * block is followed by a sequence at its own column.
     *
     * @var list<array{column: int, entries: int, risks: int, unindented: bool}>
     */
    private array $open = [];
    /** Whether the innermost open anchor has no line after it yet. */
    private bool $fresh = false;

    /** @param int $wholeFile the `entries` of the text: the bound that needs no anchor to be read */
    public function __construct(private readonly string $text, private readonly int $wholeFile) {}

    /**
     * The merges of one alias and the largest block they can copy, in entries (the whole file when the text is unfit).
     *
     * @return array{aliasMerges: int, anchorEntries: int}
     */
    public function measure(): array
    {
        $bytes = strlen($this->text);
        for ($pos = 0; $pos < $bytes && $this->fit; $pos = $next + 1) {
            $end = $pos + strcspn($this->text, "\r\n", $pos);
            $next = $end < $bytes && $this->text[$end] === "\r" && ($this->text[$end + 1] ?? '') === "\n" ? $end + 1 : $end;
            $this->line($pos, $end);
        }
        if (!$this->fit) {
            return ['aliasMerges' => $this->aliasMerges, 'anchorEntries' => $this->wholeFile];
        }
        while ($this->open !== []) {
            $this->close();
        }

        return ['aliasMerges' => $this->aliasMerges, 'anchorEntries' => min($this->largest, $this->wholeFile)];
    }

    /** One line, `$pos` to `$end` (without its terminator). */
    private function line(int $pos, int $end): void
    {
        $length = $end - $pos;
        $indent = strspn($this->text, ' ', $pos, $length);
        $first = $pos + $indent;
        if ($first < $end && $this->text[$first] !== '#') {
            $this->closeAt($indent, $first, $end);
            if (strcspn($this->text, '&[{<', $pos, $length) < $length) {
                $this->construct(substr($this->text, $pos, $length), $indent);
            }
        }
        $this->entries += $this->entriesOf($pos, $length);
        $this->risks += substr_count($this->text, '*', $pos, $length) > 0 || substr_count($this->text, '<<', $pos, $length) > 0 ? 1 : 0;
    }

    /** The entries bound of a line: its `:`, `,`, `-`, `[` and `{`, and the line. */
    private function entriesOf(int $pos, int $length): int
    {
        $count = 1;
        foreach ([':', ',', '-', '[', '{'] as $char) {
            $count += substr_count($this->text, $char, $pos, $length);
        }

        return $count;
    }

    /** A line that is neither blank nor a comment closes the anchors at its column or after; it may be the sequence item that follows an anchor at its own column. */
    private function closeAt(int $indent, int $first, int $end): void
    {
        $top = array_key_last($this->open);
        if ($this->fresh && $top !== null && $this->open[$top]['column'] === $indent && $this->itemAt($first, $end)) {
            $this->open[$top]['unindented'] = true;
        }
        while ($this->open !== [] && $this->open[array_key_last($this->open)]['column'] >= $indent) {
            $this->close();
        }
        $this->fresh = false;
    }

    /** Whether the line whose content starts at `$first` is an item of a sequence: a `-` and a separator, or only the `-`. */
    private function itemAt(int $first, int $end): bool
    {
        if ($this->text[$first] !== '-') {
            return false;
        }
        $after = $this->text[$first + 1] ?? '';

        return $first + 1 >= $end || self::blank($after) || ord($after) >= 0x7F;
    }

    /** The anchors, the flow collections and the merges of a line that has a `&`, a bracket or a `<`. */
    private function construct(string $line, int $indent): void
    {
        if (self::startsAnchor($line)) {
            $this->fit = preg_match(self::ANCHOR_LINE, $line) === 1;
            $this->open[] = ['column' => $indent, 'entries' => $this->entries, 'risks' => $this->risks, 'unindented' => false];
            $this->fresh = true;
        }
        if ($this->fit && strpbrk($line, '[{') !== false) {
            $this->fit = self::flowFits($line);
        }
        if ($this->fit && str_contains($line, '<<') && preg_match(self::ALIAS_MERGE, $line) === 1) {
            $this->aliasMerges++;
        }
    }

    /** Whether an `&` of the line can start an anchor: it is followed by a name and starts a value. */
    private static function startsAnchor(string $line): bool
    {
        foreach (self::startsOf($line, '&') as $p) {
            if (!self::blank($line[$p + 1] ?? ' ')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether every bracket of the line that starts a value is closed on the line, which has no quote and no `#`: a flow collection
     * that ends on its line cannot hold an anchor the lines below belong to.
     */
    private static function flowFits(string $line): bool
    {
        return !self::startsOf($line, '[{')->valid() || (strpbrk($line, '"\'#') === false && self::balanced($line));
    }

    /** Whether the brackets of the line close in order and leave none open. */
    private static function balanced(string $line): bool
    {
        $depth = 0;
        for ($i = 0, $n = strlen($line); $i < $n; $i++) {
            $depth += match ($line[$i]) {
                '[', '{' => 1,
                ']', '}' => -1,
                default => 0,
            };
            if ($depth < 0) {
                return false;
            }
        }

        return $depth === 0;
    }

    /**
     * The positions in the line of a character of `$chars` that can be the first of a value: after the start of the line, `:`, `-`, `,`, `[`,
     * `{`, a tag, an anchor that can start a value, or a byte that is not ASCII (a Unicode space is a separator of `- `). It never reads a
     * quote, so it errs only towards "can".
     *
     * One left-to-right pass: the last character that is not blank, the start of its word, and whether that word is an anchor that starts
     * a value are carried along, so a chain of anchors, or one long word, is not walked back for every `&`.
     *
     * @return Generator<int, int>
     */
    private static function startsOf(string $line, string $chars): Generator
    {
        $last = -2;
        $word = -1;
        $wordAnchor = false;
        for ($p = 0, $n = strlen($line); $p < $n; $p++) {
            $char = $line[$p];
            if (self::blank($char)) {
                continue;
            }
            $wanted = str_contains($chars, $char);
            $starts = ($wanted || $char === '&') && self::startsAt($line, $last, $word, $wordAnchor);
            if ($starts && $wanted) {
                yield $p;
            }
            if ($last < $p - 1) {
                $word = $p;
                $wordAnchor = $starts && $char === '&';
            }
            $last = $p;
        }
    }

    /**
     * Whether a value can start after the last character that is not blank (`$last`, or -1 at the start of the line): after `:`, `-`, `,`,
     * `[`, `{`, a byte that is not ASCII, or a word that is a tag or an anchor that starts a value (`$word` is its start).
     */
    private static function startsAt(string $line, int $last, int $word, bool $wordAnchor): bool
    {
        return $last < 0 || str_contains(':-,[{', $line[$last]) || ord($line[$last]) >= 0x7F
            || ($line[$word] === '&' ? $wordAnchor : $line[$word] === '!');
    }
    /** Whether `$char` is a space, a tab or another ASCII control byte (`\s` of the parser's `-` regex is wider; this errs towards a separator). */
    private static function blank(string $char): bool
    {
        return $char <= ' ';
    }

    /** Close the innermost anchor: its block is the lines read since it. */
    private function close(): void
    {
        $anchor = array_pop($this->open);
        if ($anchor === null) {
            return;
        }
        $impure = $anchor['unindented'] || $this->risks > $anchor['risks'];
        $this->largest = max($this->largest, $impure ? $this->wholeFile : $this->entries - $anchor['entries']);
    }
}
