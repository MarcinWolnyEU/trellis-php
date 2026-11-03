<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * Which local reusable workflows gate (no upstream file). A workflow whose only triggers are `workflow_call` (and
 * `workflow_dispatch`) has no automatic trigger of its own: it runs only when another workflow calls it, from a job
 * that runs. {@see GithubWalker} marks such a workflow with {@see self::MARK} in its externals; this pass, run over all
 * the workflows of a repository, keeps its commands and actions gating when some workflow that runs (one with an
 * automatic trigger of its own, or one that is itself called this way) reaches it through a gating job's
 * `uses: ./.github/workflows/<file>`, followed transitively and cycle-safe. A reusable workflow that nothing reaches,
 * or that only a manual workflow, a job with `if: false` or a job that needs one calls, is moved to the non-gating
 * lists with a reason. The mark never leaves this pass.
 */
final class ReusableWorkflows
{
    /** The marker label in `externals` ({@see GithubWalker}); it holds a NUL byte, so no `uses:` value can equal it. */
    public const MARK = "\0workflow_call";
    private const LOCAL = './.github/workflows/';
    private const REASON = 'the workflow runs only when another workflow calls it, and no workflow that runs calls it';

    /**
     * @param list<array{path: string, issue?: string, commands: list<array{text: string, line: int}>, uses: list<string>, externals: list<string>, nonGating?: list<array{text: string, line: int, why?: string}>, nonGatingUses?: list<string>}> $workflows
     * @return list<array{path: string, issue?: string, commands: list<array{text: string, line: int}>, uses: list<string>, externals: list<string>, nonGating?: list<array{text: string, line: int, why?: string}>, nonGatingUses?: list<string>}>
     */
    public static function resolve(array $workflows): array
    {
        $callable = [];
        foreach ($workflows as $index => $workflow) {
            if (in_array(self::MARK, $workflow['externals'], true)) {
                $callable[$workflow['path']] = true;
                $workflows[$index]['externals'] = array_values(array_diff($workflow['externals'], [self::MARK]));
            }
        }
        if ($callable === []) {
            return $workflows;
        }
        $called = self::reached($workflows, $callable);
        foreach ($workflows as $index => $workflow) {
            if (isset($callable[$workflow['path']]) && !isset($called[$workflow['path']])) {
                $workflows[$index] = self::demoted($workflow);
            }
        }

        return $workflows;
    }

    /**
     * The callable workflows a workflow that runs reaches.
     *
     * @param list<array{path: string, uses: list<string>}> $workflows
     * @param array<string, true> $callable
     * @return array<string, true>
     */
    private static function reached(array $workflows, array $callable): array
    {
        $byPath = [];
        $queue = [];
        foreach ($workflows as $workflow) {
            $byPath[$workflow['path']] = $workflow['uses'];
            if (!isset($callable[$workflow['path']])) {
                $queue[] = $workflow['path'];
            }
        }
        $called = [];
        for ($i = 0; $i < count($queue); $i++) {
            foreach ($byPath[$queue[$i]] as $uses) {
                $target = str_starts_with($uses, self::LOCAL) ? substr($uses, 2) : null;
                if ($target !== null && isset($callable[$target]) && !isset($called[$target])) {
                    $called[$target] = true;
                    $queue[] = $target;
                }
            }
        }

        return $called;
    }

    /**
     * @param array{path: string, issue?: string, commands: list<array{text: string, line: int}>, uses: list<string>, externals: list<string>, nonGating?: list<array{text: string, line: int, why?: string}>, nonGatingUses?: list<string>} $workflow
     * @return array{path: string, issue?: string, commands: list<array{text: string, line: int}>, uses: list<string>, externals: list<string>, nonGating?: list<array{text: string, line: int, why?: string}>, nonGatingUses?: list<string>}
     */
    private static function demoted(array $workflow): array
    {
        $nonGating = $workflow['nonGating'] ?? [];
        foreach ($workflow['commands'] as $command) {
            $nonGating[] = $command + ['why' => self::REASON];
        }
        $workflow['commands'] = [];
        $workflow['nonGating'] = $nonGating;
        $workflow['nonGatingUses'] = [...($workflow['nonGatingUses'] ?? []), ...$workflow['uses']];
        $workflow['uses'] = [];

        return $workflow;
    }
}
