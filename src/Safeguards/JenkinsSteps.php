<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * Literal shell steps of a Jenkinsfile (no upstream file; SPEC §5.5 CI
 * providers).
 *
 * Only a **Declarative Pipeline** (a `pipeline {` line outside comments) is
 * read: its `sh`, `bat`, `powershell` and `pwsh` steps with literal string
 * arguments become commands. A Scripted Pipeline is arbitrary Groovy, so the
 * caller reports it as unreadable and no step is read from it.
 *
 * Step shapes: `sh 'x'`, `sh "x"`, triple-quoted bodies (each inner line is
 * its own command at its own line), `sh(script: 'x', returnStatus: true)`,
 * `sh(returnStatus: true, script: 'x')`, `sh label: 'y', script: 'x'`, and
 * steps inline in braces (`steps { sh 'x' }`). Steps are read inside the
 * top-level `pipeline { }` block and inside a `def name() { }` that is called
 * from a read position ({@see JenkinsBlocks}); a step inside `warnError { }`,
 * `post { }`, a `catchError { }` that cannot fail the build, or with a
 * `returnStatus:` that is not the literal `false`, does not gate: it is returned as non-gating with a reason. A step name inside a string,
 * behind a `.` (`obj.sh(…)`) or comment, or an argument that is not a single
 * string literal (`sh 'a' + b`) is never a command. Library and file loading
 * (`@Library`, `library(`, `load `) is recorded as external and not followed.
 */
final class JenkinsSteps
{
    /** The shell steps whose script argument is a command. */
    private const STEPS = ['sh', 'bat', 'powershell', 'pwsh'];
    /** The most tokens one step's arguments may span; a longer list is not read (keeps the scan linear). */
    private const MAX_ARGUMENT_TOKENS = 256;
    /** Constructs that pull Groovy from elsewhere, in report order. */
    public const EXTERNALS = ['@Library', 'library(', 'load '];

    /**
     * @return array{declarative: bool, commands: list<array{text: string, line: int}>, nonGating: list<array{text: string, line: int, why: string}>, externals: list<string>}
     */
    public static function read(string $text, ?CiFiles $files = null): array
    {
        $tokens = GroovyTokens::tokenize($text);
        // (round 23: the variables of `environment { }` and `withEnv` are the file's, for every step of it)
        $variables = CiEnvironment::ofJenkins($text);
        // (round 24, from the fuzz: a variable a `when { environment }` reads is no guard of the scripts on an environment the condition leaves free)
        preg_match_all('~\benvironment\s+name\s*:\s*[\'"]([A-Za-z_]\w*)[\'"]~', $text, $when);
        $names = array_values(array_unique([...CiEnvironment::names($variables), ...$when[1]]));
        $steps = self::steps($tokens, new CiBudget($files), [CiEnvironment::modes($variables), $names, $variables]);

        return [
            'declarative' => self::isDeclarative($tokens),
            'commands' => $steps['commands'],
            'nonGating' => $steps['nonGating'],
            'externals' => self::externals($tokens),
        ];
    }

    /**
     * A `pipeline {` opening at the start of a line.
     *
     * @param list<array{type: string, text: string, line: int, endLine: int, first: bool, triple: bool}> $tokens
     */
    private static function isDeclarative(array $tokens): bool
    {
        foreach ($tokens as $i => $token) {
            if ($token['first'] && $token['text'] === 'pipeline' && $token['type'] === 'ident'
                && self::isPunctOnLine($tokens[$i + 1] ?? null, '{', $token['line'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array{type: string, text: string, line: int, endLine: int, first: bool, triple: bool}|null $token
     */
    private static function isPunctOnLine(?array $token, string $text, int $line): bool
    {
        return $token !== null && $token['type'] === 'punct' && $token['text'] === $text && $token['line'] === $line;
    }

    /**
     * @param list<array{type: string, text: string, line: int, endLine: int, first: bool, triple: bool}> $tokens
     * @param array{0: int, 1: list<string>, 2?: array<string, mixed>} $shell the modes and the names the variables of the file give a script, and the variables
     * @return array{commands: list<array{text: string, line: int}>, nonGating: list<array{text: string, line: int, why: string}>}
     */
    private static function steps(array $tokens, CiBudget $budget, array $shell): array
    {
        $commands = [];
        $nonGating = [];
        $status = JenkinsBlocks::status($tokens, $shell[2] ?? []);
        foreach ($tokens as $i => $token) {
            if (!self::isRead($tokens, $i, $status)) {
                continue;
            }
            $arguments = self::arguments($tokens, $i);
            $why = $status[$i] ?? (self::returnsStatus($arguments) ? 'returnStatus: true' : null);
            $modes = $shell[0] | CiCommands::NO_PIPEFAIL | ($tokens[$i]['text'] === 'sh' ? CiCommands::POSIX_SH : CiCommands::LAST_ONLY | ($tokens[$i]['text'] === 'bat' ? 0 : CiCommands::POWERSHELL));
            foreach (self::argumentCommands($arguments, $budget, $modes, $shell[1]) as $command) {
                if ($why === null) {
                    $commands[] = $command;
                } else {
                    $nonGating[] = $command + ['why' => $why];
                }
            }
        }

        return ['commands' => $commands, 'nonGating' => $nonGating];
    }

    /**
     * Token `$i` is a shell step (`sh`, `bat`, …) at a position that is read, and not a member access.
     *
     * @param list<array{type: string, text: string, line: int, endLine: int, first: bool, triple: bool}> $tokens
     * @param array<int, string|null> $status
     */
    private static function isRead(array $tokens, int $i, array $status): bool
    {
        return $tokens[$i]['type'] === 'ident' && in_array($tokens[$i]['text'], self::STEPS, true)
            && array_key_exists($i, $status) && !self::isMemberAccess($tokens, $i);
    }

    /**
     * The commands of the script strings among a step's arguments.
     *
     * @param list<list<array{type: string, text: string, line: int, endLine: int, first: bool, triple: bool}>> $arguments
     * @param list<string> $names the variables the file sets ({@see CiEnvironment::names()})
     * @return list<array{text: string, line: int}>
     */
    private static function argumentCommands(array $arguments, CiBudget $budget, int $modes, array $names): array
    {
        $commands = [];
        foreach ($arguments as $position => $argument) {
            $string = self::scriptString($argument, $position);
            if ($string !== null) {
                array_push($commands, ...self::stringCommands($string, $budget, $modes, $names));
            }
        }

        return $commands;
    }

    /**
     * A step with a `returnStatus:` that is not a literal `false` does not fail the build on a non-zero exit (round 24: round 23 read a literal `true` only,
     * and `returnStatus: 1 == 1` gated).
     *
     * @param list<list<array{type: string, text: string, line: int, endLine: int, first: bool, triple: bool}>> $arguments
     */
    private static function returnsStatus(array $arguments): bool
    {
        foreach ($arguments as $argument) {
            if (($argument[0]['text'] ?? '') === 'returnStatus' && !(count($argument) === 3 && $argument[2]['text'] === 'false')) {
                return true;
            }
        }

        return false;
    }

    /**
     * The externals found, in {@see self::EXTERNALS} order.
     *
     * @param list<array{type: string, text: string, line: int, endLine: int, first: bool, triple: bool}> $tokens
     * @return list<string>
     */
    private static function externals(array $tokens): array
    {
        $found = [];
        foreach (array_keys($tokens) as $i) {
            $label = self::externalAt($tokens, $i);
            if ($label !== null) {
                $found[$label] = true;
            }
        }

        return array_values(array_filter(self::EXTERNALS, static fn(string $label): bool => isset($found[$label])));
    }

    /**
     * The external construct starting at token `$i`, or `null`.
     *
     * @param list<array{type: string, text: string, line: int, endLine: int, first: bool, triple: bool}> $tokens
     */
    private static function externalAt(array $tokens, int $i): ?string
    {
        $token = $tokens[$i];
        $next = $tokens[$i + 1] ?? null;
        if ($token['text'] === '@' && $next !== null && $next['text'] === 'Library') {
            return '@Library';
        }
        if (self::isCallWord($tokens, $i, 'library') && self::opensArguments($token, $next)) {
            return 'library(';
        }

        return self::isCallWord($tokens, $i, 'load') && self::opensArguments($token, $next) ? 'load ' : null;
    }

    /**
     * Whether token `$i` is the bare call word `$word` (not a member access).
     *
     * @param list<array{type: string, text: string, line: int, endLine: int, first: bool, triple: bool}> $tokens
     */
    private static function isCallWord(array $tokens, int $i, string $word): bool
    {
        return $tokens[$i]['type'] === 'ident' && $tokens[$i]['text'] === $word && !self::isMemberAccess($tokens, $i);
    }

    /**
     * A call: `(` next to the word, or a string literal on the same line.
     *
     * @param array{type: string, text: string, line: int, endLine: int, first: bool, triple: bool} $word
     * @param array{type: string, text: string, line: int, endLine: int, first: bool, triple: bool}|null $next
     */
    private static function opensArguments(array $word, ?array $next): bool
    {
        return $next !== null && ($next['text'] === '(' && $next['type'] === 'punct'
            || $next['type'] === 'string' && $next['line'] === $word['line']);
    }

    /** @param list<array{type: string, text: string, line: int, endLine: int, first: bool, triple: bool}> $tokens */
    private static function isMemberAccess(array $tokens, int $i): bool
    {
        return $i > 0 && $tokens[$i - 1]['type'] === 'punct' && $tokens[$i - 1]['text'] === '.';
    }

    /**
     * The comma-separated arguments of the step at `$i`: inside its
     * parentheses, or (no parentheses) the rest of its statement.
     *
     * @param list<array{type: string, text: string, line: int, endLine: int, first: bool, triple: bool}> $tokens
     * @return list<list<array{type: string, text: string, line: int, endLine: int, first: bool, triple: bool}>>
     */
    private static function arguments(array $tokens, int $i): array
    {
        $next = $tokens[$i + 1] ?? null;
        if ($next === null) {
            return [];
        }
        $parenthesized = $next['type'] === 'punct' && $next['text'] === '(';
        $collected = [];
        $depth = 0;
        $start = $i + ($parenthesized ? 2 : 1);
        $limit = min(count($tokens), $start + self::MAX_ARGUMENT_TOKENS);
        for ($j = $start; $j < $limit; $j++) {
            $token = $tokens[$j];
            if (self::endsArguments($token, $tokens[$j - 1], $depth, $parenthesized)) {
                return self::splitOnCommas($collected);
            }
            $depth += $token['type'] === 'punct' ? self::depthDelta($token['text']) : 0;
            $collected[] = $token;
        }

        // Running out of tokens ends a statement; running into the cap is an argument list too long to trust.
        return $limit < count($tokens) ? [] : self::splitOnCommas($collected);
    }

    /**
     * Whether `$token` ends a step's arguments: the closing parenthesis, a
     * block or statement delimiter, or (no parentheses) a new line that does
     * not continue after a comma.
     *
     * @param array{type: string, text: string, line: int, endLine: int, first: bool, triple: bool} $token
     * @param array{type: string, text: string, line: int, endLine: int, first: bool, triple: bool} $previous
     */
    private static function endsArguments(array $token, array $previous, int $depth, bool $parenthesized): bool
    {
        if ($token['type'] === 'punct' && $depth === 0 && in_array($token['text'], [')', '}', '{', ']', ';'], true)) {
            return true;
        }

        return !$parenthesized && $token['line'] !== $previous['endLine'] && $previous['text'] !== ',';
    }

    private static function depthDelta(string $punct): int
    {
        return match ($punct) {
            '(', '[' => 1,
            ')', ']' => -1,
            default => 0,
        };
    }

    /**
     * @param list<array{type: string, text: string, line: int, endLine: int, first: bool, triple: bool}> $tokens
     * @return list<list<array{type: string, text: string, line: int, endLine: int, first: bool, triple: bool}>>
     */
    private static function splitOnCommas(array $tokens): array
    {
        $arguments = [];
        $current = [];
        $depth = 0;
        foreach ($tokens as $token) {
            $depth += $token['type'] === 'punct' ? self::depthDelta($token['text']) : 0;
            if ($depth === 0 && $token['type'] === 'punct' && $token['text'] === ',') {
                $arguments[] = $current;
                $current = [];
                continue;
            }
            $current[] = $token;
        }
        if ($current !== []) {
            $arguments[] = $current;
        }

        return $arguments;
    }

    /**
     * The string literal an argument supplies as the script: a lone string in
     * the first position, or the value of a `script:` named argument.
     *
     * @param list<array{type: string, text: string, line: int, endLine: int, first: bool, triple: bool}> $argument
     * @return array{type: string, text: string, line: int, endLine: int, first: bool, triple: bool}|null
     */
    private static function scriptString(array $argument, int $position): ?array
    {
        $named = count($argument) === 3 && $argument[0]['type'] === 'ident' && $argument[1]['text'] === ':';
        $value = $named ? ($argument[0]['text'] === 'script' ? $argument[2] : null) : ($position === 0 && count($argument) === 1 ? $argument[0] : null);

        return $value !== null && $value['type'] === 'string' ? $value : null;
    }

    /**
     * The logical commands of a string token ({@see CiCommands::logical()}: continuations
     * joined, heredoc bodies dropped), each at its own line for a triple-quoted string.
     *
     * @param array{type: string, text: string, line: int, endLine: int, first: bool, triple: bool} $string
     * @param list<string> $names
     * @return list<array{text: string, line: int}>
     */
    private static function stringCommands(array $string, CiBudget $budget, int $modes, array $names): array
    {
        $commands = [];
        // Jenkins runs `sh` with /bin/sh -xe, unless the script itself begins with a shebang (`#!/bin/bash`, as its first characters): then that interpreter
        // reads it, with the one argument of that line and no `-e` of Jenkins ({@see ShellModes::ofShebang()}, round 23)
        $bash = preg_match('~\A#![ \t]*(?:/usr/bin/env[ \t]+)?\S*bash(?![\w-])~', $string['text']) === 1;
        $modes |= ($modes & CiCommands::POSIX_SH) !== 0 ? ShellModes::ofShebang($string['text']) : 0;
        foreach (CiCommands::logical($string['text'], $budget, $bash ? $modes & ~CiCommands::POSIX_SH : $modes, $names) as $command) {
            $commands[] = ['text' => $command['text'], 'line' => $string['line'] + ($string['triple'] ? $command['first'] : 0)];
        }

        return $commands;
    }
}
