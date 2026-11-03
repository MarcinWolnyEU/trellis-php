<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * The one pass of {@see YamlCost::profile()} (no upstream file). Every count is a raw count of bytes of the text: it
 * does not track quotes, anchors, aliases, block extents or what a value is, so it cannot disagree with symfony/yaml about
 * the text, and each is an upper bound on what the parser can do with it, whatever it makes of the text. Only the nesting
 * depth needs structure, and takes it from the two things the parser itself reads it from: the leading spaces of a line and
 * the `- ` chains at its start.
 *
 * The counts, each with the line of `vendor/symfony/yaml` 7.4.22 whose cost it bounds:
 *
 * - `bytes`, `lines`: the text is split and copied per line (`Parser::parse` 133, `explode`);
 * - `flow`: `,` + `[` + `{`. Every element of a flow collection is cut from the rest of the text again (`Inline::parseSequence`
 *   371-492 and `parseMapping` 494-: `substr($sequence, $i)` in `parseQuotedScalar` 348 and `parseScalar` 319), and an
 *   element needs no comma (`[["x"]["x"]…]`), but it does need a `[`, a `{` or a `,` to start the next one;
 * - `tokens`: `:` + `,` + `-` + lines (the unit of the time of aliases);
 * - `entries`: `tokens` + `[` + `{`. Every entry of a mapping has a `:`, of a block sequence a `-`, and of a flow sequence a `,`
 *   or, after a bracketed element, a `[` or a `{` (`[[x][y]]` has no comma: `tokens` alone is 1 for a million entries, which
 *   round 17 found accepted with 200 merges of it and fatal at 128M), and the first of any collection is on a line. So the
 *   entries of any collection are at most this many (`Parser::doParse` 319, 351, 356, 398: `$data += …`);
 * - `merges`: `<<`. A merge key is the literal unquoted two characters (`Parser.php` 286; `Inline.php` 560), so a text with
 *   no `<<` has none; each merge copies at most `entries` entries, or, for the merges {@see YamlAnchors} can bound
 *   (`aliasMerges` of the `merges` are lines `<<: *name`), at most `anchorEntries`: the entries of the largest anchored block,
 *   or `entries` when the text is not of the form in which a block can be told from the text;
 * - `stars`: `*`. An alias is `*name` (`Parser::parseValue` 786, `Inline::evaluateScalar`), and a merge key may hold a list of
 *   them (`<<: [*a, *b, …]`), each copied entry by entry;
 * - `tags`: `!` (`Parser::getLineTag` 1209, `moveAnchorBeforeTag` 1128);
 * - `depthLines`, `depthBytes`, `maxDepth`: a block is cut out of its parent again at every level (`getNextEmbedBlock`
 *   645-740, `parseBlock` 579), so each line is copied once per level it is nested in. The level of a line is the number of
 *   open columns: the leading spaces (`getCurrentLineIndentation` 628) and each `-` followed by a separator (the regex of
 *   `doParse` 174 reads `\s`, which with `/u` is every ASCII whitespace byte and every Unicode space; here: any byte at or
 *   below 0x20 or at or above 0x7F). Blank and comment lines stay in every enclosing block (`getNextEmbedBlock` 689, 722,
 *   729), so they count at the depth of the line before them.
 *   This is the one count that is a bound only with margin: it reads indentation and dashes and nothing else, and an
 *   unindented sequence under a key (`a:` then `- b` at the same column) is a real level more than the columns show, so a
 *   chain of them is up to twice the counted depth. The coefficients of `depthLines` and `depthBytes` carry that factor (the
 *   worst shapes, `seqkey-chain` and `unindent-chain`, measure 0.69 to 0.95 of their memory estimate at the limit);
 * - `runWork`: a run of `k` blanks costs `k * k` in the key regex (`doParse` 227, 247: `.*?` then ` *:`) and in `/[ \t]+#/`
 *   (`Inline` 316, 707; `Parser` 295, 790), on every level of its line.
 */
final class YamlScan
{
    private int $depthLines = 0;
    private int $depthBytes = 0;
    private int $maxDepth = 0;
    private int $runWork = 0;
    /**
     * The columns of the block levels still open, `$depth` of them.
     *
     * @var array<int, int>
     */
    private array $columns = [];
    private int $depth = 0;

    /**
     * Read `$text` once.
     */
    public function __construct(private readonly string $text) {}

    /**
     * The counts of the text.
     *
     * @return array{bytes: int, lines: int, flow: int, tokens: int, entries: int, merges: int, aliasMerges: int, anchorEntries: int, stars: int, tags: int, maxDepth: int, depthLines: int, depthBytes: int, runWork: int}
     */
    public function counts(): array
    {
        $bytes = strlen($this->text);
        $lines = 0;
        for ($pos = 0; $pos < $bytes; $pos = $next + 1) {
            $end = $pos + strcspn($this->text, "\r\n", $pos);
            $next = $end < $bytes && $this->text[$end] === "\r" && ($this->text[$end + 1] ?? '') === "\n" ? $end + 1 : $end;
            $lines++;
            $this->line($pos, $end);
        }
        $flow = substr_count($this->text, ',') + substr_count($this->text, '[') + substr_count($this->text, '{');
        $tokens = substr_count($this->text, ':') + substr_count($this->text, ',') + substr_count($this->text, '-') + $lines;
        $merges = substr_count($this->text, '<<');
        $entries = $tokens + substr_count($this->text, '[') + substr_count($this->text, '{');
        $anchors = $merges > 0 ? (new YamlAnchors($this->text, $entries))->measure() : ['aliasMerges' => 0, 'anchorEntries' => $entries];

        return [
            'bytes' => $bytes,
            'lines' => $lines,
            'flow' => $flow,
            'tokens' => $tokens,
            'merges' => $merges,
            'entries' => $entries,
            'aliasMerges' => $anchors['aliasMerges'],
            'anchorEntries' => $anchors['anchorEntries'],
            'stars' => substr_count($this->text, '*'),
            'tags' => substr_count($this->text, '!'),
            'maxDepth' => $this->maxDepth,
            'depthLines' => $this->depthLines,
            'depthBytes' => $this->depthBytes,
            'runWork' => $this->runWork,
        ];
    }

    /** One line, `$pos` to `$end` (without its terminator). */
    private function line(int $pos, int $end): void
    {
        $indent = strspn($this->text, ' ', $pos, $end - $pos);
        $first = $pos + $indent;
        $size = $end - $pos + 1;
        if ($first >= $end || $this->text[$first] === '#') {
            $this->depthLines += $this->depth;
            $this->depthBytes += $this->depth * $size;

            return;
        }
        $levels = $this->levels($first, $end, $indent);
        $this->maxDepth = max($this->maxDepth, $levels);
        $this->depthLines += $levels;
        $this->depthBytes += $levels * $size;
        if (substr_count($this->text, '  ', $first, $end - $first) + substr_count($this->text, "\t", $first, $end - $first) > 0) {
            $this->blanks($first, $end, $levels);
        }
    }

    /** The levels open at the line whose content starts at `$first`: those at lower columns, itself, and one per `- ` in front of its content. */
    private function levels(int $first, int $end, int $indent): int
    {
        while ($this->depth > 0 && $this->columns[$this->depth - 1] >= $indent) {
            $this->depth--;
        }
        $this->columns[$this->depth++] = $indent;
        $at = $first;
        while ($at < $end && $this->text[$at] === '-' && $at + 1 < $end && $this->separator($this->text[$at + 1])) {
            $at += 1;
            while ($at < $end && $this->separator($this->text[$at])) {
                $at++;
            }
            if ($at < $end) {
                $this->columns[$this->depth++] = $at - $first + $indent;
            }
        }

        return $this->depth;
    }

    /** Whether `$byte` can follow a `-` as the separator of a sequence item: an ASCII whitespace or control byte, or a byte of a Unicode space. */
    private function separator(string $byte): bool
    {
        $code = ord($byte);

        return $code <= 0x20 || $code >= 0x7F;
    }

    /** The runs of blanks of a line that has two in a row: each costs the square of its length on every level of the line. */
    private function blanks(int $first, int $end, int $levels): void
    {
        for ($p = $first; $p < $end; $p++) {
            $p += strcspn($this->text, " \t", $p, $end - $p);
            if ($p >= $end) {
                return;
            }
            $run = strspn($this->text, " \t", $p, $end - $p);
            if ($run > 1) {
                $this->runWork += $levels * $run * $run;
            }
            $p += $run;
        }
    }
}
