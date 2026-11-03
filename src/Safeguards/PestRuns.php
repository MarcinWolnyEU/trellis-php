<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * Which Pest runs run a test file (no upstream file; the `pest-run` recognizer that wires the Pest arch entry of
 * {@see ToolCatalog}, as `phpstan analyse` wires PHPat).
 *
 * A Pest invocation at the command position ({@see Shell::candidates()}) runs a file only when every argument is on a list
 * of options that select no tests (reporters, coverage, parallelism, `--ci`, `--bail`, `--arch`, `-d`, `-c`) and the
 * configuration it loads holds the file ({@see PhpunitSuites}). Anything else is not read as a run of the file: a path
 * argument, a test filter (`--filter`, `--testsuite`, `--group`, `--exclude-group`, `--exclude-arch`, `--dirty`, `--shard`,
 * `--todos`, …), an option off the list, a quote, a variable, a glob, `--no-configuration` or `--test-directory`, and a
 * command with a `cd` or `pushd` in it (the run would start in another directory). The run is assumed to start at the root,
 * as a PHPStan run is for PHPat: a `working-directory` or a `cd` on an earlier line is not seen.
 *
 * A composer script is credited only when nothing hands it arguments ({@see self::scriptArguments()}): `composer test --
 * --filter=x` and `@test --group=y` reach the Pest run of the script with a filter.
 */
final class PestRuns
{
    private const PEST_RE = '~' . Shell::TOOL . 'pest' . Shell::PHAR . Shell::WORD_END . '~';
    private const CD_RE = '~(?<![\w./-])(?:cd|pushd)(?![\w./-])~';
    /** A shell redirection word; its target is the rest of the word, or the next word. */
    private const REDIRECT_RE = '~^(?:\d*>>?|&>>?|\d*<)(.*)$~';
    /** A script reference with nothing after the name: `@name`, `composer [options] [run[-script] [options]] name`. */
    private const BARE_REFERENCE_RE = '~^(?:@[A-Za-z0-9:_-]+|(?:[\w./-]*/)?composer(?:\.phar)?(?:\s+(?:(?:-d|--working-dir)\s+\S+|-\S+))*'
        . '\s+(?:(?:run-script|run)(?:\s+(?:--timeout\s+\S+|-\S+))*\s+)?[A-Za-z0-9:_][A-Za-z0-9:_-]*)\s*$~';
    /** `@name` with arguments, at the start of a composer command (the special `@php`, `@composer`, `@putenv` aside). */
    private const AT_ARGUMENTS_RE = '~^\s*@(?!(?:php|composer|putenv)(?![\w:-]))[A-Za-z0-9:_-]+\s+\S~i';

    /**
     * Options that take no value and select no tests (PHPUnit 12 and Pest 4; `--arch` selects only the arch tests). Of the
     * `--stop-on-` options only the two that stop on a result that fails the run: `--stop-on-defect` also stops on a risky
     * test, and a run that stops there passes without the tests after it. Not `--enforce-time-limit` either: a test it aborts
     * is risky, and the run passes ({@see PhpunitSuites} holds nothing for the same `<phpunit>` attributes).
     */
    private const FLAGS_RE = '~^(?:
        --ci | --compact | --parallel | -p | --coverage | --coverage-text | --profile | --bail | --arch | --colors
        | --no-coverage | --no-progress | --no-output | --no-results | --testdox | --testdox-summary | --teamcity | --debug
        | --stderr | --cache-result | --do-not-cache-result | --random-order | --reverse-order | --path-coverage
        | --strict-coverage | --disable-coverage-ignore | --only-covered | --stop-on-failure | --stop-on-error
        | --fail-on-(?:warning|risky|deprecation|notice|incomplete|skipped|empty-test-suite|all-issues)
        | --fail-on-phpunit-(?:deprecation|notice|warning)
        | --display-(?:all-issues|incomplete|skipped|deprecations|phpunit-deprecations|phpunit-notices|errors|notices|warnings)
        | --disallow-test-output | --process-isolation | --globals-backup | --static-backup
        | --strict-global-state
    )$~x';
    /** Options with a value, as `--name=value` or `--name value`. */
    private const VALUED = '--log-junit|--log-teamcity|--log-events-text|--log-events-verbose-text|--coverage-clover'
        . '|--coverage-cobertura|--coverage-crap4j|--coverage-html|--coverage-php|--coverage-xml|--coverage-openclover'
        . '|--testdox-html|--testdox-text|--cache-directory|--order-by|--random-order-seed|--columns|--default-time-limit|-d';
    /** Options whose value is read only after `=` (Pest's own, and PHPUnit's optional values). */
    private const EQUALS_ONLY = '--min|--exactly|--processes|--colors|--coverage-text';
    /** An option with its value glued: `--name=value` of the two lists above, or `-dname=value`. */
    private const GLUED_RE = '~^(?:-d[^=\s].*|(?:' . self::VALUED . '|' . self::EQUALS_ONLY . ')=.+)$~';
    /** `-c` or `--configuration`, with the value glued (`-cx`, `--configuration=x`) or not (group 1 empty). */
    private const CONFIG_RE = '~^(?:-c|--configuration=?)(.*)$~';

    /** Whether some invocation in `$command` is a Pest run that runs the test file `$file`. */
    public static function runs(SafeguardContext $ctx, string $command, string $file): bool
    {
        if (preg_match(self::CD_RE, $command) !== 0) {
            return false;
        }
        foreach (Shell::candidates($command) as $candidate) {
            if (preg_match(self::PEST_RE, $candidate, $tool) !== 1) {
                continue;
            }
            $named = self::configurationOf(substr($candidate, strlen($tool[0])));
            if ($named !== false && PhpunitSuites::runs($ctx, $named, $file)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Where a gating CI command or a composer script hands arguments to a composer script, as a clause for a note, or `null`
     * when none does.
     */
    public static function scriptArguments(SafeguardContext $ctx): ?string
    {
        foreach ($ctx->workflows as $workflow) {
            foreach ($workflow['commands'] as $command) {
                if (self::passesArguments($command['text'])) {
                    return "{$workflow['path']} line {$command['line']}";
                }
            }
        }
        foreach ($ctx->scripts() as $script) {
            foreach ($script['commands'] as $command) {
                if (self::passesArguments($command)) {
                    return "script '{$script['name']}'";
                }
            }
        }

        return null;
    }

    private static function passesArguments(string $command): bool
    {
        if (preg_match(self::AT_ARGUMENTS_RE, $command) !== 0) {
            return true;
        }
        foreach (Shell::candidates($command) as $candidate) {
            if (Shell::extractRunReferences($candidate) !== [] && preg_match(self::BARE_REFERENCE_RE, $candidate) !== 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The configuration the arguments of a Pest invocation name (`null`: none), or `false` when an argument may select
     * tests or is not read.
     */
    private static function configurationOf(string $arguments): string|false|null
    {
        $words = preg_split('~\s+~', trim($arguments), -1, PREG_SPLIT_NO_EMPTY);
        if ($words === false) {
            return false;
        }
        $named = null;
        for ($at = 0, $count = count($words); $at < $count; $at++) {
            $next = isset($words[$at + 1]) ? self::plain($words[$at + 1]) : null;
            $word = preg_match(self::REDIRECT_RE, $words[$at]) === 1 ? $words[$at] : self::plain($words[$at]);
            $read = $word === null ? null : self::option($word, $next);
            if ($read === null) {
                return false;
            }
            $named = $read['config'] ?? $named;
            $at += $read['takes'];
        }

        return $named;
    }

    /**
     * One argument: how many of the following words it takes as its value (`takes`) and the configuration it names
     * (`config`), or `null` when it may select tests or is not read.
     *
     * @return array{takes: int, config?: string}|null
     */
    private static function option(string $word, ?string $next): ?array
    {
        if (preg_match(self::REDIRECT_RE, $word, $redirect) === 1) {
            return self::redirection($redirect[1], $next);
        }
        if (preg_match(self::CONFIG_RE, $word, $config) === 1) {
            return self::configOption($config[1], $next);
        }
        if (preg_match('~^(?:' . self::VALUED . ')$~', $word) === 1) {
            return $next === null ? null : ['takes' => 1];
        }

        return preg_match(self::FLAGS_RE, $word) === 1 || preg_match(self::GLUED_RE, $word) === 1 ? ['takes' => 0] : null;
    }

    /**
     * A redirection whose target is `$target` (`&1`, a file) or, when that is empty, the next word.
     *
     * @return array{takes: int}|null
     */
    private static function redirection(string $target, ?string $next): ?array
    {
        if ($target === '') {
            return $next === null ? null : ['takes' => 1];
        }

        return preg_match('~^&(?:\d+|-)$~', $target) === 1 || self::plain($target) !== null ? ['takes' => 0] : null;
    }

    /**
     * `-c` / `--configuration` with its value glued (`$value`) or in the next word.
     *
     * @return array{takes: int, config?: string}|null
     */
    private static function configOption(string $value, ?string $next): ?array
    {
        if ($value !== '') {
            return str_starts_with($value, '-') ? null : ['takes' => 0, 'config' => $value];
        }

        return $next === null || str_starts_with($next, '-') ? null : ['takes' => 1, 'config' => $next];
    }

    /** A word without the quotes around it, or `null` when it holds what the shell would expand or split. */
    private static function plain(string $word): ?string
    {
        if (preg_match('~^"([^"$`\\\\]*)"$|^\'([^\']*)\'$~', $word, $quoted) === 1) {
            $word = $quoted[1] . ($quoted[2] ?? '');
        } elseif (preg_match('#["\'$`\\\\*?\[\]{}()~;|&]#', $word) === 1) {
            return null;
        }

        return $word === '' ? null : $word;
    }
}
