<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * The tree of a GitLab `rules: if:` or of a Travis condition, for {@see CiConditions} (no upstream file; the tokens of round 23, a tree since round 24).
 * A condition is read by an exact allow-list, and one that is not on it has **no tree**: `null`, and what depends on it is not credited (round 23 took
 * such a condition for one that "can be either").
 *
 * - GitLab (`rules:if`, `only: variables:`): `$VAR` and `${VAR}`, strings in either quote, `null`, `==`, `!=`, `=~` and `!~` with a `/pattern/` of
 *   {@see CiPatterns}, `&&` before `||`, parentheses. There is no `!`.
 * - Travis (travis-conditions): `env(VAR)`, the attributes of a build (`branch`, `type`, `os`, …), quoted strings and bare words, `=`, `==`, `!=`, `=~`,
 *   `~=` and `!~` (the pattern in slashes, quoted, or one bare word), `IN (…)`, `NOT IN (…)`, `IS [NOT] present|blank`, `NOT`, `AND` before `OR`,
 *   parentheses, `true` and `false`.
 *
 * A node is a list: `['or'|'and', left, right]`, `['not', node]`, `['eq', negate, a, b]`, `['match', negate, a, pcre, samples]`, `['in', negate, a, items]`,
 * `['is', negate, a]` (is present), `['truth', a]`, `['const', bool]`; an operand is `['lit', text|null]` or `['var', name]` (a Travis attribute is the
 * variable `@name`).
 *
 * @phpstan-type Node array<int, mixed>
 */
final class CiConditionParser
{
    /** The longest condition read. */
    public const MAX_BYTES = 2048;
    private const GITLAB_RE = '~\s+|(?<op>&&|\|\||[()]|==|!=|=\~|!\~)|\$(?:(?<var>[A-Za-z_]\w*)|\{(?<bvar>[A-Za-z_]\w*)\})|"(?<dq>[^"]*)"|\x27(?<sq>[^\x27]*)\x27|(?<null>null)\b|/(?<re>(?:[^/\\\\]|\\\\.)+)/(?<flags>[a-z]*)~A';
    private const TRAVIS_RE = '~\s+|(?<op>&&|\|\||[()]|==|!=|=\~|\~=|!\~|=|!|,)|env\(\s*(?<var>[A-Za-z_]\w*)\s*\)|"(?<dq>[^"]*)"|\x27(?<sq>[^\x27]*)\x27|/(?<re>(?:[^/\\\\]|\\\\.)+)/|(?<word>[^\s"\x27,=!()&|\~]+)~Ai';
    /** The words of a Travis condition that are operators. */
    private const KEYWORDS = ['and' => '&&', 'or' => '||', 'not' => '!', 'is' => 'is', 'in' => 'in'];
    /** The attributes of a build that a Travis condition reads. */
    private const TRAVIS_ATTRIBUTES = 'type repo head_repo os dist group sudo language sender fork branch head_branch tag commit_message';
    private const COMPARISONS = ['==' => ['eq', false], '=' => ['eq', false], '!=' => ['eq', true], '=~' => ['match', false], '~=' => ['match', false], '!~' => ['match', true]];

    /** @var list<array{0: string, 1: mixed}> the tokens: a kind (`op`, `lit`, `var`, `pattern`) and what it holds */
    private array $tokens = [];
    private int $p = 0;
    private bool $failed = false;

    private function __construct(private readonly bool $travis) {}

    /**
     * The tree of a condition, or `null` when it is not one of the forms that are read. A boolean (Travis: `if: false`) is a constant; no condition at
     * all (`null`) is the constant `true`.
     *
     * @return Node|null
     */
    public static function parse(mixed $text, bool $travis): ?array
    {
        if ($text === null || (is_bool($text) && $travis)) {
            return ['const', $text ?? true];
        }

        return is_string($text) && strlen($text) <= self::MAX_BYTES ? self::tree($text, $travis) : null;
    }

    /** @return Node|null */
    private static function tree(string $text, bool $travis): ?array
    {
        $reader = new self($travis);
        if (!$reader->tokenize($text) || $reader->tokens === []) {
            return null;
        }
        $tree = $reader->or();

        return $reader->failed || $reader->p !== count($reader->tokens) ? null : $tree;
    }

    private function tokenize(string $text): bool
    {
        for ($i = 0, $n = strlen($text); $i < $n; $i += strlen($m[0])) {
            if (preg_match($this->travis ? self::TRAVIS_RE : self::GITLAB_RE, $text, $m, PREG_UNMATCHED_AS_NULL, $i) !== 1) {
                return false;
            }
            foreach (['op', 'var', 'bvar', 'dq', 'sq', 'null', 're', 'word'] as $group) {
                if (isset($m[$group])) {
                    $this->tokens[] = self::token($group, $m[$group], $m['flags'] ?? '', $this->travis);
                }
            }
        }

        return true;
    }

    /**
     * One token: an operator (the words `AND`, `OR`, `NOT`, `IS` and `IN` of a Travis condition are operators), a text that is written out, a variable
     * (an attribute of a Travis build is the variable `@name`), or a pattern.
     *
     * @return array{0: string, 1: mixed}
     */
    private static function token(string $group, string $text, string $flags, bool $travis = false): array
    {
        return match ($group) {
            'word' => self::word($text),
            'op' => ['op', $text],
            // (round 25: GitLab's lexeme `Pattern::PATTERN` takes two characters at least: `/./` is an invalid expression)
            're' => strlen($text) < 2 && !$travis ? ['unread', $text] : ['pattern', [$text, $flags]],
            'null' => ['lit', null],
            'var', 'bvar' => ['var', $text],
            default => ['lit', $text],
        };
    }

    /**
     * A word: an operator, an attribute of a Travis build, or a text.
     *
     * @return array{0: string, 1: mixed}
     */
    private static function word(string $text): array
    {
        $lower = strtolower($text);
        if (isset(self::KEYWORDS[$lower])) {
            return ['op', self::KEYWORDS[$lower]];
        }
        // (round 25: `draft` is an attribute of travis-conditions too (`parser.rb` VAR); it is not evaluated, and a condition that reads it is not read)
        if ($lower === 'draft') {
            return ['unread', $text];
        }

        return in_array($lower, explode(' ', self::TRAVIS_ATTRIBUTES), true) ? ['var', '@' . $lower] : ['lit', in_array($lower, ['true', 'false'], true) ? $lower : $text];
    }

    /** @return Node */
    private function or(): array
    {
        $node = $this->and();
        while ($this->take('||')) {
            $node = ['or', $node, $this->and()];
        }

        return $node;
    }

    /** @return Node */
    private function and(): array
    {
        $node = $this->not();
        while ($this->take('&&')) {
            $node = ['and', $node, $this->not()];
        }

        return $node;
    }

    /**
     * A negation (`NOT` of a Travis condition; GitLab has none: a `!` there is no token), or a condition in parentheses, or a comparison.
     *
     * @return Node
     */
    private function not(): array
    {
        if ($this->take('!')) {
            return ['not', $this->not()];
        }
        if ($this->take('(')) {
            $node = $this->or();
            $this->failed = !$this->take(')') || $this->failed;

            return $node;
        }

        return $this->comparison($this->operand());
    }

    /** Whether the token `$ahead` tokens on is this operator. */
    private function next(string $operator, int $ahead = 0): bool
    {
        return ($this->tokens[$this->p + $ahead] ?? null) === ['op', $operator];
    }

    /** Whether the next token is this operator; it is taken when it is. */
    private function take(string $operator): bool
    {
        $is = $this->next($operator);
        $this->p += (int) $is;

        return $is;
    }

    /**
     * What follows a value: a predicate (`IS [NOT] present|blank`, `[NOT] IN (…)`), a comparison, or nothing (the value alone).
     *
     * @param array{0: string, 1: mixed} $left
     * @return Node
     */
    private function comparison(array $left): array
    {
        $negate = $this->next('!') && $this->next('in', 1) && $this->take('!');
        if ($this->take('in')) {
            return ['in', $negate, $left, $this->items()];
        }
        if ($this->take('is')) {
            return $this->is($left);
        }
        foreach (self::COMPARISONS as $operator => [$kind, $negated]) {
            if ($this->take($operator)) {
                return $kind === 'eq' ? ['eq', $negated, $left, $this->operand()] : $this->match($negated, $left);
            }
        }

        return ['truth', $left];
    }

    /**
     * `x IS [NOT] present` and `x IS [NOT] blank`.
     *
     * @param array{0: string, 1: mixed} $left
     * @return Node
     */
    private function is(array $left): array
    {
        $negate = $this->take('!');
        [$kind, $what] = $this->tokens[$this->p++] ?? ['', ''];
        $what = $kind === 'lit' && is_string($what) ? strtolower($what) : '';
        $this->failed = $this->failed || !in_array($what, ['present', 'blank'], true);

        return ['is', $negate !== ($what === 'blank'), $left];
    }

    /**
     * The values of `IN (a, b, …)`.
     *
     * @return list<array{0: string, 1: mixed}>
     */
    private function items(): array
    {
        $this->failed = !$this->take('(') || $this->failed;
        $items = [];
        do {
            $items[] = $this->operand();
        } while (!$this->failed && $this->take(','));
        $this->failed = !$this->take(')') || $this->failed;

        return $items;
    }

    /**
     * `value =~ pattern`: the pattern in slashes, or (Travis) a quoted string or one bare word; one that {@see CiPatterns} does not read fails the condition.
     *
     * @param array{0: string, 1: mixed} $left
     * @return Node
     */
    private function match(bool $negate, array $left): array
    {
        [$kind, $held] = $this->tokens[$this->p++] ?? ['', ''];
        [$pattern, $flags] = $kind === 'pattern' && is_array($held) ? $held : [$this->travis && $kind === 'lit' ? $held : null, ''];
        $compiled = is_string($pattern) ? CiPatterns::compile($pattern, (string) $flags) : null;
        $samples = $compiled === null ? null : CiPatterns::samples((string) $pattern, $compiled);
        $this->failed = $this->failed || $samples === null;

        return ['match', $negate, $left, $compiled, $samples ?? []];
    }

    /**
     * The next token as a value: a text that is written out or a variable.
     *
     * @return array{0: string, 1: mixed}
     */
    private function operand(): array
    {
        $token = $this->tokens[$this->p++] ?? ['', ''];
        $this->failed = $this->failed || !in_array($token[0], ['lit', 'var'], true);

        return $token;
    }
}
