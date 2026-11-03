<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * Which Jenkinsfile tokens run, and whether they gate (no upstream file; see
 * {@see JenkinsSteps}). One pass over the token stream with brace tracking;
 * a brace is labelled by the identifier before it (or before its
 * parenthesized arguments). Nothing is evaluated.
 *
 * - Tokens inside the top-level `pipeline { }` block **gate**, except inside
 *   `warnError(...) { }`, `post { }` and a `catchError(...) { }` whose
 *   `buildResult` is `'SUCCESS'`, `'UNSTABLE'` or `null` (those cannot fail
 *   the build, so they are reported with a reason). `catchError` without such a
 *   `buildResult` defaults to `FAILURE` and gates.
 * - `try { … } catch (e) { … }` swallows a failure — the try block does not gate — unless the catch body
 *   rethrows or fails the build (it holds `error`, `throw` or `FAILURE`). `try`/`finally` without `catch`
 *   gates. The check is bounded by the size of the catch body.
 * - A function body `def name(...) { }` runs only when it is called: its
 *   tokens take the status of a call to `name(` found at a position that is
 *   itself read (gating wins over non-gating; calls inside called functions
 *   are followed through a seen set, a few levels deep). An uncalled function
 *   is not read.
 * - Tokens outside the pipeline block and outside any called function are not read.
 */
final class JenkinsBlocks
{
    /** Blocks whose steps cannot fail the build, and the reason. */
    private const NON_GATING = ['warnError' => 'warnError', 'post' => 'a post block'];
    /**
     * The blocks that run what stands in them once, every time they are reached, and pass a failure on (round 24, an allow-list: the directives of a
     * declarative pipeline and the wrapping steps of the common plugins). Any other block (`if`, `else`, `for`, `while`, `catch`, a closure that is
     * handed to a method or kept in a variable, a step of a plugin that is not listed) may run its steps or not: they are not credited.
     */
    private const TRANSPARENT = 'pipeline stages stage steps script parallel matrix node dir ws withEnv withCredentials timeout retry timestamps ansiColor wrap lock sshagent container'
        . ' docker inside image withDockerContainer withDockerRegistry withRegistry withRun configFileProvider try finally catchError agent kubernetes dockerfile options environment'
        . ' tools triggers parameters axes axis when anyOf gitlabCommitStatus gitlabBuilds withMaven withAnt nodejs xvfb withSonarQubeEnv withAWS withKubeConfig podTemplate cache';
    private const OPAQUE_BLOCK = 'a block that is not known to run its steps every time (if, else, for, catch, a closure, a step that is not listed)';
    /** How many times calls inside called functions are followed. */
    private const CALL_ROUNDS = 4;

    /** How many tokens {@see self::failsBuild()} has looked at (a work counter the tests read: twice the tokens of a file, not the product of its nesting). */
    private static int $checks = 0;

    /** The number of token checks since the last call with `$reset`. */
    public static function checks(bool $reset = false): int
    {
        $count = self::$checks;
        if ($reset) {
            self::$checks = 0;
        }

        return $count;
    }

    /**
     * @param list<array{type: string, text: string, line: int, endLine: int, first: bool, triple: bool}> $tokens
     * @param array<string, mixed> $names the variables the file sets, by name ({@see CiEnvironment::ofJenkins()})
     * @return array<int, string|null> token index => `null` when it gates, else why it does not; absent when it is not read
     */
    public static function status(array $tokens, array $names = []): array
    {
        $pairs = self::parenPairs($tokens);
        $index = self::index($tokens) + ['when' => JenkinsWhen::stages($tokens, $pairs['brace'], $names)];
        $context = self::contexts($tokens, $pairs, $index);
        $defs = self::definitions($context);
        $calls = self::calls($tokens, $pairs, $defs);
        $called = [];
        for ($round = 0; $round < self::CALL_ROUNDS; $round++) {
            $called = self::followCalls($calls, $context, $called);
        }
        $status = [];
        foreach ($context as $i => $block) {
            $own = self::statusIn($block, $called);
            if ($own !== false) {
                $status[$i] = $own;
            }
        }
        if (self::hasSkippingCondition($tokens)) {
            // round 20: a stage that a `when { expression { … } }` or `when { not { … } }` may skip is not found from here, so the file credits nothing
            $status = array_map(static fn(?string $why): string => $why ?? 'a when { expression { … } } or when { not { … } } condition may skip a stage', $status);
        }

        return $status;
    }

    /**
     * Whether the file has a `when` condition that may skip a stage and is not read: `expression { … }` (what it returns is not evaluated;
     * `{ false }` and `{ return false }` never run the stage) or `not { … }` (a stage that runs only when something is not so). A `when` with
     * `branch`, `environment` or `changeset` only is a guard on the run, and is credited as it was.
     *
     * @param list<array{type: string, text: string, line: int, endLine: int, first: bool, triple: bool}> $tokens
     */
    private static function hasSkippingCondition(array $tokens): bool
    {
        foreach ($tokens as $i => $token) {
            if (($token['text'] === 'expression' || $token['text'] === 'not') && self::punct($tokens[$i + 1] ?? []) === '{') {
                return true;
            }
        }

        return false;
    }

    /**
     * The block context of every identifier token: the innermost block's reason, function and whether it is inside the pipeline.
     *
     * @param list<array{type: string, text: string, line: int, endLine: int, first: bool, triple: bool}> $tokens
     * @param array{close: array<int, int>, open: array<int, int>, brace: array<int, int>} $pairs
     * @param array{fails: array{0: list<int>, 1: list<int>}, buildResult: array<int, int>, when: array<int, true>} $index
     * @return array<int, array{why: string|null, def: string|null, pipeline: bool}>
     */
    private static function contexts(array $tokens, array $pairs, array $index): array
    {
        $contexts = [];
        $stack = [];
        $pipelineSeen = false;
        $waits = null;
        foreach ($tokens as $i => $token) {
            $punct = self::punct($token);
            if ($punct === '{') {
                $label = self::label($tokens, $i, $pairs);
                $opensPipeline = $stack === [] && !$pipelineSeen && $label === 'pipeline';
                $pipelineSeen = $pipelineSeen || $opensPipeline;
                $stack[] = self::child(self::top($stack), $label, $opensPipeline, $waits ?? self::reason($label, $tokens, $i, $pairs, $index));
            } elseif ($punct === '}') {
                array_pop($stack);
            } elseif ($token['type'] === 'ident') {
                // (round 24: what stands after an `input` waits for a person)
                $waits = self::waiting($waits, self::top($stack), $tokens, $i);
                $contexts[$i] = ['why' => self::top($stack)['why'] ?? $waits] + self::top($stack);
            }
        }

        return $contexts;
    }

    /**
     * Why the tokens from here on wait: an `input` stood before them in the pipeline ({@see JenkinsWhen::isInput()}); `null` when none did.
     *
     * @param array{why: string|null, def: string|null, pipeline: bool} $top
     * @param list<array{type: string, text: string, line: int, endLine: int, first: bool, triple: bool}> $tokens
     */
    private static function waiting(?string $waits, array $top, array $tokens, int $i): ?string
    {
        return $waits ?? ($top['pipeline'] && JenkinsWhen::isInput($tokens, $i) ? JenkinsWhen::INPUT : null);
    }

    /**
     * The context of the innermost open block, or the top level's.
     *
     * @param list<array{why: string|null, def: string|null, pipeline: bool}> $stack
     * @return array{why: string|null, def: string|null, pipeline: bool}
     */
    private static function top(array $stack): array
    {
        return $stack === [] ? ['why' => null, 'def' => null, 'pipeline' => false] : $stack[count($stack) - 1];
    }

    /**
     * The context of a block opened inside `$parent`: it inherits the parent's reason, function and pipeline.
     *
     * @param array{why: string|null, def: string|null, pipeline: bool} $parent
     * @return array{why: string|null, def: string|null, pipeline: bool}
     */
    private static function child(array $parent, ?string $label, bool $opensPipeline, ?string $reason): array
    {
        return [
            'why' => $parent['why'] ?? $reason,
            'def' => $parent['def'] ?? (str_starts_with((string) $label, 'def:') ? substr((string) $label, 4) : null),
            'pipeline' => $parent['pipeline'] || $opensPipeline,
        ];
    }

    /**
     * The status a context gives its tokens: `false` when they are not read, `null` when they gate, else the reason.
     *
     * @param array{why: string|null, def: string|null, pipeline: bool} $block
     * @param array<string, string|null> $called function name => the status of its calls (`null` = a gating call)
     */
    private static function statusIn(array $block, array $called): string|false|null
    {
        if ($block['def'] !== null) {
            return array_key_exists($block['def'], $called) ? ($block['why'] ?? $called[$block['def']]) : false;
        }

        return $block['pipeline'] ? $block['why'] : false;
    }

    /**
     * The function names a `def name(…) { }` defines.
     *
     * @param array<int, array{why: string|null, def: string|null, pipeline: bool}> $context
     * @return array<string, true>
     */
    private static function definitions(array $context): array
    {
        $defs = [];
        foreach ($context as $block) {
            if ($block['def'] !== null) {
                $defs[$block['def']] = true;
            }
        }

        return $defs;
    }

    /**
     * Calls `name(…)` of a defined function (not its header `def name(…) {`, not a member access): token index => name.
     *
     * @param list<array{type: string, text: string, line: int, endLine: int, first: bool, triple: bool}> $tokens
     * @param array{close: array<int, int>, open: array<int, int>, brace: array<int, int>} $pairs
     * @param array<string, true> $defs
     * @return array<int, string>
     */
    private static function calls(array $tokens, array $pairs, array $defs): array
    {
        $calls = [];
        foreach ($defs === [] ? [] : $tokens as $i => $token) {
            if (self::isCall($tokens, $i, $pairs, $defs)) {
                $calls[$i] = $token['text'];
            }
        }

        return $calls;
    }

    /**
     * Token `$i` is a call `name(` of a defined function: not a member access and not the header `def name(…) {`.
     *
     * @param list<array{type: string, text: string, line: int, endLine: int, first: bool, triple: bool}> $tokens
     * @param array{close: array<int, int>, open: array<int, int>, brace: array<int, int>} $pairs
     * @param array<string, true> $defs
     */
    private static function isCall(array $tokens, int $i, array $pairs, array $defs): bool
    {
        if ($tokens[$i]['type'] !== 'ident' || !isset($defs[$tokens[$i]['text']]) || self::punct($tokens[$i + 1] ?? []) !== '(') {
            return false;
        }
        $close = $pairs['open'][$i + 1] ?? null;

        return ($tokens[$i - 1]['text'] ?? '') !== '.' && ($close === null || ($tokens[$close + 1]['text'] ?? '') !== '{');
    }

    /**
     * One more round of call following: each call at a read position makes its function called (a gating call wins).
     *
     * @param array<int, string> $calls
     * @param array<int, array{why: string|null, def: string|null, pipeline: bool}> $context
     * @param array<string, string|null> $called
     * @return array<string, string|null>
     */
    private static function followCalls(array $calls, array $context, array $called): array
    {
        foreach ($calls as $i => $name) {
            $status = isset($context[$i]) ? self::statusIn($context[$i], $called) : false;
            if ($status === false) {
                continue;
            }
            if (!array_key_exists($name, $called) || $status === null) {
                $called[$name] = $status;
            }
        }

        return $called;
    }

    /**
     * @param array{type?: string, text?: string} $token
     */
    private static function punct(array $token): string
    {
        return ($token['type'] ?? '') === 'punct' ? (string) ($token['text'] ?? '') : '';
    }

    /**
     * Why a block labelled `$label` cannot fail the build, or `null` when it can.
     *
     * @param list<array{type: string, text: string, line: int, endLine: int, first: bool, triple: bool}> $tokens
     * @param array{close: array<int, int>, open: array<int, int>, brace: array<int, int>} $pairs
     * @param array{fails: array{0: list<int>, 1: list<int>}, buildResult: array<int, int>, when: array<int, true>} $index
     */
    private static function reason(?string $label, array $tokens, int $brace, array $pairs, array $index): ?string
    {
        if (isset($index['when'][$brace])) {
            return JenkinsWhen::WHY;
        }
        if ($label === 'catchError') {
            return self::catchErrorReason($tokens, $pairs['close'][$brace - 1] ?? null, $brace - 1, $index['buildResult']);
        }
        if ($label === 'try') {
            return self::tryReason($tokens, $pairs['brace'][$brace] ?? null, $pairs, $index['fails']);
        }

        return self::NON_GATING[(string) $label] ?? self::opaque((string) $label);
    }

    /** Why a block with this label is not known to run its steps every time, or `null` when it is one of {@see self::TRANSPARENT} or the body of a function. */
    private static function opaque(string $label): ?string
    {
        static $transparent = null;
        $transparent ??= array_flip(explode(' ', self::TRANSPARENT));

        return isset($transparent[$label]) || str_starts_with($label, 'def:') ? null : self::OPAQUE_BLOCK;
    }

    /**
     * A `try` block followed by one or more `catch (e) { … }` none of which rethrows or fails the build swallows the
     * failure; every catch is checked, not only the first.
     *
     * @param list<array{type: string, text: string, line: int, endLine: int, first: bool, triple: bool}> $tokens
     * @param array{close: array<int, int>, open: array<int, int>, brace: array<int, int>} $pairs
     * @param array{0: list<int>, 1: list<int>} $fails
     */
    private static function tryReason(array $tokens, ?int $close, array $pairs, array $fails): ?string
    {
        $swallowed = false;
        while ($close !== null && ($catch = self::catchBody($tokens, $close, $pairs)) !== null) {
            if (self::rethrows($catch, $fails)) {
                return null;
            }
            $swallowed = true;
            $close = $catch[1];
        }

        return $swallowed ? 'try/catch swallows the failure' : null;
    }

    /**
     * Whether a catch body fails the build or throws again: `throw`, `FAILURE`, or a call of the `error` step
     * (`error 'msg'`, `error("msg")`). A call of the step counts even when the catch parameter is named `error`
     * (`error(error.message)`); the parameter used as a value (`catch (error) { echo error.message }`) and a member
     * access (`x.error(…)`) do not. The answer is a difference of two prefix sums ({@see self::index()}), so a catch
     * body is never walked: nested try/catch blocks cost linear time, not quadratic.
     *
     * @param array{0: int, 1: int, 2: string} $catch the body's `{` and `}` indexes and the parameter name
     * @param array{0: list<int>, 1: list<int>} $fails prefix counts of the failing tokens, for a parameter that is not named `error` and for one that is
     */
    private static function rethrows(array $catch, array $fails): bool
    {
        $prefix = $fails[$catch[2] === 'error' ? 1 : 0];

        return $prefix[$catch[1]] - $prefix[$catch[0] + 1] > 0;
    }

    /**
     * What the block labelling reads once per token list: `fails`, for each of the two kinds of catch parameter (named
     * `error` or not), the number of failing tokens before each index ({@see self::failsBuild()}); and `buildResult`, for
     * each index, the first index at or after it that holds `buildResult` followed by `:` (or the token count).
     *
     * @param list<array{type: string, text: string, line: int, endLine: int, first: bool, triple: bool}> $tokens
     * @return array{fails: array{0: list<int>, 1: list<int>}, buildResult: array<int, int>}
     */
    private static function index(array $tokens): array
    {
        $count = count($tokens);
        $fails = [[0], [0]];
        foreach ($tokens as $k => $token) {
            $fails[0][] = $fails[0][$k] + (self::failsBuild($tokens, $k, '') ? 1 : 0);
            $fails[1][] = $fails[1][$k] + (self::failsBuild($tokens, $k, 'error') ? 1 : 0);
        }
        $next = array_fill(0, $count + 1, $count);
        for ($k = $count - 1; $k >= 0; $k--) {
            $next[$k] = $tokens[$k]['text'] === 'buildResult' && ($tokens[$k + 1]['text'] ?? '') === ':' ? $k : $next[$k + 1];
        }

        return ['fails' => $fails, 'buildResult' => $next];
    }
    /**
     * Whether the token at `$k` fails the build: `throw`, a call of the `error` step, or a build result that is set to a
     * failure: `currentBuild.result = 'FAILURE'` (or `= Result.FAILURE`), `….setResult(Result.FAILURE)` and
     * `catchError(buildResult: 'FAILURE')`. The word alone is not enough: `echo 'FAILURE'`, `notify(status: 'FAILURE')`
     * and `def status = 'FAILURE'` do not fail anything.
     *
     * @param list<array{type: string, text: string, line: int, endLine: int, first: bool, triple: bool}> $tokens
     */
    private static function failsBuild(array $tokens, int $k, string $parameter): bool
    {
        self::$checks++;
        $text = $tokens[$k]['text'];

        return match (true) {
            $text === 'throw' => true,
            $text === 'error' => ($tokens[$k - 1]['text'] ?? '') !== '.' && self::callsStep($tokens[$k + 1] ?? null, $tokens[$k], $text === $parameter),
            $text === 'FAILURE' || $text === 'ABORTED' => self::setsFailedResult($tokens, $k),
            default => false,
        };
    }

    /**
     * Whether the `FAILURE` at `$k` (a string, or the last part of `Result.FAILURE` / `hudson.model.Result.FAILURE`) is the
     * value of an assignment to `currentBuild.result`, the argument of `setResult(`, or `buildResult:`.
     *
     * @param list<array{type: string, text: string, line: int, endLine: int, first: bool, triple: bool}> $tokens
     */
    private static function setsFailedResult(array $tokens, int $k): bool
    {
        $p = $k - 1;
        while (self::word($tokens, $p) === '.' && self::kind($tokens, $p - 1) === 'ident') {
            $p -= 2;
        }
        $name = self::word($tokens, $p - 1);

        return match (self::word($tokens, $p)) {
            '=' => $name === 'result' && self::word($tokens, $p - 2) === '.' && self::word($tokens, $p - 3) === 'currentBuild',
            '(' => $name === 'setResult',
            ':' => $name === 'buildResult',
            default => false,
        };
    }

    /**
     * The text of token `$i`, or `''` outside the list.
     *
     * @param list<array{type: string, text: string, line: int, endLine: int, first: bool, triple: bool}> $tokens
     */
    private static function word(array $tokens, int $i): string
    {
        return $tokens[$i]['text'] ?? '';
    }

    /**
     * The type of token `$i`, or `''` outside the list.
     *
     * @param list<array{type: string, text: string, line: int, endLine: int, first: bool, triple: bool}> $tokens
     */
    private static function kind(array $tokens, int $i): string
    {
        return $tokens[$i]['type'] ?? '';
    }
    /**
     * Whether `$next` is the argument of a step call that starts at `$word`: `(`, or — unless `$word` is the catch
     * parameter itself — a string or a word on the same line.
     *
     * @param array{type: string, text: string, line: int, endLine: int, first: bool, triple: bool}|null $next
     * @param array{type: string, text: string, line: int, endLine: int, first: bool, triple: bool} $word
     */
    private static function callsStep(?array $next, array $word, bool $isParameter): bool
    {
        if ($next === null || $next['line'] !== $word['line']) {
            return false;
        }
        if ($next['text'] === '(') {
            return true;
        }

        return !$isParameter && ($next['type'] === 'string' || $next['type'] === 'ident');
    }

    /**
     * The `{` and `}` token indexes of the `catch (e) { … }` that follows the try block closing at `$close`, and the
     * parameter name, if there is one.
     *
     * @param list<array{type: string, text: string, line: int, endLine: int, first: bool, triple: bool}> $tokens
     * @param array{close: array<int, int>, open: array<int, int>, brace: array<int, int>} $pairs
     * @return array{0: int, 1: int, 2: string}|null
     */
    private static function catchBody(array $tokens, int $close, array $pairs): ?array
    {
        $paren = $pairs['open'][$close + 2] ?? null;
        if (($tokens[$close + 1]['text'] ?? '') !== 'catch' || $paren === null) {
            return null;
        }
        $end = $pairs['brace'][$paren + 1] ?? null;

        return $end !== null ? [$paren + 1, $end, $tokens[$paren - 1]['text'] ?? ''] : null;
    }

    /**
     * `catchError(buildResult: 'SUCCESS'|'UNSTABLE'|null, …)` does not fail the build; the default and `'FAILURE'` do.
     *
     * @param list<array{type: string, text: string, line: int, endLine: int, first: bool, triple: bool}> $tokens
     * @param array<int, int> $buildResult
     */
    private static function catchErrorReason(array $tokens, ?int $open, int $close, array $buildResult): ?string
    {
        if ($open === null) {
            return null;
        }
        $k = $buildResult[$open + 1] ?? count($tokens);
        if ($k + 2 >= $close) {
            return null;
        }
        $value = $tokens[$k + 2];
        $non = ($value['type'] === 'string' && in_array(strtoupper($value['text']), ['SUCCESS', 'UNSTABLE'], true))
            || ($value['type'] === 'ident' && $value['text'] === 'null');

        return $non ? "catchError(buildResult: {$value['text']})" : null;
    }

    /**
     * @param list<array{type: string, text: string, line: int, endLine: int, first: bool, triple: bool}> $tokens
     * @return array{close: array<int, int>, open: array<int, int>, brace: array<int, int>} closing => opening index, and opening => closing index
     */
    private static function parenPairs(array $tokens): array
    {
        $open = [];
        $braces = [];
        $pairs = ['close' => [], 'open' => [], 'brace' => []];
        foreach ($tokens as $i => $token) {
            $punct = self::punct($token);
            if ($punct === '(') {
                $open[] = $i;
            } elseif ($punct === ')') {
                $from = array_pop($open) ?? $i;
                $pairs['close'][$i] = $from;
                $pairs['open'][$from] = $i;
            } elseif ($punct === '{') {
                $braces[] = $i;
            } elseif ($punct === '}' && $braces !== []) {
                $pairs['brace'][array_pop($braces)] = $i;
            }
        }

        return $pairs;
    }

    /**
     * The name that labels the `{` at `$i`: the identifier before it, or before its `(…)` arguments; `def:name` for `def name(…) {`.
     *
     * @param list<array{type: string, text: string, line: int, endLine: int, first: bool, triple: bool}> $tokens
     * @param array{close: array<int, int>, open: array<int, int>, brace: array<int, int>} $pairs
     */
    private static function label(array $tokens, int $i, array $pairs): ?string
    {
        $previous = $i - 1;
        if (isset($pairs['close'][$previous]) && ($tokens[$previous]['text'] ?? '') === ')') {
            $name = $pairs['close'][$previous] - 1;
            $identifier = self::identifier($tokens, $name);

            return ($tokens[$name - 1]['text'] ?? '') === 'def' && $identifier !== null ? 'def:' . $identifier : $identifier;
        }

        return self::identifier($tokens, $previous);
    }

    /**
     * @param list<array{type: string, text: string, line: int, endLine: int, first: bool, triple: bool}> $tokens
     */
    private static function identifier(array $tokens, int $at): ?string
    {
        $token = $tokens[$at] ?? null;

        return $token !== null && $token['type'] === 'ident' ? $token['text'] : null;
    }
}
