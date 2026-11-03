<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

use Closure;
use WeakMap;

/**
 * The `ci-pipeline` safeguard: is there a CI configuration, and does it run a
 * recognized check (no upstream file; SPEC §5.5 CI providers).
 *
 * Per CI file ({@see SafeguardContext::$ciConfigs}):
 *
 * - a file with an `issue` (unparseable YAML, Scripted Pipeline) → `unknown`;
 * - a file where a command is a recognized check (lint, typecheck, test, a
 *   catalog tool, an inline coverage minimum), references a composer script
 *   whose reference closure contains one, or `uses` a recognized action
 *   (`pre-commit/action`, the ZAP actions) → `structurally-wired`;
 * - any other file → `configured`; when its only checks run behind `|| true` or
 *   in non-gating steps (`continue-on-error`, `allow_failure`, a manual job, an
 *   epilogue, …) a note says they run but do not gate.
 *
 * The level is the highest per-file level; no CI file is `absent`. A file's
 * `issue` or `externals` (`include:`, `orbs:`, `@Library`, …) never raise
 * it. Notes report each provider, what was not read or followed, that
 * `shivammathur/setup-php` only installs tooling, and the opaque task
 * runners (`phing`, `robo`) whose targets are unverified. Passing execution
 * is never inferred.
 */
final class CiPipeline
{
    /** How many unread files and unfollowed constructs the notes list one by one. */
    private const MAX_LISTED = 10;
    /** @var WeakMap<SafeguardContext, array<string, true>>|null */
    private static ?WeakMap $checkScripts = null;
    private const SETUP_PHP_RE = '~^shivammathur/setup-php@~';

    /**
     * @return array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}
     */
    public static function inspect(SafeguardContext $ctx): array
    {
        if ($ctx->ciConfigs === []) {
            return Types::absent();
        }
        $workflows = [];
        foreach ($ctx->workflows as $workflow) {
            $workflows[$workflow['path']] = $workflow;
        }
        $levels = [];
        foreach ($ctx->ciConfigs as $file) {
            $levels[$file['path']] = self::fileLevel($ctx, $file, $workflows[$file['path']] ?? null);
        }
        $top = array_reduce(
            $levels,
            static fn(string $best, string $level): string => Types::EVIDENCE_RANK[$level] > Types::EVIDENCE_RANK[$best] ? $level : $best,
            'absent',
        );

        return [
            'level' => $top,
            'locations' => array_map(static fn(array $file): array => ['path' => $file['path']], $ctx->ciConfigs),
            'notes' => self::notes($ctx, $levels),
            'findings' => [],
        ];
    }

    /**
     * @param array{path: string, provider: string, issue?: string, externals: list<string>} $file
     * @param array{path: string, commands: list<array{text: string, line: int}>, uses: list<string>}|null $workflow
     */
    private static function fileLevel(SafeguardContext $ctx, array $file, ?array $workflow): string
    {
        if (isset($file['issue'])) {
            return 'unknown';
        }

        return $workflow !== null && self::runsCheck($ctx, $workflow) ? 'structurally-wired' : 'configured';
    }

    /** @param array{path: string, commands: list<array{text: string, line: int}>, uses: list<string>} $workflow */
    private static function runsCheck(SafeguardContext $ctx, array $workflow): bool
    {
        foreach ($workflow['commands'] as $command) {
            if (self::isCheckCommand($command['text']) || self::referencesCheck($ctx, $command['text'])) {
                return true;
            }
        }
        foreach ($workflow['uses'] as $uses) {
            if (self::isCheckAction($uses)) {
                return true;
            }
        }

        return false;
    }

    private static function isCheckAction(string $uses): bool
    {
        return CiActions::kindOf($uses) !== null || preg_match(Hooks::PRE_COMMIT_ACTION_RE, $uses) === 1 || ToolChecks::matchesAnyAction($uses);
    }

    /**
     * Why the file's checks cannot gate, in words, or `null` when none of them runs without gating: the reasons of the commands that
     * match only in their masked invocations ({@see MaskReason}), a non-gating step, or a non-gating action.
     *
     * @param array{path: string, commands: list<array{text: string, line: int}>, uses: list<string>, nonGating?: list<array{text: string, line: int, why?: string}>, nonGatingUses?: list<string>} $workflow
     */
    private static function nonGatingWhy(SafeguardContext $ctx, array $workflow): ?string
    {
        $check = static fn(string $command): bool => self::isCheckCommand($command) || self::referencesCheck($ctx, $command);
        $masked = static fn(string $command): bool => Shell::underMask(static fn(): bool => $check($command));
        $maskedCommands = array_values(array_filter(array_column($workflow['commands'], 'text'), $masked));
        $parts = [...($maskedCommands === [] ? [] : [MaskReason::phraseAll($maskedCommands)]), ...(self::runsInNonGatingSteps($workflow, $check, $masked) ? ['in non-gating steps'] : [])];

        return $parts === [] ? null : implode(' and ', $parts);
    }

    /**
     * Whether a step the walker collected as non-gating, or a non-gating action, is a check.
     *
     * @param array{nonGating?: list<array{text: string, line: int, why?: string}>, nonGatingUses?: list<string>} $workflow
     * @param Closure(string): bool $check
     * @param Closure(string): bool $masked
     */
    private static function runsInNonGatingSteps(array $workflow, Closure $check, Closure $masked): bool
    {
        foreach ($workflow['nonGating'] ?? [] as $command) {
            if ($check($command['text']) || $masked($command['text'])) {
                return true;
            }
        }

        return array_filter($workflow['nonGatingUses'] ?? [], self::isCheckAction(...)) !== [];
    }

    private static function isCheckCommand(string $command): bool
    {
        return Shell::recognizeCheck($command) !== null
            || Shell::hasCoverageMinimum($command)
            || Shell::invokesPhpcpd($command)
            || Shell::invokesJscpd($command)
            || Hooks::runsHooks($command)
            || ToolChecks::matchesAnyTool($command);
    }

    /** True when `$command` references a composer script whose closure runs a recognized check. */
    private static function referencesCheck(SafeguardContext $ctx, string $command): bool
    {
        $checks = self::scriptsReachingCheck($ctx);
        foreach (Shell::extractRunReferences($command) as $name) {
            if (isset($checks[$name])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The scripts whose reference closure runs a recognized check, computed once per context: a script that runs
     * one itself, and every script that references (transitively) such a script.
     *
     * @return array<string, true>
     */
    private static function scriptsReachingCheck(SafeguardContext $ctx): array
    {
        self::$checkScripts ??= new WeakMap();

        return self::$checkScripts[$ctx] ??= self::computeScriptsReachingCheck($ctx);
    }

    /** @return array<string, true> */
    private static function computeScriptsReachingCheck(SafeguardContext $ctx): array
    {
        $referencedBy = [];
        $reaching = [];
        $queue = [];
        foreach ($ctx->scripts() as $script) {
            foreach (Wiring::scriptReferences($script) as $target) {
                $referencedBy[$target][] = $script['name'];
            }
            if (!isset($reaching[$script['name']]) && self::runsCheckItself($script)) {
                $reaching[$script['name']] = true;
                $queue[] = $script['name'];
            }
        }
        for ($head = 0; $head < count($queue); $head++) {
            foreach ($referencedBy[$queue[$head]] ?? [] as $referrer) {
                if (!isset($reaching[$referrer])) {
                    $reaching[$referrer] = true;
                    $queue[] = $referrer;
                }
            }
        }

        return $reaching;
    }

    /** @param array{name: string, body: string, line: int, commands: list<string>} $script */
    private static function runsCheckItself(array $script): bool
    {
        foreach ($script['commands'] as $command) {
            if (self::isCheckCommand($command)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, string> $levels path => level
     * @return list<string>
     */
    private static function notes(SafeguardContext $ctx, array $levels): array
    {
        return [
            ...self::providerNotes($ctx, $levels),
            ...self::fileNotes($ctx),
            ...self::nonGatingNotes($ctx, $levels),
            ...self::installerNotes($ctx),
        ];
    }

    /**
     * One note per provider: its file count and how many run recognized checks.
     *
     * @param array<string, string> $levels
     * @return list<string>
     */
    private static function providerNotes(SafeguardContext $ctx, array $levels): array
    {
        $files = [];
        $running = [];
        foreach ($ctx->ciConfigs as $file) {
            $files[$file['provider']] = ($files[$file['provider']] ?? 0) + 1;
            $running[$file['provider']] = ($running[$file['provider']] ?? 0) + (int) ($levels[$file['path']] === 'structurally-wired');
        }
        $notes = [];
        foreach ($files as $provider => $count) {
            $notes[] = "{$provider}: {$count} config file(s), {$running[$provider]} run recognized checks";
        }

        return $notes;
    }

    /**
     * What a file's commands could not be read from, or pull in without being followed.
     *
     * @return list<string>
     */
    private static function fileNotes(SafeguardContext $ctx): array
    {
        $unread = [];
        $unfollowed = [];
        foreach ($ctx->ciConfigs as $file) {
            if (isset($file['issue'])) {
                $unread[] = "{$file['path']}: {$file['issue']}; its commands are unverified";
            }
            foreach ($file['externals'] as $external) {
                $unfollowed[] = "{$file['path']}: " . (str_starts_with($external, CiCollector::NOT_READ) ? substr($external, strlen(CiCollector::NOT_READ)) : trim($external) . ' is not followed');
            }
        }

        return [
            ...self::capped($unread, 'CI file(s) are not read'),
            ...self::capped($unfollowed, 'construct(s) are not followed'),
        ];
    }

    /**
     * The first {@see self::MAX_LISTED} notes, then one that counts the rest.
     *
     * @param list<string> $notes
     * @return list<string>
     */
    private static function capped(array $notes, string $what): array
    {
        $rest = count($notes) - self::MAX_LISTED;

        return $rest > 0 ? [...array_slice($notes, 0, self::MAX_LISTED), "and {$rest} more {$what}"] : $notes;
    }

    /**
     * A file at `configured` whose checks run but cannot gate says so.
     *
     * @param array<string, string> $levels path => level
     * @return list<string>
     */
    private static function nonGatingNotes(SafeguardContext $ctx, array $levels): array
    {
        $notes = [];
        foreach ($ctx->workflows as $workflow) {
            $why = ($levels[$workflow['path']] ?? '') === 'configured' ? self::nonGatingWhy($ctx, $workflow) : null;
            if ($why !== null) {
                $notes[] = "{$workflow['path']}: its checks run {$why}, so they do not gate";
            }
        }

        return $notes;
    }

    /**
     * `shivammathur/setup-php` installs tooling, and `phing`/`robo` hide their targets.
     *
     * @return list<string>
     */
    private static function installerNotes(SafeguardContext $ctx): array
    {
        $notes = [];
        if (self::usesSetupPhp($ctx)) {
            $notes[] = 'shivammathur/setup-php is in use; installing PHP or tools is not check evidence';
        }
        $runners = [];
        foreach ($ctx->workflows as $workflow) {
            foreach ($workflow['commands'] as $command) {
                array_push($runners, ...Shell::taskRunners($command['text']));
            }
        }
        if ($runners !== []) {
            $notes[] = 'CI invokes ' . implode(' and ', array_values(array_unique($runners)))
                . '; what runs behind the task runner is unverified';
        }

        return $notes;
    }

    private static function usesSetupPhp(SafeguardContext $ctx): bool
    {
        foreach ($ctx->workflows as $workflow) {
            foreach ([...$workflow['uses'], ...($workflow['nonGatingUses'] ?? [])] as $uses) {
                if (preg_match(self::SETUP_PHP_RE, $uses) === 1) {
                    return true;
                }
            }
        }

        return false;
    }
}
