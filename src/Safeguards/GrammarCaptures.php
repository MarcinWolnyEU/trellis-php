<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * The statuses a script captures in a variable, for {@see CreditGrammar} (no upstream file; round 20). A shell that goes on after a failure
 * (`set +e`, a Travis item) or a list that must not stop the script (`check || rc=$?`) can still fail the step, if the script ends in
 * `exit $rc`, or exits with it behind a test of the variable. The grammar credits the check only for these shapes, and only when nothing
 * else could change what the variable holds:
 *
 * - the **capture** is `check || V=$?` or, with the shell past errexit, `check` and then `V=$?` / `V=${PIPESTATUS[n]}` (n the place of the check in the pipe);
 * - the **consumer** is the last statement `exit $V`, or an `if` whose test reads V (`[ -n "$V" ]`, `[ "$V" -ne 0 ]`, `[ "$V" != 0 ]`) and
 *   whose body ends in `exit $V`;
 * - the variable is assigned nowhere else but by captures and one `V=0` before the first of them, nor set in any other way, and `str` tests
 *   need that there be no `V=0` and `ne0` tests that there be one.
 */
final class GrammarCaptures
{
    /** @var array<string, array<string, true>> the kinds of the checks captured in each variable and not yet read by a consumer */
    private array $pending = [];
    /** @var array<string, int> */
    private array $captures = [];
    /** @var array<string, int> */
    private array $inits = [];
    /** @var array<string, bool> whether the `V=0` came before the first capture */
    private array $initFirst = [];
    /** @var array<string, array{0: string, 1: array<string, true>}> the way each consumed variable is read and the kinds it settled */
    private array $settled = [];

    /** A statement `V=0` / `export V=0`. */
    public function init(string $name): void
    {
        $this->inits[$name] = ($this->inits[$name] ?? 0) + 1;
        $this->initFirst[$name] = $this->initFirst[$name] ?? !isset($this->captures[$name]);
    }

    /** @param array<string, true> $kinds */
    public function capture(string $name, array $kinds): void
    {
        $this->captures[$name] = ($this->captures[$name] ?? 0) + 1;
        $this->pending[$name] = ($this->pending[$name] ?? []) + $kinds;
    }

    /** Whether the variable holds a status no consumer has read yet. */
    public function has(string $name): bool
    {
        return isset($this->pending[$name]);
    }

    /** A consumer read the variable: the kinds captured so far are settled, under the conditions of {@see self::unsettled()}. */
    public function consume(string $name, string $how): void
    {
        $this->settled[$name] = [$how, ($this->settled[$name][1] ?? []) + ($this->pending[$name] ?? [])];
        unset($this->pending[$name]);
    }

    /**
     * The kinds of the captures that do not make a check credited: no consumer reads them, or something else sets the variable.
     *
     * @return array<string, true>
     */
    public function unsettled(GrammarFacts $facts): array
    {
        $kinds = [];
        foreach ($this->pending as $captured) {
            $kinds += $captured;
        }
        foreach ($this->settled as $name => [$how, $captured]) {
            $kinds += $this->consistent($name, $how, $facts) ? [] : $captured;
        }

        return $kinds;
    }

    private function consistent(string $name, string $how, GrammarFacts $facts): bool
    {
        $inits = $this->inits[$name] ?? 0;
        if ($facts->tampers($name) || $facts->assignments($name) !== ($this->captures[$name] ?? 0) + $inits || $inits > 1) {
            return false;
        }

        return match ($how) {
            'str' => $inits === 0,
            'ne0' => $inits === 1 && $this->initFirst[$name],
            default => $inits === 0 || $this->initFirst[$name],
        };
    }
}
