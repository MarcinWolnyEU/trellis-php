<?php

declare(strict_types=1);

namespace Trellis\Syntax;

use PhpParser\Node;
use PhpParser\Token;

/**
 * Peer of upstream's `ts.SourceFile` (src/syntax/parse.ts): the one shared
 * parse of a single file — source text, AST, token list and line map.
 *
 * - `$statements` is the php-parser AST **after** `NameResolver`
 *   (`preserveOriginalNames: true`, `replaceNodes: true`): class-like
 *   references are `Name\FullyQualified` carrying an `originalName`
 *   attribute; class-like/function/constant declarations carry php-parser's
 *   `namespacedName` property; unqualified function/constant names that PHP
 *   resolves at runtime (global fallback) stay `Name` with a
 *   `namespacedName` attribute. Special class names (`self`, `static`,
 *   `parent`) stay unresolved `Name`s. Declared names (`Identifier`s) are
 *   untouched. Every node carries a `parent` attribute
 *   (`ParentConnectingVisitor`; top-level statements have none), so
 *   analyzers can walk upward.
 * - `$tokens` is exactly `$parser->getTokens()` for this parse
 *   (`PhpParser\Token`: `id`, `text`, `line`, `pos` byte offset). Node
 *   `startTokenPos`/`endTokenPos` attributes index into it. The final token is
 *   php-parser's sentinel (id `0`, text `"\0"`) — skip it when streaming.
 */
final class SourceFile
{
    /**
     * @param list<Node\Stmt> $statements
     * @param list<Token> $tokens
     * @param list<int> $lineStarts byte offsets of every line start (first is 0)
     */
    public function __construct(
        public readonly string $fileName,
        public readonly string $text,
        public readonly array $statements,
        public readonly array $tokens,
        private readonly array $lineStarts,
    ) {}

    /**
     * Line starts per PHP's lexer: `\r\n`, a lone `\r` and `\n` each end a
     * line. An empty text has one line; a text ending in a newline has a final
     * empty line.
     *
     * @return list<int>
     */
    public static function computeLineStarts(string $text): array
    {
        $starts = [0];
        if (preg_match_all('/\r\n|\r|\n/', $text, $matches, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($matches[0] as [$break, $offset]) {
                $starts[] = $offset + strlen($break);
            }
        }

        return $starts;
    }

    /** @return list<int> */
    public function getLineStarts(): array
    {
        return $this->lineStarts;
    }

    /** 1-based line containing byte `$offset` (clamped to the text). */
    public function lineAt(int $offset): int
    {
        return $this->lineIndexAt($offset) + 1;
    }

    /**
     * 0-based index into {@see getLineStarts()} of the line containing byte
     * `$offset` (clamped to the text), by binary search. `$work` is charged
     * once per search step.
     */
    public function lineIndexAt(int $offset, ?SyntaxWork $work = null): int
    {
        $offset = max(0, min($offset, strlen($this->text)));
        $lo = 0;
        $hi = count($this->lineStarts) - 1;
        while ($lo < $hi) {
            $work?->charge();
            $mid = ($lo + $hi + 1) >> 1;
            if ($this->lineStarts[$mid] <= $offset) {
                $lo = $mid;
            } else {
                $hi = $mid - 1;
            }
        }

        return $lo;
    }

    /**
     * 1-based `['line', 'column']` of byte `$offset`. The column counts UTF-16
     * code units (upstream's string offsets) from the line start; invalid
     * UTF-8 counts one unit per substituted byte sequence.
     *
     * @return array{line: int, column: int}
     */
    public function positionAt(int $offset): array
    {
        $offset = max(0, min($offset, strlen($this->text)));
        $index = $this->lineIndexAt($offset);
        $start = $this->lineStarts[$index];
        $prefix = substr($this->text, $start, $offset - $start);

        return ['line' => $index + 1, 'column' => self::utf16Length($prefix) + 1];
    }

    private static function utf16Length(string $bytes): int
    {
        if (preg_match('/[\x80-\xFF]/', $bytes) !== 1) {
            return strlen($bytes);
        }

        return intdiv(strlen(mb_convert_encoding($bytes, 'UTF-16LE', 'UTF-8')), 2);
    }
}
