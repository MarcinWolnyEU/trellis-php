<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * Whether the list that runs a check is credited, for {@see CreditGrammar} (no upstream file; round 20): the shapes of the check's list. `ok`
 * credits it; `no` leaves it masked; `dangle` is a bare check while the shell goes on after a failure, whose status the next statement may capture;
 * `capture:V` is `check || V=$?`. The shapes are in the class doc of {@see CreditGrammar}.
 */
final class GrammarCredit
{
    /**
     * @param array<string, mixed> $n
     */
    public static function credit(GrammarState $s, array $n, bool $tail, bool $top): string
    {
        $s->local = 0;
        if ($n['bg'] || !GrammarUnits::checksOk($s, $n)) {
            return 'no';
        }
        $bare = $s->errexit || $tail;
        if (count($n['units']) === 1) {
            return $bare ? 'ok' : ($top ? 'dangle' : 'no');
        }

        return self::ofList($s, $n, $tail, $bare);
    }

    /**
     * A list of several pipelines: a check followed by an exit or a capture, a retry, or guards then the check.
     *
     * @param array<string, mixed> $n
     */
    private static function ofList(GrammarState $s, array $n, bool $tail, bool $bare): string
    {
        $units = $n['units'];
        if (count($units) === 2 && $n['joins'][0] === '||' && $s->hasCheck($units[0]) && !$s->hasCheck($units[1])) {
            return self::afterOr($units[1], $bare);
        }
        if (self::isRetry($s, $n)) {
            // a retry: `check || check --other`; the list fails when the last copy does
            return $bare ? 'ok' : 'no';
        }

        return self::guardedCheck($s, $n, $tail) && $bare ? 'ok' : 'no';
    }

    /** @param array<string, mixed> $n */
    private static function isRetry(GrammarState $s, array $n): bool
    {
        return array_unique($n['joins']) === ['||'] && GrammarUnits::allChecks($s, $n['units']);
    }

    /**
     * What follows the `||` of a check: a failing exit, or a group that ends in one, anywhere; `false` where a failing statement fails the script;
     * `V=$?`, a capture.
     *
     * @param list<array<string, mixed>> $unit
     */
    private static function afterOr(array $unit, bool $bare): string
    {
        $stage = $unit[0];
        $x = (string) ($stage['x'] ?? '');
        if (count($unit) !== 1) {
            return 'no';
        }
        if (isset($stage['g']) || GrammarCommands::failingExit($x) || ($x === 'false' && $bare)) {
            return 'ok';
        }

        return preg_match('~^([A-Za-z_]\w*)=\$\?$~', $x, $m) === 1 ? 'capture:' . $m[1] : 'no';
    }

    /**
     * Whether the list is guards on the environment joined by `&&` and then the check; when the list ends the script, every member of an `&&`
     * list gates (a list that fails is the status of the script).
     *
     * @param array<string, mixed> $n
     */
    private static function guardedCheck(GrammarState $s, array $n, bool $tail): bool
    {
        $units = $n['units'];
        if (array_unique($n['joins']) !== ['&&']) {
            return false;
        }
        $guards = 0;
        foreach (array_slice($units, 0, -1) as $unit) {
            $guard = self::isGuard($s, $unit);
            if (!self::mayStandLeft($s, $unit, $guard, $tail)) {
                return false;
            }
            $guards += (int) $guard;
        }
        // a check behind a guard, after a `cd` out of the checkout: the tool is looked for in another directory, and the guard decides whether the script ever finds out
        if ($guards > 0 && $s->left > 0) {
            return false;
        }
        $s->local = $guards;

        return $tail || $s->hasCheck($units[count($units) - 1]);
    }

    /**
     * Whether a pipeline may stand on the left of the check in an `&&` list. A guard on the environment may, unless it holds a check itself in the middle of
     * the script. At the end of the script any plain command may (a list that fails is the status of the script), but no test that is not a guard: it may
     * be one that holds in no environment (`[ -L src/ ]`, `test "$V" -ne true`), and what stands behind it then never runs, in a branch that fails where
     * it is reached and is skipped where the script passes.
     *
     * @param list<array<string, mixed>> $unit
     */
    private static function mayStandLeft(GrammarState $s, array $unit, bool $guard, bool $tail): bool
    {
        if ($guard) {
            return $tail || !$s->hasCheck($unit);
        }

        return $tail && !GrammarTests::isTestCommand(count($unit) === 1 ? (string) ($unit[0]['x'] ?? '') : '');
    }

    /**
     * Whether a pipeline is one guard on the environment: `cd dir` or a test.
     *
     * @param list<array<string, mixed>> $unit
     */
    private static function isGuard(GrammarState $s, array $unit): bool
    {
        $text = count($unit) === 1 ? ($unit[0]['x'] ?? '') : '';

        return GrammarTests::isCd($text, $s) || GrammarTests::isEnvTest($text, $s);
    }
}
