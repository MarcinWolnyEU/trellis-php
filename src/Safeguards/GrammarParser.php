<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * The tree of statements {@see CreditGrammar} reads (no upstream file; round 20): a script is statements, a statement is a list, an
 * `if` or a `for`. Nothing else parses; a script that has anything else, or a keyword in the wrong place, has no tree (`null`) and is outside
 * the grammar. The nodes are plain arrays:
 *
 * - list `['t' => 'list', 'units' => pipelines, 'joins' => the `&&` / `||` between them, 'bg' => ends in `&`]`, a pipeline being a list of
 *   stages, a stage `['x' => text, 'ln' => n]`, a subshell `['s' => statements]` or, as the last of a list after `||`, a group `['g' => statements]`;
 * - `['t' => 'if', 'arms' => [['cond' => list, 'body' => statements], …], 'else' => statements|null]`;
 * - `['t' => 'for', 'head' => 'x in a b', 'body' => statements]`.
 *
 * Compounds nest three deep ({@see self::MAX_DEPTH}); the body of a group or a subshell holds lists only, nested at most {@see self::MAX_NEST}
 * deep. One pass over the tokens: linear.
 */
final class GrammarParser
{
    /** How deep `if` and `for` nest in one another. */
    private const MAX_DEPTH = 3;
    /** How deep groups and subshells nest in one another. */
    private const MAX_NEST = 8;
    /** The operators that end a statement; `)` ends the last one of a subshell. */
    private const TERMINATORS = ['' => 1, ';' => 1, "\n" => 1, ')' => 1];
    private const JOINS = ['&&' => 1, '||' => 1];

    /** The index of the next token. */
    private int $p = 0;
    private int $nest = 0;
    private readonly int $n;

    /** @param list<array{k: string, t: string, op: string, ln: int}> $tk */
    private function __construct(private readonly array $tk)
    {
        $this->n = count($tk);
    }

    /**
     * @param list<array{k: string, t: string, op: string, ln: int}> $tokens
     * @return list<array<string, mixed>>|int the statements, or the index of the token the parse stopped at
     */
    public static function parse(array $tokens): array|int
    {
        $parser = new self($tokens);

        return $parser->statements(['' => 1], 0) ?? $parser->p;
    }

    /**
     * @param array<string, int> $closers the keywords that end the statements (`''`: the end of the script)
     * @return list<array<string, mixed>>|null
     */
    private function statements(array $closers, int $depth): ?array
    {
        $out = [];
        while ($this->p < $this->n) {
            $t = $this->tk[$this->p];
            if ($t['k'] === 'kw' && isset($closers[$t['t']])) {
                return $out;
            }
            $node = $this->statement($t, $depth);
            if ($node === null) {
                return null;
            }
            $out[] = $node;
        }

        return isset($closers['']) ? $out : null;
    }

    /**
     * @param array{k: string, t: string, op: string, ln: int} $t
     * @return array<string, mixed>|null
     */
    private function statement(array $t, int $depth): ?array
    {
        if ($t['k'] === 'seg' || $t['t'] === '(') {
            return $this->listNode();
        }
        if ($depth >= self::MAX_DEPTH) {
            return null;
        }

        return match ($t['t']) {
            'if' => $this->ifNode($depth + 1),
            'for' => $this->forNode($depth + 1),
            default => null,
        };
    }

    /**
     * A list: pipelines joined by `&&` and `||`, ended by a terminator or `&`. A stage is a command or a subshell `( … )`; after a `||` a
     * group `{ …; }` is a pipeline of its own.
     *
     * @return array<string, mixed>|null
     */
    private function listNode(): ?array
    {
        $units = [];
        $joins = [];
        $stages = [];
        while ($this->p < $this->n) {
            $stage = $this->stage();
            if ($stage === null) {
                return null;
            }
            $stages[] = $stage[0];
            if ($stage[1] === '|') {
                continue;
            }
            $units[] = $stages;
            $stages = [];
            if (!isset(self::JOINS[$stage[1]])) {
                return $this->finish($units, $joins, $stage[1]);
            }
            $joins[] = $stage[1];
            if ($stage[1] === '||' && $this->keyword('{')) {
                return $this->endWithGroup($units, $joins);
            }
        }

        return null;
    }

    /**
     * The next stage of a list and the operator after it.
     *
     * @return array{0: array<string, mixed>, 1: string}|null
     */
    private function stage(): ?array
    {
        $t = $this->tk[$this->p++];
        if ($t['k'] === 'seg') {
            return [['x' => $t['t'], 'ln' => $t['ln']], $t['op']];
        }
        if ($t['t'] !== '(' || ++$this->nest > self::MAX_NEST) {
            return null;
        }
        $body = $this->statements([')' => 1], self::MAX_DEPTH);
        $close = $this->tk[$this->p++] ?? null;
        $this->nest--;

        return $body === null || $body === [] || $close === null ? null : [['s' => $body], $close['op']];
    }

    /**
     * @param list<list<array<string, mixed>>> $units
     * @param list<string> $joins
     * @return array<string, mixed>|null
     */
    private function finish(array $units, array $joins, string $op): ?array
    {
        return isset(self::TERMINATORS[$op]) || $op === '&' ? ['t' => 'list', 'units' => $units, 'joins' => $joins, 'bg' => $op === '&'] : null;
    }

    /**
     * The list that ends in the group after a `||`: the group is the last pipeline, and a terminator follows its `}`.
     *
     * @param list<list<array<string, mixed>>> $units
     * @param list<string> $joins
     * @return array<string, mixed>|null
     */
    private function endWithGroup(array $units, array $joins): ?array
    {
        $body = ++$this->nest > self::MAX_NEST ? null : $this->statements(['}' => 1], self::MAX_DEPTH);
        $this->nest--;
        $close = $body === null || $body === [] ? null : ($this->tk[$this->p] ?? null);
        if ($close === null || !$this->keyword('}') || !isset(self::TERMINATORS[$close['op']])) {
            return null;
        }
        $units[] = [['g' => $body]];

        return ['t' => 'list', 'units' => $units, 'joins' => $joins, 'bg' => false];
    }

    /** @return array<string, mixed>|null */
    private function ifNode(int $depth): ?array
    {
        $arms = [];
        $word = 'if';
        while ($word === 'if' || $word === 'elif') {
            $this->p++;
            $arm = $this->arm($depth);
            if ($arm === null) {
                return null;
            }
            $arms[] = $arm;
            $word = $this->tk[$this->p]['t'] ?? '';
        }
        $else = $word === 'else' ? $this->elseBody($depth) : [];

        return $else !== null && $this->keywordEnding('fi') ? ['t' => 'if', 'arms' => $arms, 'else' => $else === [] ? null : $else] : null;
    }

    /**
     * The condition and the body of an `if` or `elif`.
     *
     * @return array{cond: array<string, mixed>, body: list<array<string, mixed>>}|null
     */
    private function arm(int $depth): ?array
    {
        $cond = $this->listNode();
        $body = $cond !== null && $this->keyword('then') ? $this->statements(['elif' => 1, 'else' => 1, 'fi' => 1], $depth) : null;

        return $body === null || $body === [] ? null : ['cond' => $cond, 'body' => $body];
    }

    /**
     * The statements of an `else`, or `null` when they do not parse or are none.
     *
     * @return list<array<string, mixed>>|null
     */
    private function elseBody(int $depth): ?array
    {
        $this->p++;
        $body = $this->statements(['fi' => 1], $depth);

        return $body === [] ? null : $body;
    }

    /** @return array<string, mixed>|null */
    private function forNode(int $depth): ?array
    {
        $this->p++;
        $head = $this->tk[$this->p++] ?? null;
        if ($head === null || $head['k'] !== 'seg' || !isset(self::TERMINATORS[$head['op']]) || !$this->keyword('do')) {
            return null;
        }
        $body = $this->statements(['done' => 1], $depth);

        return $body !== null && $body !== [] && $this->keywordEnding('done') ? ['t' => 'for', 'head' => $head['t'], 'body' => $body, 'ln' => $head['ln']] : null;
    }

    /** Consume the keyword `$word` when it is next. */
    private function keyword(string $word): bool
    {
        $t = $this->tk[$this->p] ?? null;
        if ($t === null || $t['k'] !== 'kw' || $t['t'] !== $word) {
            return false;
        }
        $this->p++;

        return true;
    }

    /** Consume the keyword `$word` that ends a compound, with a terminator after it. */
    private function keywordEnding(string $word): bool
    {
        $t = $this->tk[$this->p] ?? null;

        return $this->keyword($word) && isset(self::TERMINATORS[$t['op'] ?? 'x']);
    }
}
