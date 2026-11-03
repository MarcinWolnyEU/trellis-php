<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * Whether the `${{ … }}` expressions of a workflow are well formed (no upstream file; round 25). GitHub parses every expression of a workflow when it
 * reads the file, and one that does not parse "creates a parse error that prevents your workflow from running": a workflow with `${{ github.event. }}`
 * runs no job. The grammar read here is GitHub's (docs, "Evaluate expressions in workflows and actions"): literals (`null`, booleans, numbers, strings in
 * single quotes with `''` for a quote), context paths (`a.b`, `a['b']`, `a.*.b`), function calls, `!`, `<`, `<=`, `>`, `>=`, `==`, `!=`, `&&`, `||`
 * and parentheses. An expression that is not closed, or that is not of that grammar, refuses the file.
 */
final class GithubExpressions
{
    private const TOKEN_RE = '~\G\s*(?:(?<num>[-+]?(?:0x[0-9a-fA-F]+|0o[0-7]+|(?:\d+\.?\d*|\.\d+)(?:[eE][-+]?\d+)?|Infinity|NaN)(?![\w.]))|(?<str>\'(?:[^\']|\'\')*\')'
        . '|(?<id>[A-Za-z_][\w-]*)|(?<op>==|!=|<=|>=|&&|\|\||[<>!().\[\],*]))~A';

    /** @var list<array{0: string, 1: string}> */
    private array $tokens = [];
    private int $p = 0;

    /** Why an expression of a string of the value (its keys too) is refused, or `null`. Every node is charged. */
    public static function malformed(mixed $value, CiBudget $budget): ?string
    {
        $budget->node();
        if (is_array($value)) {
            foreach ($value as $key => $inner) {
                $wrong = (is_string($key) ? self::text($key, $budget) : null) ?? self::malformed($inner, $budget);
                if ($wrong !== null) {
                    return $wrong;
                }
            }

            return null;
        }

        return is_string($value) ? self::text($value, $budget) : null;
    }

    private static function text(string $text, CiBudget $budget): ?string
    {
        // (round 29: the bytes of a string of the file read for each item of a list, CiRegex::bytes())
        CiRegex::bytes(strlen($text));
        $offset = 0;
        while (($start = strpos($text, '${{', $offset)) !== false) {
            $budget->node();
            $end = self::closing($text, $start + 3);
            if ($end === null) {
                return 'an expression ${{ … }} is not closed';
            }
            if (!self::wellFormed(substr($text, $start + 3, $end - $start - 3))) {
                return 'an expression ${{ … }} is not one GitHub parses';
            }
            $offset = $end + 2;
        }

        return null;
    }

    /** Where the `}}` that closes an expression stands (outside its strings), or `null`. */
    private static function closing(string $text, int $from): ?int
    {
        for ($i = $from, $n = strlen($text); $i < $n - 1; $i++) {
            if ($text[$i] === "'") {
                $close = strpos($text, "'", $i + 1);
                while ($close !== false && ($text[$close + 1] ?? '') === "'") {
                    $close = strpos($text, "'", $close + 2);
                }
                if ($close === false) {
                    return null;
                }
                $i = $close;
            } elseif ($text[$i] === '}' && $text[$i + 1] === '}') {
                return $i;
            }
        }

        return null;
    }

    private static function wellFormed(string $inner): bool
    {
        $reader = new self();
        for ($i = 0, $n = strlen($inner); $i < $n;) {
            if (trim(substr($inner, $i)) === '') {
                break;
            }
            if (preg_match(self::TOKEN_RE, $inner, $m, PREG_UNMATCHED_AS_NULL, $i) !== 1) {
                return false;
            }
            foreach (['num', 'str', 'id', 'op'] as $kind) {
                if (isset($m[$kind])) {
                    $reader->tokens[] = [$kind, $m[$kind]];
                }
            }
            $i += strlen($m[0]);
        }

        return $reader->tokens !== [] && $reader->or() && $reader->p === count($reader->tokens);
    }

    private function or(): bool
    {
        return $this->chain(['||', '&&', '==', '!=', '<', '<=', '>', '>=']);
    }

    /** @param list<string> $operators */
    private function chain(array $operators): bool
    {
        if (!$this->unary()) {
            return false;
        }
        while (in_array($this->peek('op'), $operators, true)) {
            $this->p++;
            if (!$this->unary()) {
                return false;
            }
        }

        return true;
    }

    private function unary(): bool
    {
        while ($this->peek('op') === '!') {
            $this->p++;
        }

        return $this->primary();
    }

    private function primary(): bool
    {
        [$kind, $text] = $this->tokens[$this->p++] ?? ['', ''];
        if ([$kind, $text] === ['op', '(']) {
            return $this->or() && $this->take(')') && $this->postfix();
        }

        return $kind === 'num' || $kind === 'str' || ($kind === 'id' && $this->name());
    }

    /** A name after its first token: a call when `(` follows, then `.name` and `[expr]`. */
    private function name(): bool
    {
        return ($this->peek('op') !== '(' || $this->arguments()) && $this->postfix();
    }

    /** The arguments of a call, from its `(` to its `)`. */
    private function arguments(): bool
    {
        $this->p++;
        if ($this->take(')')) {
            return true;
        }
        do {
            if (!$this->or()) {
                return false;
            }
        } while ($this->take(','));

        return $this->take(')');
    }

    /** `.name`, `.*` and `[expr]` after a value. */
    private function postfix(): bool
    {
        while (in_array($this->peek('op'), ['.', '['], true)) {
            $operator = $this->tokens[$this->p++][1];
            $read = $operator === '.' ? $this->member() : ($this->take('*') || $this->or()) && $this->take(']');
            if (!$read) {
                return false;
            }
        }

        return true;
    }

    /** What follows a `.`: a name, a number, or `*`. */
    private function member(): bool
    {
        [$kind, $text] = $this->tokens[$this->p++] ?? ['', ''];

        return $kind === 'id' || $kind === 'num' || ($kind === 'op' && $text === '*');
    }

    private function peek(string $kind): ?string
    {
        $token = $this->tokens[$this->p] ?? null;

        return $token !== null && $token[0] === $kind ? $token[1] : null;
    }

    private function take(string $operator): bool
    {
        $is = $this->peek('op') === $operator;
        $this->p += (int) $is;

        return $is;
    }
}
