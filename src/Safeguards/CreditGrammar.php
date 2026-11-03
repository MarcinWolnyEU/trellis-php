<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

use Closure;

/**
 * The credit grammar (no upstream file; round 20): the one final gate on `structurally-wired` for a script of a POSIX shell. Rounds 16 to
 * 19 modelled bash construct by construct and each fresh fuzz seed found a combination whose model was wrong. This class turns that round:
 * a check is credited only when the existing analysis ({@see ScriptFlow}, {@see ExitStatus}, {@see ShellSegments}) credits it **and** the
 * whole script parses in the small set of shapes below, each of which was run in real bash (the frozen oracle, `BashOracleTest`). The gate
 * only removes credit, so a script no model has seen can only read `configured`.
 *
 * A script is statements, in order. Each is one of
 *
 * - **plain commands** and lists of them (`&&`, `||`, `|`, a trailing `&`, a subshell `( … )`): an external program, or one of the few builtins of
 *   the allow-list (`echo`, `printf` without `-v`, `true`, `false`, `:`, `pwd`, `cd`, `export NAME=value`, `unset NAME`, `type`, `test`, `[`; every other builtin
 *   or keyword of bash, dash and ash is a word the grammar knows nothing about, and so is the assignment of a special variable such as `PATH` or `IFS`:
 *   {@see GrammarCommands}), and `exit N` with `N` from 1 to 255;
 * - **the check**, alone (`C`, `C > log 2>&1`); in a pipeline of plain commands when `pipefail` is on, or when it is the last stage, or
 *   followed by `cs2pr` (`C | tee log`); after guards on the environment (`cd dir && C`, `[ -f composer.json ] && C`: {@see GrammarTests}),
 *   or after any plain command when it ends the script; followed by a failing exit (`C || exit 1`, `C || { echo failed; exit 1; }`,
 *   `C || false`); or captured (`C || rc=$?`, {@see GrammarCaptures});
 * - **`if` / `elif` / `else` / `fi`** with tests of the environment, or with a copy of the check in every branch, and **`for x in literals; do … done`**;
 *   compounds nest three deep, and a compound with a check in it is read only at the top of the script;
 * - **`set`** with the options `e u x v` and `-o` of `pipefail errexit nounset xtrace verbose`, either sign, at the top of the script. `shopt`,
 *   `trap`, a function, a `case`, a `while`, an option that is not in the list, a group outside `|| { …; exit N; }` take the whole script out.
 *
 * Round 21 closed the vocabularies inside the shapes, every one an allow-list that anything else is outside of: the `cd` targets (a literal relative
 * directory with no `..`: {@see GrammarTests::cdTarget()}; no test of a path, and no guard of any kind, after a `cd` that leaves the checkout), the builtins
 * ({@see GrammarCommands}), the variables of a CI against those of a project ({@see GrammarTests}), the paths a script writes against the paths a test names
 * ({@see GrammarPaths}), the status facts ({@see GrammarFacts}), the runners and their options ({@see GrammarRunners}), the `if:` of a GitHub step
 * ({@see GreenCondition::gates()}), the `${{ }}` expressions of a run script ({@see ExpressionWords}), and the shell: bash, or `/bin/sh` (dash, busybox ash), where
 * only the POSIX productions are read ({@see PosixSh}, {@see ShellImages}, the mode {@see CiCommands::POSIX_SH}).
 *
 * A check outside these shapes (`C || true`, `C && echo ok`, `C &`, `C | tee` without `pipefail`, `if C; then …`, a check after a guard on the
 * output of another command, a test of `$CI`) is **masked**: every copy of that kind of check in the script is taken out of the grammar, and the
 * kind reads `configured`. While the shell goes on after a failure (a script item of Travis, `bash {0}`, after `set +e`), a bare check is credited
 * only as the last statement; the exit forms and a capture that is read are credited anywhere. A kind is credited only when a copy of it is
 * credited where at most one test of the environment decides that it runs (two tests in a row may be true together nowhere).
 *
 * The reading is split by what it reads: {@see GrammarTokens} and {@see GrammarParser} give the tree, {@see GrammarStatements} the plain commands,
 * {@see GrammarCredit} the shapes of the check's list, {@see GrammarCompounds} the `if` and `for`, {@see GrammarSets} the options and
 * {@see GrammarCaptures} the statuses a script keeps; this class walks the statements in order.
 */
final class CreditGrammar
{
    /** Whether the gate is lifted: the suites of the models under it (`ExitStatus`, `ScriptDoubts`, …) read a script with the model alone. */
    private static bool $lifted = false;

    private function __construct(private readonly GrammarState $s) {}

    /**
     * @param list<string> $texts the logical commands of one value, without marks
     * @param array{noPipefail: bool, noErrexit: bool, lastOnly: bool, powershell: bool, unknownShell: bool, posix: bool, expression: bool, cwd: int, names: list<string>} $shell
     * @return array{all: bool, lines: array<int, true>, why: string} whether the whole script is outside the grammar, and else the commands that run
     *         a kind of check with a copy outside it; the first reason the script is outside (for the tests and the calibration)
     */
    public static function judge(array $texts, array $shell): array
    {
        return self::read($texts, $shell, true);
    }

    /**
     * @param list<string> $texts
     * @param array{noPipefail: bool, noErrexit: bool, lastOnly: bool, powershell: bool, unknownShell: bool, posix: bool, expression: bool, cwd: int, names: list<string>} $shell
     * @param bool $outer the script is the value of the CI file, and not the script of a `sh -c '…'` in it (one level of those is read)
     * @return array{all: bool, lines: array<int, true>, why: string}
     */
    private static function read(array $texts, array $shell, bool $outer): array
    {
        if (self::$lifted) {
            return ['all' => false, 'lines' => [], 'why' => ''];
        }
        $posix = $shell['expression'] ? 'expression' : ($shell['posix'] ? PosixSh::outside($texts) : '');
        if ($posix !== '') {
            // a script with no check in it has nothing to credit, and nothing to take credit from
            return ['all' => self::hasCheck($texts), 'lines' => [], 'why' => $posix];
        }
        $tokens = GrammarTokens::of($texts);
        if (is_string($tokens)) {
            return ['all' => true, 'lines' => [], 'why' => $tokens];
        }
        $tree = GrammarParser::parse($tokens);
        if (is_int($tree)) {
            return ['all' => true, 'lines' => [], 'why' => 'parse@' . ($tokens[$tree]['t'] ?? 'end')];
        }
        $state = self::state($tokens, $shell, $outer);
        $grammar = new self($state);
        $grammar->script($tree);
        $grammar->unseen($texts);

        return ['all' => $state->why !== '', 'lines' => $state->why === '' ? $grammar->maskedLines() : [], 'why' => $state->why];
    }

    /**
     * The state a script is read with: the shell it starts in, the names the CI file sets, and the directory it starts in.
     *
     * @param list<array{k: string, t: string, op: string, ln: int}> $tokens
     * @param array{noPipefail: bool, noErrexit: bool, lastOnly: bool, powershell: bool, unknownShell: bool, posix: bool, expression: bool, cwd: int, names: list<string>} $shell
     */
    private static function state(array $tokens, array $shell, bool $outer): GrammarState
    {
        $script = $outer ? static fn(string $script, array $options): bool => self::scriptCredited($script, $options, $shell) : null;
        $state = new GrammarState(new GrammarFacts($tokens, $shell['names']), !$shell['noErrexit'] && !$shell['lastOnly'], !$shell['noPipefail'], $shell['posix'], $script);
        // a `working-directory` of the step is a `cd` before the script: into the checkout (1), or to a place the reading does not follow (2)
        $state->cds = min($shell['cwd'], 1);
        $state->left = intdiv($shell['cwd'], 2);

        return $state;
    }

    /**
     * Whether the script of a `sh -c '…'` is one line in which every check is credited, read as a script of its own in the shell its options make: without `-e`
     * the shell goes on after a failure, without `-o pipefail` a pipeline exits with its last command, and `sh` and `dash` read POSIX sh.
     *
     * @param array<int, string> $options the name of the shell, then its options
     * @param array{noPipefail: bool, noErrexit: bool, lastOnly: bool, powershell: bool, unknownShell: bool, posix: bool, expression: bool, cwd: int, names: list<string>} $shell the shell of the script around it
     */
    private static function scriptCredited(string $script, array $options, array $shell): bool
    {
        if (str_contains($script, "\n") || !self::hasCheck([$script])) {
            return false;
        }
        $errexit = preg_match('~ (?:-[a-z]*e[a-z]*|errexit)(?= |$)~', implode(' ', $options)) === 1;
        $verdict = self::read([$script], ['noErrexit' => !$errexit, 'noPipefail' => !in_array('pipefail', $options, true), 'posix' => ($options[0] ?? '') !== 'bash'] + $shell, false);

        return !$verdict['all'] && $verdict['lines'] === [];
    }

    /**
     * Whether any of the commands runs a check of any kind, masked or not.
     *
     * @param list<string> $texts
     */
    private static function hasCheck(array $texts): bool
    {
        foreach ($texts as $text) {
            if (Shell::recognizeChecks($text) !== [] || Shell::recognizeMaskedChecks($text) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Runs `$read` with the gate lifted, so that the models under it can be read one by one: what is credited is then what the model credits, which
     * the grammar narrows. Only the suites of those models call it; the product never does.
     *
     * @template T
     * @param Closure(): T $read
     * @return T
     */
    public static function lifted(Closure $read): mixed
    {
        $before = self::$lifted;
        self::$lifted = true;
        try {
            return $read();
        } finally {
            self::$lifted = $before;
        }
    }

    /** Lifts the gate or restores it, for a suite that reads the models under it with `beforeEach` and `afterEach` ({@see self::lifted()}). */
    public static function lift(bool $on): void
    {
        self::$lifted = $on;
    }

    /** Whether the gate is lifted ({@see self::lifted()}). */
    public static function isLifted(): bool
    {
        return self::$lifted;
    }

    /**
     * A check the model credits in a line that no statement of the grammar shows is out of the grammar: the reading of the line as a whole
     * ({@see Shell::recognizeChecks()}) must find no kind that the statements of it did not.
     *
     * @param list<string> $texts
     */
    private function unseen(array $texts): void
    {
        foreach ($this->s->why === '' ? $texts : [] as $ln => $text) {
            if (array_diff(Shell::recognizeChecks($text), array_keys($this->s->lineKinds[$ln] ?? [])) !== []) {
                $this->s->fail('unseen:' . $text);
            }
        }
    }

    /** @return array<int, true> */
    private function maskedLines(): array
    {
        $lines = [];
        foreach ($this->s->lineKinds as $ln => $kinds) {
            if (array_intersect_key($kinds, $this->s->taint) !== []) {
                $lines[$ln] = true;
            }
        }

        return $lines;
    }

    /** @param list<array<string, mixed>> $nodes */
    private function script(array $nodes): void
    {
        $last = count($nodes) - 1;
        foreach ($nodes as $i => $node) {
            $this->flush($node);
            $this->node($node, $i === $last, true);
            if ($this->s->why !== '') {
                return;
            }
        }
        $this->flush(null);
        $this->s->taint += $this->s->captures->unsettled($this->s->facts) + $this->unreached();
    }

    /**
     * The kinds with no copy that is credited where at most one test of the environment decides it runs. Two tests in a row (`test -f a && test -d b && check`)
     * may be true together nowhere, and a check that runs nowhere has no gate to credit.
     *
     * @return array<string, true>
     */
    private function unreached(): array
    {
        $kinds = [];
        foreach ($this->s->lineKinds as $found) {
            $kinds += $found;
        }

        return array_diff_key($kinds, $this->s->reach);
    }

    /** @param array<string, mixed> $n */
    private function node(array $n, bool $tail, bool $top): void
    {
        $read = fn(array $item, bool $last, bool $atTop) => $this->node($item, $last, $atTop);
        match ($n['t']) {
            'list' => $this->listNode($n, $tail, $top),
            'if' => GrammarCompounds::ifNode($this->s, $n, $tail, $top, $read),
            default => GrammarCompounds::forNode($this->s, $n, $top, $read),
        };
        // a statement that may leave the script (`TEST && exit 3`, `if TEST; then exit 3; fi`, `x || exit 1`) is one more test on the way to every check after
        // it: `[ "$X" ] && exit 3` then `if [ "$X" ]; then check; fi` runs the check nowhere
        $this->s->path += (int) GrammarCompounds::exits($this->s, $n);
    }

    /** @param array<string, mixed> $n */
    private function listNode(array $n, bool $tail, bool $top): void
    {
        if ($top && $this->topStatement($n, $tail)) {
            return;
        }
        $kinds = GrammarStatements::checkParts($this->s, $n);
        if ($kinds === []) {
            $top && $this->noteInit($n);
            $this->testStatement($n, $tail && $top);

            return;
        }
        $this->settle($n, $kinds, GrammarCredit::credit($this->s, $n, $tail, $top));
    }

    /**
     * A statement at the top of the script that is no list with a check: a `set`, or the exit that ends the script.
     *
     * @param array<string, mixed> $n
     */
    private function topStatement(array $n, bool $tail): bool
    {
        if (GrammarSets::isSet($n)) {
            GrammarSets::apply($this->s, substr((string) $n['units'][0][0]['x'], 3));

            return true;
        }
        $lone = GrammarState::loneText($n);

        return $tail && $lone !== null && $this->lastExit($n, $lone);
    }

    /**
     * A test that is a statement of its own fails the script when it is false (`[ ! -s report.txt ]`): at the end of the script that is the status of the script,
     * anywhere else it is a way to stop before the check, for a reason the environment may or may not give.
     *
     * @param array<string, mixed> $n
     */
    private function testStatement(array $n, bool $last): void
    {
        $lone = GrammarState::loneText($n);
        $lone !== null && !$last && GrammarCommands::isTest($lone) && $this->s->fail('test:' . $lone);
    }

    /**
     * A statement `V=0` or `export V=0`: the start value of a variable that a capture may set.
     *
     * @param array<string, mixed> $n
     */
    private function noteInit(array $n): void
    {
        $lone = GrammarState::loneText($n);
        $lone !== null && preg_match('~^(?:export\s+)?([A-Za-z_]\w*)=0$~', $lone, $m) === 1 && $this->s->captures->init($m[1]);
    }

    /**
     * The last statement of the script is an `exit`: nothing follows it, so it skips nothing, and a check before it is credited as it stands
     * (while the shell goes on after a failure the check is not the last statement, and a capture that the exit reads settles it).
     *
     * @param array<string, mixed> $n
     */
    private function lastExit(array $n, string $text): bool
    {
        if (preg_match('~^exit(?:\s|$)~', $text) !== 1 || $this->s->kindsOf($text, (int) $n['units'][0][0]['ln']) !== []) {
            return false;
        }
        $name = GrammarCommands::exitVariable($text);
        $name !== null && $this->s->captures->has($name) && $this->s->captures->consume($name, 'x1');

        return true;
    }

    /**
     * What the credit of a list that runs a check comes to: nothing, or a capture or a statement that waits for one.
     *
     * @param array<string, mixed> $n
     * @param array<string, true> $kinds
     */
    private function settle(array $n, array $kinds, string $credit): void
    {
        $s = $this->s;
        $credit === 'no' || $s->path + $s->local > 1 || $s->reach += $kinds;
        if ($credit === 'dangle') {
            $s->dangling = [$kinds, $n['units'][0]];
        } elseif (str_starts_with($credit, 'capture:')) {
            $s->captures->capture(substr($credit, 8), $kinds);
        } elseif ($credit === 'no') {
            $s->taint += $kinds;
        }
    }

    /**
     * The statement after a check that is waiting for its status to be captured: `V=$?`, or `V=${PIPESTATUS[n]}` with n the place of the check
     * in its pipe. Any other statement, or the end of the script, leaves the check masked.
     *
     * @param array<string, mixed>|null $node
     */
    private function flush(?array $node): void
    {
        if ($this->s->dangling === null) {
            return;
        }
        [$kinds, $unit] = $this->s->dangling;
        $this->s->dangling = null;
        $name = $node === null ? null : $this->statusCapture($node, $unit);
        if ($name === null) {
            $this->s->taint += $kinds;
        } else {
            $this->s->captures->capture($name, $kinds);
        }
    }

    /**
     * @param array<string, mixed> $node
     * @param list<array<string, mixed>> $unit
     */
    private function statusCapture(array $node, array $unit): ?string
    {
        $text = $node['t'] === 'list' && !$node['bg'] ? GrammarState::loneText($node) : null;
        if ($text === null || preg_match('~^([A-Za-z_]\w*)=(?:\$\?|\$\{PIPESTATUS\[(\d+)\]\})$~', $text, $m) !== 1) {
            return null;
        }
        $place = isset($m[2]) ? (int) $m[2] : null;

        return ($place === null ? GrammarUnits::statusKept($this->s, $unit) : GrammarUnits::checkPlace($this->s, $unit) === $place) ? $m[1] : null;
    }
}
