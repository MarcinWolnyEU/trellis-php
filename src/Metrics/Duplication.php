<?php

declare(strict_types=1);

namespace Trellis\Metrics;

use Trellis\Syntax\FileSyntax;
use Trellis\Syntax\SourceFile;
use Trellis\Syntax\SyntaxWork;

/**
 * Port of src/metrics/duplication.ts (SPEC §5.3, trellis-6e4c; conventions
 * §6.4) — trellis's own normalized-token clone detector over the shared
 * syntax inventory. No runtime dependency: the shared parse's token list
 * yields the token stream, and detection uses bounded induced suffix sorting
 * and LCP intervals over it.
 *
 * This class holds the detection **contract** (budgets, minimums, shapes)
 * and the token-stream collector; the matching engine lives in
 * {@see DuplicationCandidate}, with the stable entry point in
 * {@see DuplicationDetect} and bounded group finalization in
 * {@see DuplicationFinalize}.
 *
 * Documented semantics (fixed by the trellis-5a91 decision, SPEC §5.3):
 *
 * - **Token stream** (conventions §6.4): the shared parse's PHP tokens
 *   (`SourceFile::$tokens`, PHP's own lexer) in document order, skipping
 *   `T_WHITESPACE`, `T_COMMENT`, `T_DOC_COMMENT`, `T_OPEN_TAG`, `T_CLOSE_TAG`,
 *   `T_INLINE_HTML`, `T_BAD_CHARACTER` and php-parser's id-0 end sentinel.
 *   PHP's native lexer is exact, so upstream's AST leaf walk (which avoided a
 *   template-literal re-scan problem) has no counterpart.
 * - **Normalization**: identifiers (`T_STRING` except case-insensitive
 *   `true`/`false`/`null`, `T_VARIABLE`, `T_NAME_QUALIFIED`,
 *   `T_NAME_FULLY_QUALIFIED`, `T_NAME_RELATIVE`) map to one placeholder
 *   ({@see self::IDENTIFIER_KIND}); literals (`T_LNUMBER`, `T_DNUMBER`,
 *   `T_CONSTANT_ENCAPSED_STRING`, `T_ENCAPSED_AND_WHITESPACE`, `T_NUM_STRING`)
 *   map to one placeholder ({@see self::LITERAL_KIND}); `true`/`false`/`null`
 *   keep their lowercased identity as three distinct reserved kinds (peer of
 *   the TS keyword kinds); every other token keeps its token id (single-char
 *   tokens: the character code). This detects exact (type-1) and
 *   identifier/literal-renamed (type-2) clones. Near clones (type-3) are out
 *   of scope: a divergence splits a match into maximal exact-normalized runs,
 *   each reported independently.
 * - **Minimum clone size** (calibrated by trellis-e924):
 *   {@see self::DUPLICATION_MIN_TOKENS} normalized tokens **and**
 *   {@see self::DUPLICATION_MIN_LINES} lines, both required, per member.
 * - **Grouping**: a clone group is the set of ranges sharing one identical
 *   normalized token sequence (content identity), with at least two members
 *   after dropping same-file token-contained members; there is no transitive
 *   pairwise merging. A group whose every member is token-contained in
 *   members of other groups is subsumed and dropped (the shared region of
 *   two overlapping clones is not a third clone). Within-file repeats count
 *   as clones.
 * - **Ranges** are token-exact maximal runs; a reported line range may
 *   overhang a partial boundary line (accepted semantics, matching both jscpd
 *   engines). A token's end line is the line of its last byte (a heredoc
 *   start token `<<<EOT\n` ends on its own line).
 * - **Bounded feasibility**: a budget declares a token count and a
 *   match-work budget; exhaustion trips `incomplete` with the reason — never
 *   a silent clean result.
 *
 * Detection runs **per source set** (the caller passes one set's streams);
 * token streams are never matched across sets. Ordering is deterministic:
 * groups and members are sorted by location, never by filesystem enumeration
 * or hash-map order.
 *
 * Shapes (plain arrays, upstream key order):
 *
 * - DuplicationBudget: `['maxTokens' => int, 'maxMatchWork' => int]`.
 * - BudgetExhaustion: `['kind' => 'token-count'|'match-work'|'stream-count'|
 *   'working-cells'|'group-count'|'occurrence-count'|'phase-work'|'cancelled',
 *   'limit' => int, 'phase' => string]` (`phase` present on every v2 failure).
 * - CloneMember: `['path' => string, 'range' => ['start' => ['line' => int],
 *   'end' => ['line' => int]], 'tokenCount' => int, 'lineCount' => int]` —
 *   1-based line range (may overhang a partial boundary line); `tokenCount`
 *   equal across a group's members; `lineCount` = `end - start + 1`.
 * - CloneGroup: `['id' => string, 'tokenCount' => int, 'members' => list<CloneMember>]`
 *   — stable `clone-group-<n>` id assigned after deterministic sorting;
 *   members sorted by path, then start line, then end line.
 * - CloneDetection: `['groups' => list<CloneGroup>, 'tokenCount' => int,
 *   'exhaustion' => BudgetExhaustion|null]`.
 */
final class Duplication
{
    /**
     * Minimum normalized-token run for a clone member (SPEC §5.3). Calibrated
     * from 50 to 100 by trellis-e924.
     */
    public const DUPLICATION_MIN_TOKENS = 100;

    /** Minimum line span for a clone member (SPEC §5.3). */
    public const DUPLICATION_MIN_LINES = 3;

    /**
     * Frozen input/work ceilings; callers may lower them, never disable or
     * raise them. Work-accounting v2 charges the complete pipeline.
     */
    public const DEFAULT_DUPLICATION_BUDGET = ['maxTokens' => 2_000_000, 'maxMatchWork' => 100_000_000];

    /** The one identifier placeholder kind. */
    public const IDENTIFIER_KIND = T_STRING;

    /** The one literal placeholder kind. */
    public const LITERAL_KIND = T_CONSTANT_ENCAPSED_STRING;

    /** Reserved kinds for lowercased `true` / `false` / `null` (above every PHP token id). */
    public const TRUE_KIND = 0x10001;
    public const FALSE_KIND = 0x10002;
    public const NULL_KIND = 0x10003;

    /**
     * php-parser's compatibility token ids are negative (only emitted by an
     * emulating lexer, never by the host lexer the shared parse uses); they
     * map to `COMPAT_KIND_BASE + |id|` so kinds stay nonnegative.
     */
    public const COMPAT_KIND_BASE = 0x20000;

    /** Tokens that never enter the stream; id `0` is php-parser's end sentinel. */
    private const SKIPPED = [
        0 => true,
        T_WHITESPACE => true,
        T_COMMENT => true,
        T_DOC_COMMENT => true,
        T_OPEN_TAG => true,
        T_CLOSE_TAG => true,
        T_INLINE_HTML => true,
        T_BAD_CHARACTER => true,
    ];

    /**
     * Token ids that normalize to a placeholder: identifiers to
     * {@see self::IDENTIFIER_KIND} (`T_STRING` handled separately, for the
     * keyword literals), literals to {@see self::LITERAL_KIND}.
     */
    private const PLACEHOLDERS = [
        T_VARIABLE => self::IDENTIFIER_KIND,
        T_NAME_QUALIFIED => self::IDENTIFIER_KIND,
        T_NAME_FULLY_QUALIFIED => self::IDENTIFIER_KIND,
        T_NAME_RELATIVE => self::IDENTIFIER_KIND,
        T_LNUMBER => self::LITERAL_KIND,
        T_DNUMBER => self::LITERAL_KIND,
        T_CONSTANT_ENCAPSED_STRING => self::LITERAL_KIND,
        T_ENCAPSED_AND_WHITESPACE => self::LITERAL_KIND,
        T_NUM_STRING => self::LITERAL_KIND,
    ];

    private const KEYWORD_LITERALS = ['true' => self::TRUE_KIND, 'false' => self::FALSE_KIND, 'null' => self::NULL_KIND];

    /** Lexer tokens per collection block (charges and the ceiling check settle per block). */
    private const COLLECTION_BLOCK = 512;

    private static ?TokenCollectionWork $untracked = null;

    /**
     * Normalize one lexer token per the documented rules, or `null` when the
     * token never enters the stream.
     */
    public static function normalizeToken(int $id, string $text): ?int
    {
        if (isset(self::SKIPPED[$id])) {
            return null;
        }
        if ($id === T_STRING) {
            $length = strlen($text);
            if ($length === 4 || $length === 5) {
                return self::KEYWORD_LITERALS[strtolower($text)] ?? self::IDENTIFIER_KIND;
            }

            return self::IDENTIFIER_KIND;
        }

        return self::PLACEHOLDERS[$id] ?? ($id < 0 ? self::COMPAT_KIND_BASE - $id : $id);
    }

    /** The untracked collector entry point (no budget). */
    public static function collectTokenStream(FileSyntax $file): TokenStream
    {
        self::$untracked ??= new class implements TokenCollectionWork {
            public function charge(int $units = 1): void {}

            public function reserve(int $cells): void {}

            public function release(int $cells): void {}

            public function token(): void {}

            public function tokens(int $count): void {}
        };

        return self::collectTokens($file, self::$untracked);
    }

    /** The same collector with candidate-owned operation and storage accounting. */
    public static function collectControlledTokens(FileSyntax $file, TokenCollectionWork $work): TokenStream
    {
        return self::collectTokens($file, $work);
    }

    /**
     * Preserve familiar budget names while locating every v2 failure in its
     * phase.
     *
     * @param array{phase: string, kind: string, limit: int}|null $stop
     * @return array{kind: string, limit: int, phase: string}|null
     */
    public static function locateBudgetExhaustion(?array $stop): ?array
    {
        if ($stop === null) {
            return null;
        }
        $kinds = [
            'maxTokens' => 'token-count',
            'maxMatchWork' => 'match-work',
            'maxStreams' => 'stream-count',
            'maxWorkingCells' => 'working-cells',
            'maxGroups' => 'group-count',
            'maxOccurrences' => 'occurrence-count',
            'phase-work' => 'phase-work',
            'cancelled' => 'cancelled',
        ];

        return ['kind' => $kinds[$stop['kind']], 'limit' => $stop['limit'], 'phase' => $stop['phase']];
    }

    /**
     * Collect the normalized token stream of one parsed file: one pass over
     * the shared token list. Charges: one unit per visited lexer token, two per
     * appended token (kind + location), the token ceiling and three reserved
     * cells per appended token ({@see TokenCollectionWork::tokens()}), and one
     * unit per line-map search step for the rare multi-line token. The lexer
     * list is processed in blocks of {@see self::COLLECTION_BLOCK} tokens whose
     * ceiling check and charges are settled when the block ends (upstream
     * checks per token; a block appends at most that many tokens beyond a
     * tripped ceiling, and the observed count still stops at the first token
     * beyond it).
     */
    private static function collectTokens(FileSyntax $file, TokenCollectionWork $work): TokenStream
    {
        $sourceFile = $file->sourceFile;
        $count = count($sourceFile->tokens);
        $kinds = [];
        $startLines = [];
        $endLines = [];
        for ($from = 0; $from < $count; $from += self::COLLECTION_BLOCK) {
            $to = min($count, $from + self::COLLECTION_BLOCK);
            $emitted = self::collectBlock($sourceFile, $from, $to, $kinds, $startLines, $endLines, $work);
            $work->tokens($emitted);
            $work->charge($to - $from + 2 * $emitted);
        }

        return new TokenStream($file->path, $file->packagePath, $file->sourceSet, $kinds, $startLines, $endLines);
    }

    /**
     * Append the normalized kind, start line and end line of every
     * stream-entering lexer token in [`$from`, `$to`); returns how many were
     * appended. Only a multi-line token's line-map search charges here; the
     * block's visit and append charges are settled by the caller.
     *
     * @param list<int> $kinds
     * @param list<int> $startLines
     * @param list<int> $endLines
     */
    private static function collectBlock(
        SourceFile $sourceFile,
        int $from,
        int $to,
        array &$kinds,
        array &$startLines,
        array &$endLines,
        TokenCollectionWork $work,
    ): int {
        $tokens = $sourceFile->tokens;
        $emitted = 0;
        for ($i = $from; $i < $to; $i++) {
            $token = $tokens[$i];
            $id = $token->id;
            if (isset(self::SKIPPED[$id])) {
                continue;
            }
            $emitted++;
            $text = $token->text;
            if ($id === T_STRING) {
                $length = strlen($text);
                $kinds[] = ($length === 4 || $length === 5)
                    ? (self::KEYWORD_LITERALS[strtolower($text)] ?? self::IDENTIFIER_KIND)
                    : self::IDENTIFIER_KIND;
            } else {
                $kinds[] = self::PLACEHOLDERS[$id] ?? ($id < 0 ? self::COMPAT_KIND_BASE - $id : $id);
            }
            $line = $token->line;
            $startLines[] = $line;
            $endLines[] = strpbrk($text, "\r\n") === false
                ? $line
                : self::lastByteLine($sourceFile, $token->pos + strlen($text) - 1, $work);
        }

        return $emitted;
    }

    private static function lastByteLine(SourceFile $sourceFile, int $offset, SyntaxWork $work): int
    {
        return $sourceFile->lineIndexAt($offset, $work) + 1;
    }
}
