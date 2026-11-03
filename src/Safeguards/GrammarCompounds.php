<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

use Closure;

/**
 * The `if` and `for` of a script, for {@see CreditGrammar} (no upstream file; round 20). An `if` is read with its conditions, its `elif` and `else`
 * arms; a check in one is credited when every condition is a test of the environment, or when every branch runs the same kinds of check (one of
 * them runs whatever the tests say). A compound that holds a check is read only at the top of the script, and a loop only over literal words.
 * The nodes of the bodies are read by the closure the caller gives, which is how this class does not import it.
 */
final class GrammarCompounds
{
    /**
     * @param array<string, mixed> $n
     * @param Closure(array<string, mixed>, bool, bool): void $node reads a node: its tree, whether it ends the script, whether it is at the top
     */
    public static function ifNode(GrammarState $s, array $n, bool $tail, bool $top, Closure $node): void
    {
        $kinds = self::nodeKinds($s, $n);
        $nested = !$top && $kinds !== [];
        $nested && $s->taint += $kinds;
        $consumer = $top ? self::consumerOf($s, $n) : null;
        $outer = $s->consumer;
        $base = $s->path;
        $s->consumer = $consumer[0] ?? $outer;
        self::arms($s, $n, $kinds, $tail && !$nested, $node);
        $s->path = $base;
        $s->consumer = $outer;
        $consumer === null || $s->why !== '' || $s->captures->consume($consumer[0], $consumer[1]);
    }

    /**
     * The conditions and bodies of an `if`: the body of an arm runs when the tests before it failed and its own holds, unless a copy of the
     * check is in every branch.
     *
     * @param array<string, mixed> $n
     * @param array<string, true> $kinds
     * @param Closure(array<string, mixed>, bool, bool): void $node
     */
    private static function arms(GrammarState $s, array $n, array $kinds, bool $tail, Closure $node): void
    {
        $agree = self::branchesAgree($s, $n);
        $agree || self::withoutVendor($s, $n);
        $base = $s->path;
        foreach ($n['arms'] as $i => $arm) {
            // a check used as a condition is masked; with a check in the `if`, every condition must be a test of the environment
            $s->taint += GrammarStatements::checkParts($s, $arm['cond'], true);
            $kinds === [] || $agree || self::environmentOnly($s, $arm['cond']) || $s->taint += $kinds;
            $s->path = $agree ? $base : $base + $i + self::conditionDepth($arm['cond']);
            self::body($arm['body'], $tail, $node);
        }
        $s->path = $agree ? $base : $base + count($n['arms']);
        $n['else'] === null || self::body($n['else'], $tail, $node);
    }

    /**
     * @param array<string, mixed> $n
     * @param Closure(array<string, mixed>, bool, bool): void $node
     */
    public static function forNode(GrammarState $s, array $n, bool $top, Closure $node): void
    {
        $kinds = self::nodeKinds($s, $n);
        $fixed = preg_match('~^[A-Za-z_]\w*\s+in\s+((?:[\w.,:@%+=/-]+\s*)+)$~', (string) $n['head']) === 1;
        $kinds === [] || ($top && $fixed) || $s->taint += $kinds;
        self::body($n['body'], false, $node);
    }

    /**
     * @param list<array<string, mixed>> $body
     * @param Closure(array<string, mixed>, bool, bool): void $node
     */
    private static function body(array $body, bool $tail, Closure $node): void
    {
        $last = count($body) - 1;
        foreach ($body as $i => $item) {
            $node($item, $tail && $i === $last, false);
        }
    }

    /**
     * The variable an `if` reads the captured status of, and how: `if [ -n "$V" ]; then …; exit $V; fi`.
     *
     * @param array<string, mixed> $n
     * @return array{0: string, 1: string}|null
     */
    private static function consumerOf(GrammarState $s, array $n): ?array
    {
        if (count($n['arms']) !== 1 || $n['else'] !== null) {
            return null;
        }
        $body = $n['arms'][0]['body'];
        $last = GrammarState::loneText($body[count($body) - 1]);
        $name = $last === null ? null : GrammarCommands::exitVariable($last);
        $test = GrammarState::loneText($n['arms'][0]['cond']);
        $how = $name === null || $test === null || !$s->captures->has($name) ? null : GrammarTests::statusTest($test, $name);

        return $how === null ? null : [(string) $name, $how];
    }

    /**
     * Whether the `if` has an `else` and a copy of the same kinds of check in every branch: one of them runs whatever the tests say.
     *
     * @param array<string, mixed> $n
     */
    private static function branchesAgree(GrammarState $s, array $n): bool
    {
        if ($n['else'] === null) {
            return false;
        }
        $first = null;
        foreach ([...array_column($n['arms'], 'body'), $n['else']] as $body) {
            $kinds = self::bodyKinds($s, $body);
            if ($kinds === [] || ($first !== null && $first !== $kinds)) {
                return false;
            }
            $first = $kinds;
        }

        return true;
    }

    /**
     * The sorted kinds of the checks in a body.
     *
     * @param list<array<string, mixed>> $body
     * @return array<string, true>
     */
    private static function bodyKinds(GrammarState $s, array $body): array
    {
        $kinds = [];
        foreach ($body as $list) {
            $kinds += self::kindsBelow($s, $list);
        }
        ksort($kinds);

        return $kinds;
    }

    /**
     * The arms after a test of a file under `vendor/`, and the `else`, run when it is missing: a check there runs without the installed tools, which is never.
     *
     * @param array<string, mixed> $n
     */
    private static function withoutVendor(GrammarState $s, array $n): void
    {
        $missing = false;
        foreach ([...$n['arms'], ['cond' => ['units' => []], 'body' => $n['else'] ?? []]] as $arm) {
            $missing && $s->taint += self::bodyKinds($s, $arm['body']);
            foreach ($arm['cond']['units'] as $unit) {
                $missing = $missing || (count($unit) === 1 && GrammarTests::vendorTest((string) ($unit[0]['x'] ?? '')));
            }
        }
    }

    /**
     * How many tests a condition needs to hold: one when its tests are joined by `||`, else all of them.
     *
     * @param array<string, mixed> $cond
     */
    private static function conditionDepth(array $cond): int
    {
        return array_unique($cond['joins']) === ['||'] || count($cond['units']) === 1 ? 1 : count($cond['units']);
    }

    /** @param array<string, mixed> $cond */
    private static function environmentOnly(GrammarState $s, array $cond): bool
    {
        if ($s->left > 0) {
            return false;
        }
        foreach ($cond['units'] as $unit) {
            $text = count($unit) === 1 ? ($unit[0]['x'] ?? '') : '';
            if (!GrammarTests::isEnvTest($text, $s)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The kinds of the checks in a node, at any depth (the `if` with the conditions, the body of a `for`).
     *
     * @param array<string, mixed> $n
     * @return array<string, true>
     */
    private static function nodeKinds(GrammarState $s, array $n): array
    {
        $kinds = [];
        foreach (self::listsOf($n) as $list) {
            $kinds += self::kindsBelow($s, $list);
        }

        return $kinds;
    }

    /**
     * The kinds of the checks in a list, or in a compound (an `if` or a `for` inside a body).
     *
     * @param array<string, mixed> $list
     * @return array<string, true>
     */
    private static function kindsBelow(GrammarState $s, array $list): array
    {
        if ($list['t'] !== 'list') {
            return self::nodeKinds($s, $list);
        }
        $kinds = [];
        foreach ($list['units'] as $unit) {
            foreach ($unit as $stage) {
                $kinds += isset($stage['x']) ? array_fill_keys($s->kindsOf($stage['x'], $stage['ln']), true) : [];
            }
        }

        return $kinds;
    }

    /**
     * Whether a statement may leave the script with a failure before its end: a list of more than one command, or a compound, that holds an `exit N` or a group
     * that ends in one, in a place that is not the exit of a check (`C || exit 1` is the status of the check).
     *
     * @param array<string, mixed> $n
     */
    public static function exits(GrammarState $s, array $n): bool
    {
        if ($n['t'] === 'list') {
            return self::listExits($s, $n, count($n['units']) > 1);
        }
        foreach (self::listsOf($n) as $list) {
            if ($list['t'] === 'list' ? self::listExits($s, $list, true) : self::exits($s, $list)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a list that runs no check in its first command holds an `exit N` or a group that ends in one; `$counted`: the list is inside a compound or has more
     * than one command (a lone `exit N` at the top of the script ends it whatever the environment is).
     *
     * @param array<string, mixed> $n
     */
    private static function listExits(GrammarState $s, array $n, bool $counted): bool
    {
        foreach ($counted && !$s->hasCheck($n['units'][0]) ? $n['units'] : [] as $unit) {
            foreach ($unit as $stage) {
                if (isset($stage['g']) || GrammarCommands::failingExit((string) ($stage['x'] ?? ''))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The lists and compounds a compound holds: the conditions and the bodies of an `if`, the body of a `for`.
     *
     * @param array<string, mixed> $n
     * @return list<array<string, mixed>>
     */
    private static function listsOf(array $n): array
    {
        if ($n['t'] === 'for') {
            return $n['body'];
        }
        $lists = [];
        foreach ($n['arms'] as $arm) {
            $lists[] = $arm['cond'];
            array_push($lists, ...$arm['body']);
        }
        array_push($lists, ...($n['else'] ?? []));

        return $lists;
    }
}
