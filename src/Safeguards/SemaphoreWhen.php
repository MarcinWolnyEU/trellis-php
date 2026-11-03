<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

use Closure;

/**
 * The `when` conditions of a Semaphore file, as Semaphore reads them (no upstream file; round 25). Round 24 read them in the Travis dialect with every
 * keyword free: `tag =~ '.*' and branch = 'main'` could hold, though a run is for a branch, a tag or a pull request and never two of them. The language is
 * Semaphore's own (renderedtext/when: `src/when_lexer.xrl`, `src/when_parser.yrl`, `lib/when/reducer.ex`):
 *
 * - tokens, the longest first and the earlier rule on a tie: `=`, `!=`, `=~`, `!~`; `and`/`AND`, `or`/`OR`; the keywords `branch`, `tag`,
 *   `pull_request`, `result`, `result_reason` (lower or upper case only); `true`/`false` (likewise); a string in single quotes (not empty, no escapes);
 *   numbers; names and `name:` keys, brackets, braces and commas (functions, lists, maps);
 * - `and` and `or` bind alike, from the left; a term is a condition in parentheses, `keyword op 'string'`, `'string' op keyword`, `'string' op 'string'`,
 *   a value alone, or a function;
 * - a run sets one of `branch`, `tag` and `pull_request`, and the two others are the empty text (`waiting_state.ex`); `=~` never matches the empty text
 *   (`value != "" and Regex.match?`), so `!~` always holds of it.
 *
 * Read and evaluated: the keywords `branch` and `tag` compared with a string, or matched with a pattern {@see CiPatterns} reads, strings compared with
 * strings, a value alone (true, a string other than `'false'`, a number not below zero), parentheses, `and` and `or`. Everything else (`pull_request`,
 * which round 24 did not read either, a function such as `change_in()`, `result`, `result_reason`, a list, a map, a keyword as a pattern, a token that
 * is not one) has no tree: the condition is not read, and the block it guards is not credited.
 */
final class SemaphoreWhen
{
    /** The longest condition read. */
    private const MAX_BYTES = 2048;
    /** The tokens, in the order of the lexer's rules (a tie goes to the earlier one). */
    private const TOKENS = [
        'op' => '=~|!~|!=|=',
        'bool' => 'and|AND|or|OR',
        'paren' => '[()]',
        'other' => '[\[\]{},]',
        'keyword' => 'branch|BRANCH|tag|TAG|pull_request|PULL_REQUEST|result|RESULT|result_reason|RESULT_REASON',
        'boolean' => 'true|TRUE|false|FALSE',
        'string' => "'[^']+'",
        'number' => '-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?',
        'name' => '[a-zA-Z][a-zA-Z0-9_\-]*:?',
        'space' => '[ \t\n\r]+',
    ];

    /** @var list<array{0: string, 1: string}> */
    private array $tokens = [];
    private int $p = 0;
    private bool $failed = false;

    /** What a `when` can be in the runs Semaphore makes ({@see CiConditions}: `CAN_BE_TRUE`, `CAN_BE_FALSE`, both, or `UNREAD`). */
    public static function bits(mixed $when): int
    {
        $tree = self::tree($when);
        if ($tree === null) {
            return CiConditions::UNREAD;
        }
        $true = CiConditions::some(false, [[['tree' => $tree], []]], static fn(Closure $holds): bool => $holds(0));
        $false = CiConditions::some(false, [[['tree' => $tree], []]], static fn(Closure $holds): bool => !$holds(0));

        return $true === null || $false === null ? CiConditions::UNREAD : ($true ? CiConditions::CAN_BE_TRUE : 0) | ($false ? CiConditions::CAN_BE_FALSE : 0);
    }

    /**
     * The tree of a condition ({@see CiConditionParser} nodes), or `null` when it is not read. A YAML boolean is what it says.
     *
     * @return array<int, mixed>|null
     */
    public static function tree(mixed $when): ?array
    {
        if (is_bool($when)) {
            return ['const', $when];
        }
        if (!is_string($when) || strlen($when) > self::MAX_BYTES) {
            return null;
        }
        $reader = new self();
        if (!$reader->tokenize($when) || $reader->tokens === []) {
            return null;
        }
        $tree = $reader->expression();

        return $reader->failed || $reader->p !== count($reader->tokens) ? null : $tree;
    }

    /** The tokens of a text, the longest match first; `false` when a part of it is no token. */
    private function tokenize(string $text): bool
    {
        for ($i = 0, $n = strlen($text); $i < $n; $i += $length) {
            $length = 0;
            $kind = '';
            foreach (self::TOKENS as $name => $pattern) {
                if (preg_match('#\G(?:' . $pattern . ')#', $text, $m, 0, $i) === 1 && strlen($m[0]) > $length) {
                    [$kind, $length] = [$name, strlen($m[0])];
                }
            }
            if ($length === 0) {
                return false;
            }
            $kind === 'space' || $this->tokens[] = [$kind, substr($text, $i, $length)];
        }

        return true;
    }

    /**
     * `term (bool term)*`, from the left, `and` and `or` alike.
     *
     * @return array<int, mixed>
     */
    private function expression(): array
    {
        $node = $this->term();
        $operators = [];
        while (($this->tokens[$this->p][0] ?? '') === 'bool') {
            $operator = strtolower($this->tokens[$this->p++][1]);
            $operators[$operator] = true;
            $node = [$operator, $node, $this->term()];
        }
        // (round 25: `and` and `or` side by side without parentheses bind from the left here, and before each other elsewhere; round 24 read them in
        // the Travis dialect, so such a condition is not read, and credit does not go up)
        $this->failed = $this->failed || count($operators) > 1;

        return $node;
    }

    /** @return array<int, mixed> */
    private function term(): array
    {
        [$kind, $text] = $this->tokens[$this->p++] ?? ['', ''];
        if ([$kind, $text] === ['paren', '(']) {
            return $this->group();
        }
        $operator = ($this->tokens[$this->p][0] ?? '') === 'op' ? $this->tokens[$this->p][1] : null;
        if ($operator !== null && in_array($kind, ['keyword', 'string'], true)) {
            $this->p++;

            return $this->comparison([$kind, $text], $operator, $this->tokens[$this->p++] ?? ['', '']);
        }

        return $this->value($kind, $text);
    }

    /**
     * An expression in parentheses, after its `(`.
     *
     * @return array<int, mixed>
     */
    private function group(): array
    {
        $node = $this->expression();
        $this->failed = $this->failed || ($this->tokens[$this->p++] ?? null) !== ['paren', ')'];

        return $node;
    }

    /**
     * A value alone: true, a string other than `'false'`, a number not below zero.
     *
     * @return array<int, mixed>
     */
    private function value(string $kind, string $text): array
    {
        return match ($kind) {
            'boolean' => ['const', strtolower($text) === 'true'],
            'string' => ['const', self::text($text) !== 'false'],
            'number' => ['const', (float) $text >= 0],
            default => $this->fail(),
        };
    }

    /**
     * `keyword op 'string'`, `'string' op keyword` (a comparison only: the keyword would be the pattern), `'string' op 'string'` (a comparison only).
     *
     * @param array{0: string, 1: string} $left
     * @param array{0: string, 1: string} $right
     * @return array<int, mixed>
     */
    private function comparison(array $left, string $operator, array $right): array
    {
        $match = $operator === '=~' || $operator === '!~';
        $a = $this->operand($left);
        $b = $this->operand($right);
        if (!self::readable($left[0], $right[0], $match) || $a === null || $b === null) {
            return $this->fail();
        }
        if ($match) {
            return $this->pattern($a, (string) $b[1], $operator === '!~');
        }

        return $a[0] === 'var' ? ['eq', $operator === '!=', $a, $b] : ['eq', $operator === '!=', $b, $a];
    }

    /** Whether the kinds of the two sides of a comparison are read: a pattern only after a keyword, a keyword only beside `=` and `!=`. */
    private static function readable(string $left, string $right, bool $match): bool
    {
        return $right === 'string' ? !$match || $left === 'keyword' : $right === 'keyword' && $left === 'string' && !$match;
    }

    /**
     * `keyword =~ 'pattern'` (or `!~`): the pattern in the subset {@see CiPatterns} reads, which never matches the empty text here.
     *
     * @param array{0: string, 1: string} $keyword
     * @return array<int, mixed>
     */
    private function pattern(array $keyword, string $pattern, bool $negate): array
    {
        $compiled = CiPatterns::compile($pattern);
        $samples = $compiled === null ? null : CiPatterns::samples($pattern, $compiled);

        return $samples === null ? $this->fail() : ['match', $negate, $keyword, $compiled, $samples, true];
    }

    /**
     * A keyword as the variable it is read as, a string as its text; `null` for a keyword that is not read (`result`, `result_reason`).
     *
     * @param array{0: string, 1: string} $token
     * @return array{0: string, 1: string}|null
     */
    private function operand(array $token): ?array
    {
        if ($token[0] === 'string') {
            return ['lit', self::text($token[1])];
        }
        $name = 'semaphore.' . strtolower($token[1]);

        // (round 25: `pull_request` is not read, as in round 24, which did not raise credit over it: a condition that names it costs the credit)
        return in_array($name, CiConditions::SEMAPHORE_KEYWORDS, true) ? ['var', $name] : null;
    }

    /** The text of a string token. */
    private static function text(string $token): string
    {
        return substr($token, 1, -1);
    }

    /** @return array<int, mixed> */
    private function fail(): array
    {
        $this->failed = true;

        return ['const', false];
    }
}
