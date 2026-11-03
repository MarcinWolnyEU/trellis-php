<?php

declare(strict_types=1);

namespace Trellis\Syntax;

/**
 * Port of src/syntax/sloc.ts (SPEC §5.1 "source size"; conventions §6.3).
 *
 * Source-line classification — the documented handling of multiline
 * literals and comment-only lines.
 *
 * Classification is driven by the shared parse's **token list** (PHP's own
 * lexer), not by regexes: a physical line is `code` when a token other than
 * `T_WHITESPACE`, `T_COMMENT`, `T_DOC_COMMENT`, `T_OPEN_TAG`, `T_CLOSE_TAG`
 * or `T_INLINE_HTML` covers it, `commentOnly` when only comments cover it,
 * and `blank` otherwise. Because tokens and comments are located by the
 * lexer:
 *
 * - every line spanned by a multiline literal (a multi-line string, a
 *   heredoc/nowdoc body) is `code` — the literal is executable content;
 * - every interior line of a multiline block or doc comment is `commentOnly`;
 * - a line holding both code and a trailing comment is `code`;
 * - comment-like text *inside* a string never makes a line a comment, and
 *   code-like text inside a comment never makes one code;
 * - an `<?php` / `?>` tag line and inline HTML are not code (`<?=` is: it
 *   echoes).
 *
 * `total` is the number of line starts (see {@see SourceFile::computeLineStarts()}),
 * so a file ending in a newline has a final blank line and
 * `code + commentOnly + blank === total` always holds.
 */
final class Sloc
{
    public const CODE = 'code';
    public const COMMENT_ONLY = 'commentOnly';
    public const BLANK = 'blank';

    private const COMMENT_TOKENS = [T_COMMENT => true, T_DOC_COMMENT => true];

    /** Non-code, non-comment tokens; id `0` is php-parser's end sentinel. */
    private const PLAIN_TOKENS = [
        0 => true,
        T_WHITESPACE => true,
        T_OPEN_TAG => true,
        T_CLOSE_TAG => true,
        T_INLINE_HTML => true,
    ];

    /**
     * Classify every line of `$sourceFile` (see the class docblock for the
     * rules). The result is indexed by 0-based line number, so contract
     * (1-based) line `n` is `classifyLines($sf)[n - 1]`. Analyzers that need
     * a line-range classification (e.g. per-function SLOC) scan once per file
     * through this method instead of re-scanning per range. `$work` receives
     * the same charge/reserve/release pattern as upstream.
     *
     * @return list<'code'|'commentOnly'|'blank'> one of {@see self::CODE}, {@see self::COMMENT_ONLY}, {@see self::BLANK} per line
     */
    public static function classifyLines(SourceFile $sourceFile, ?SyntaxWork $work = null): array
    {
        $lineStarts = $sourceFile->getLineStarts();
        $lineCount = count($lineStarts);
        $work?->reserve($lineCount * 3);
        $code = self::unmarkedLines($lineCount, $work);
        $comment = $code;
        $work?->charge();
        self::markTokenLines($sourceFile, $code, $comment, $work);
        $kinds = self::foldLineKinds($code, $comment, $lineCount, $work);
        $work?->release($lineCount * 2);

        return $kinds;
    }

    /**
     * Fold a per-line classification into `LineCounts` totals.
     *
     * @return array{total: int, code: int, commentOnly: int, blank: int}
     */
    public static function countLines(SourceFile $sourceFile): array
    {
        $kinds = self::classifyLines($sourceFile);
        $counts = ['total' => count($kinds), 'code' => 0, 'commentOnly' => 0, 'blank' => 0];
        foreach ($kinds as $kind) {
            $counts[$kind]++;
        }

        return $counts;
    }

    /**
     * One unset flag per line (the code and comment flag arrays start from
     * it), one charge per line.
     *
     * @return list<bool>
     */
    private static function unmarkedLines(int $lineCount, ?SyntaxWork $work): array
    {
        $flags = [];
        for ($line = 0; $line < $lineCount; $line++) {
            $work?->charge();
            $flags[] = false;
        }

        return $flags;
    }

    /**
     * Flag the lines every comment token covers in `$comment` and the lines
     * every code token covers in `$code`; plain tokens mark nothing. One
     * charge per token.
     *
     * @param array<int, bool> $code
     * @param array<int, bool> $comment
     */
    private static function markTokenLines(SourceFile $sourceFile, array &$code, array &$comment, ?SyntaxWork $work): void
    {
        foreach ($sourceFile->tokens as $token) {
            if (isset(self::COMMENT_TOKENS[$token->id])) {
                self::markLines($comment, $sourceFile, $token->pos, $token->pos + strlen($token->text), $work);
            } elseif (!isset(self::PLAIN_TOKENS[$token->id])) {
                self::markLines($code, $sourceFile, $token->pos, $token->pos + strlen($token->text), $work);
            }
            $work?->charge();
        }
    }

    /**
     * Each line's kind: `code` wins over `commentOnly`, which wins over
     * `blank`. One charge per line.
     *
     * @param array<int, bool> $code
     * @param array<int, bool> $comment
     * @return list<'code'|'commentOnly'|'blank'>
     */
    private static function foldLineKinds(array $code, array $comment, int $lineCount, ?SyntaxWork $work): array
    {
        $kinds = [];
        for ($line = 0; $line < $lineCount; $line++) {
            $work?->charge();
            $kinds[] = $code[$line] ? self::CODE : ($comment[$line] ? self::COMMENT_ONLY : self::BLANK);
        }

        return $kinds;
    }

    /**
     * Mark every line covered by byte range [`$start`, `$end`) in `$flags`.
     *
     * @param array<int, bool> $flags
     */
    private static function markLines(array &$flags, SourceFile $sourceFile, int $start, int $end, ?SyntaxWork $work): void
    {
        $first = $sourceFile->lineIndexAt($start, $work);
        $last = $sourceFile->lineIndexAt(max($start, $end - 1), $work);
        for ($line = $first; $line <= $last; $line++) {
            $work?->charge();
            $flags[$line] = true;
        }
    }
}
