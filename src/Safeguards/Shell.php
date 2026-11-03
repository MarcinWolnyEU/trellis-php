<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

use Closure;

/**
 * Port of src/safeguards/shell.ts (SPEC §5.5, trellis-a97d): recognizable
 * command references.
 *
 * Safeguard inspection never executes shell and never claims arbitrary shell
 * behavior is proven. These helpers recognize a **small documented set** of
 * command shapes inside composer script commands, workflow `run:` values, and
 * hook commands:
 *
 * - **script references** — `@name` (a composer command that starts with
 *   `@`, except the special `@php` / `@composer` / `@putenv`),
 *   `composer <name>`, `composer run <name>`, `composer run-script <name>`
 *   (also `@composer …` and `composer.phar …`); `composer <builtin>`
 *   (`install`, `exec`, `validate`, …) never names a script;
 * - **check commands** — lint (`php-cs-fixer fix|check`, `phpcs`, `phpcbf`,
 *   `pint`, `ecs`, `mago lint|format|fmt|fix`, `parallel-lint`, `phpmd`,
 *   `phpmnd`, `jsonlint`, `editorconfig-checker`, `phpcheckstyle`, `php -l`),
 *   static analysis — the typecheck peer (`phpstan analyse`, `mago analyze`,
 *   `psalm`, `phan`, `exakat project|analyze`, `artisan code:analyse`), and
 *   test (`pest`, `phpunit`, `paratest`, `codecept run`, `behat`, `kahlan`,
 *   `tester`, `phpspec run`, `infection`, `artisan test`, `run-tests.php`).
 *   Options may precede the php-cs-fixer and mago subcommands in the forms
 *   each CLI parses there (`php-cs-fixer -v fix`, `mago --workspace src lint`).
 *   A tool counts only at the **command position** ({@see ShellSegments}): a
 *   command, a pipeline stage or a `&&` / `||` / `;` segment, after leading
 *   assignments and wrappers (`sudo`, `env`, `time`, `php`, `docker exec`,
 *   `composer exec`, `sh -c`, …). It may sit behind a `bin/` or `tools/`
 *   directory (`vendor/bin/phpunit`, `tools/psalm`), carry a `.phar` or
 *   `.bat` suffix, or be named with `\` or a `$VAR/` prefix. Arguments
 *   never count: `echo phpunit`, `git commit -m rector`, `chmod +x
 *   phpunit.phar`, package names (`phpunit/phpunit`) and config files
 *   (`phpunit.xml`); a `--version`/`--help` probe and `phpunit || true` are
 *   not gating either;
 * - **repo-local path references** — tokens shaped like `./x/y`, `x/y/z.php`,
 *   or `scripts/budgets.json` (a slash is mandatory, URLs and `@`-tokens are
 *   excluded), used to verify hook/check targets exist on disk. Paths inside
 *   dependency-installed directories (`vendor/`, `node_modules/`, composer
 *   `bin-dir`) and composer package arguments (`composer require a/b`) are
 *   never local references.
 *
 * Anything the scanner does not read — command substitutions, `eval`, shell
 * arrays, inline programs — is left unrecognized on purpose: unrecognized
 * constructs stay unverified. (A pipeline stage is a command position;
 * `a | b || true` is masked as a whole and-or list.)
 */
final class Shell
{
    /** Whether the recognizers look at masked invocations ({@see self::underMask()}). */
    private static bool $masked = false;

    public const LINT = 'lint';
    public const TYPECHECK = 'typecheck';
    public const TEST = 'test';

    /** Directories populated by dependency installs when the manifest does not say otherwise. */
    public const DEFAULT_INSTALLED_DIRS = ['vendor', 'node_modules'];

    /** Composer's special `@` commands — never script references. */
    public const COMPOSER_AT_COMMANDS = ['php', 'composer', 'putenv'];

    /** Composer built-in commands and aliases: `composer <builtin>` never names a script. */
    public const COMPOSER_COMMANDS = [
        'about', 'archive', 'audit', 'browse', 'bump', 'cc', 'check-platform-reqs', 'clear-cache',
        'clearcache', 'config', 'create-project', 'depends', 'diagnose', 'dump-autoload', 'dumpautoload',
        'bin', 'exec', 'fund', 'global', 'help', 'home', 'i', 'info', 'init', 'install', 'licenses', 'list',
        'outdated', 'prohibits', 'r', 'reinstall', 'remove', 'require', 'rm', 'run', 'run-script', 'search',
        'self-update', 'selfupdate', 'show', 'status', 'suggests', 'u', 'uninstall', 'update', 'upgrade',
        'validate', 'why', 'why-not',
    ];

    /** `@lint` at the start of a composer command → `lint`. */
    private const AT_REFERENCE_RE = '~^\s*@([A-Za-z0-9:_-]+)(?=\s|$)~D';

    /** `composer lint` / `composer run lint` / `composer run-script lint` → `lint` (group 2). */
    private const COMPOSER_REFERENCE_RE = '~^(?:[\w./-]*/)?composer(?:\.phar)?(?:\s+(?:(?:-d|--working-dir)\s+\S+|-\S+))*'
        . '\s+(?:(run-script|run)(?:\s+(?:--timeout\s+\S+|-\S+))*\s+)?([A-Za-z0-9:_][A-Za-z0-9:_-]*)~';

    /**
     * A tool matches at the start of a candidate invocation ({@see ShellSegments}): its command
     * position, after wrappers and assignments are stripped.
     */
    public const WORD_START = '^';
    /** …and ends at the end of the candidate, before whitespace, a separator, or a quote. */
    public const WORD_END = '(?![^\s;&|()"\'`])';
    /** An installed-binary directory prefix: `vendor/bin/`, `./bin/`, `tools/`, `/usr/local/bin/`. */
    public const BIN_DIR = '(?:(?:[\w.-]*/)*?(?:bin|tools)/)';
    /** Any directory path below a `vendor/` directory: `vendor/friendsofphp/php-cs-fixer/php-cs-fixer`. */
    public const VENDOR_DIR = '(?:(?:[\w.-]*/)*vendor/(?:[\w.-]+/)*)';
    public const TOOL = self::WORD_START . '(?:' . self::BIN_DIR . '|' . self::VENDOR_DIR . '|\./)?';
    public const PHAR = '(?:\.phar)?';

    /** One option token: `-v`, `--no-interaction`, `--config=x`; it never spans a separator. */
    public const OPTION = '-[^\s;&|()`]+';
    /**
     * Options before a Symfony Console command name (php-cs-fixer). The
     * command is the first token that is not an option, and the global
     * options take no value, so only option tokens may precede it
     * (`-v fix`, `--config=x fix`); in `--config x fix`, `x` is the command.
     */
    public const CONSOLE_OPTIONS = '(?:\s+' . self::OPTION . ')*';
    /**
     * Mago's global options before its subcommand: option tokens, or one of
     * its value-taking options followed by a separate value (`--workspace src`).
     */
    public const MAGO_OPTIONS = '(?:\s+(?:--(?:workspace|config|php-version|threads|colors)\s+[^\s;&|()`-][^\s;&|()`]*'
        . '|' . self::OPTION . '))*';
    /** `mago` and its global options, up to the subcommand. */
    public const MAGO = self::TOOL . 'mago' . self::PHAR . self::MAGO_OPTIONS . '\s+';

    /** `artisan`, as `php artisan` (the interpreter is stripped), `./artisan` or `vendor/x/artisan`. */
    public const ARTISAN = self::WORD_START . '(?:[\w.-]*/)*artisan';

    /**
     * Infection checks through `run` (its default command). Its other commands are not checks, whatever
     * options, redirects or variables follow the tool.
     */
    private const INFECTION = self::TOOL . 'infection' . self::PHAR . self::WORD_END
        . '(?!.*(?<=\s)(?:configure|describe|make:mutator|config:list-sources|dump-ast|git-\S+|initial-test-run|mock-teamcity)(?!\S))';
    /** Behat runs suites unless it is asked to scaffold (`--init`) or list definitions. */
    private const BEHAT = self::TOOL . 'behat' . self::PHAR . self::WORD_END
        . '(?!.*\s(?:--(?:init|definitions|story-syntax)(?![\w-])|-d[li]\b))';
    /** The interpreter running PHP's own test runner (`php run-tests.php`; the candidate is the script after `php`). */
    private const RUN_TESTS = '^(?:[\w.-]*/)*run-tests\.php' . self::WORD_END;

    private const TEST_RE = '~' . self::TOOL . '(?:pest|phpunit|simple-phpunit|paratest|kahlan)' . self::PHAR . self::WORD_END
        . '|' . self::TOOL . 'codecept' . self::PHAR . '\s+run' . self::WORD_END
        . '|' . self::BEHAT
        . '|' . self::TOOL . 'tester' . self::PHAR . self::WORD_END
        . '|' . self::TOOL . 'phpspec' . self::PHAR . self::CONSOLE_OPTIONS . '\s+run' . self::WORD_END
        . '|' . self::INFECTION
        . '|' . self::ARTISAN . '\s+test' . self::WORD_END
        . '|' . self::RUN_TESTS . '~';

    private const LINT_RE = '~' . self::TOOL
        . '(?:phpcs|phpcbf|pint|parallel-lint|phpmnd|jsonlint|editorconfig-checker|phpcheckstyle)'
        . self::PHAR . self::WORD_END
        . '|' . self::TOOL . 'phpmd' . self::PHAR . '\s+(?!(?:init|migrate)' . self::WORD_END . ')[^\s;&|()`]'
        . '|' . self::TOOL . 'php-cs-fixer' . self::PHAR . self::CONSOLE_OPTIONS . '\s+(?:fix|check)' . self::WORD_END
        . '|' . self::MAGO . '(?:lint|format|fmt|fix)' . self::WORD_END
        . '|' . self::WORD_START . self::BIN_DIR . 'ecs?' . self::PHAR . self::WORD_END
        . '|' . self::WORD_START . 'ecs' . self::PHAR . '(?=\s+-|\s+(?:\d*[<>]|&>)|\s+check' . self::WORD_END . '|\s*$)'
        . '|^php(?:\s+(?:-d\s+\S+|-d\S+|-[nq]|-c\s+\S+))*\s+(?:-l|--syntax-check)' . self::WORD_END . '~';

    private const TYPECHECK_RE = '~' . self::TOOL . '(?:psalm|phan)' . self::PHAR . self::WORD_END
        . '|' . self::MAGO . 'analy[sz]e' . self::WORD_END
        . '|' . self::TOOL . 'exakat' . self::PHAR . self::CONSOLE_OPTIONS . '\s+(?:project|analy[sz]e)' . self::WORD_END
        . '|' . self::ARTISAN . '\s+code:analy[sz]e' . self::WORD_END . '~';
    /**
     * `analyse` is PHPStan's default command (`setDefaultCommand('analyse')` in its `bin/phpstan`), so a bare
     * `phpstan` and `phpstan --configuration=x` run it; its other commands do not.
     */
    private const PHPSTAN_RE = '~' . self::TOOL . 'phpstan' . self::PHAR . self::WORD_END
        . '(?!.*(?<=\s)(?:worker|fixer:worker|clear-result-cache|dump-parameters|diagnose|dump-deps|process-worker|list|help|completion)(?!\S))~';
    private const PEST_RE = '~' . self::TOOL . 'pest' . self::PHAR . self::WORD_END . '~';
    private const COVERAGE_FLAG_RE = '~(?<!\S)--coverage(?![\w-])~';
    private const MIN_FLAG_RE = '~(?<!\S)--min(?:=|\s+)\d~';
    private const INFECTION_RE = '~' . self::INFECTION . '~';
    private const MSI_FLAG_RE = '~(?<!\S)--min-(?:covered-)?msi(?:=|\s+)\d~';
    private const PHPCPD_RE = '~' . self::TOOL . 'phpcpd' . self::PHAR . self::WORD_END . '~';
    private const JSCPD_RE = '~^(?:[\w.-]*/)*jscpd' . self::WORD_END . '~';
    private const ARTISAN_TEST_RE = '~' . self::ARTISAN . '\s+test' . self::WORD_END . '~';
    /**
     * Flags and arguments that make a tool run in a setup or listing mode instead of checking (checked per
     * candidate by first word; `--config-set` in a `.travis.yml` is not a lint).
     */
    private const SETUP_MODES = [
        'phpcs' => '--config-set|--config-delete|--config-show|-i|-e|--explain|--generate|--generator|-h|--help|--version',
        'phpcbf' => '--config-set|--config-delete|--config-show|-i|-e|--explain|--generate|--generator|-h|--help|--version',
        'behat' => '--dry-run|--init|--definitions|--story-syntax|--help|-h|--version|-V',
        'phpunit' => '--generate-configuration|--migrate-configuration|--list-suites|--list-tests|--list-tests-xml|--list-groups|--check-version|--atleast-version',
        'paratest' => '--generate-configuration|--migrate-configuration|--list-suites|--list-tests|--list-tests-xml|--list-groups|--check-version|--atleast-version',
        'simple-phpunit' => 'install|--generate-configuration|--migrate-configuration|--list-suites|--list-tests|--list-tests-xml|--list-groups|--check-version|--atleast-version',
        'phpstan' => '--generate-baseline|-b',
        'psalm' => '--init|--set-baseline|--update-baseline|--alter|--clear-cache|--clear-global-cache',
        'pest' => '--init|--list-tests',
    ];
    /** The opaque task runners: what their targets run is unverified. */
    private const TASK_RUNNER_RE = '~' . self::TOOL . '(phing|robo|make|castor)' . self::PHAR . self::WORD_END . '~';

    /** A PHP file run by the interpreter (`php scripts/check.php`, `@php bin/x.php`): an opaque runner. */
    private const PHP_RUNNER_RE = '~\bphp\s+\S+\.php\b~';

    /** Tokens that cannot be repo-local files: URLs, flags, assignments, env refs, `@` tokens. */
    private const NON_PATH_TOKEN = '~^(?:https?://|[-$@]|\w+=)~';
    /**
     * A repo-local path token always contains a slash (`./x`, `a/b.php`,
     * `scripts/hooks/pre-commit`). Absolute paths (`/usr/bin/bash`) point
     * outside the repo and are deliberately excluded — they stay unverified.
     */
    private const PATH_TOKEN = '~^\.?[\w.+-]+(?:/[\w.+-]+)+/?$~D';

    /**
     * Every script name referenced via a documented reference form, in order.
     *
     * @return list<string>
     */
    public static function extractRunReferences(string $command): array
    {
        $names = [];
        $candidates = self::candidates($command);
        // `@name` names a script only at the very start of a composer command (composer's own rule).
        $at = !self::$masked && preg_match(self::AT_REFERENCE_RE, $command, $start) === 1 && str_starts_with($candidates[0] ?? '', '@' . $start[1]);
        foreach ($candidates as $k => $candidate) {
            $name = self::referenceIn($candidate, $at && $k === 0);
            if ($name !== null) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /** The script name a candidate references (`@name` only when `$allowAt`, `composer [run[-script]] name`), or `null`. */
    private static function referenceIn(string $candidate, bool $allowAt): ?string
    {
        if ($allowAt && preg_match(self::AT_REFERENCE_RE, $candidate, $at) === 1) {
            return in_array(strtolower($at[1]), self::COMPOSER_AT_COMMANDS, true) ? null : $at[1];
        }
        if (preg_match(self::COMPOSER_REFERENCE_RE, $candidate, $match) === 1 && self::isScriptReference($match)) {
            return $match[2];
        }

        return null;
    }

    /**
     * Recognize a lint/typecheck/test invocation inside `$command`, or `null`
     * when the command matches none of the documented shapes. Test wins over
     * lint, lint over typecheck (upstream precedence): this is the first of
     * {@see self::recognizeChecks()}. `phpstan` counts with `analyse`, its default
     * command (a bare `phpstan` runs it; `clear-result-cache` and the like do not). A tool counts only at
     * the command position ({@see ShellSegments}); a script reference
     * (`composer test`, `@phpstan`) is not a check command.
     */
    public static function recognizeCheck(string $command): ?string
    {
        return self::recognizeChecks($command)[0] ?? null;
    }

    /**
     * Every check kind `$command` runs, in precedence order (test, lint,
     * typecheck). A body such as `phpstan analyse && phpmd src text x` is both
     * a typecheck and a lint, so it counts for both kinds.
     *
     * @return list<string>
     */
    public static function recognizeChecks(string $command): array
    {
        $found = [];
        foreach (self::toolCandidates($command) as $candidate) {
            foreach (self::kindsOf($candidate) as $kind) {
                $found[$kind] = true;
            }
        }

        return array_values(array_filter([self::TEST, self::LINT, self::TYPECHECK], static fn(string $k): bool => isset($found[$k])));
    }

    /**
     * Why `$command` is not read, as a clause for a note, or `null`: it is over the caps of {@see ShellWords}, or
     * it has more invocations than are kept or took more work than one command may (such a command has no candidates,
     * so the caller must say so instead of letting a check vanish silently).
     */
    public static function unreadable(string $command): ?string
    {
        if (ShellWords::exceedsCaps($command)) {
            return 'is over ' . ShellWords::MAX_COMMAND_BYTES . ' bytes or ' . ShellWords::MAX_COMMAND_WORDS . ' words';
        }

        return ShellSegments::overflows($command) ? 'has too many invocations or is too complex' : null;
    }

    /**
     * The candidate invocations of `$command` that the recognizers read: the gating ones, or the masked ones
     * under {@see self::underMask()}.
     *
     * @return list<string>
     */
    public static function candidates(string $command): array
    {
        return self::$masked ? ShellSegments::maskedCandidates($command) : ShellSegments::candidates($command);
    }

    /**
     * Runs `$read` with every recognizer looking at the **masked** invocations of a command instead of the gating
     * ones: `phpunit || true` is not a gating invocation, but it does run. `Shell::underMask(fn () =>
     * Shell::recognizeChecks($command))` is its kinds. The view is restored afterwards.
     *
     * @template T
     * @param Closure(): T $read
     * @return T
     */
    public static function underMask(Closure $read): mixed
    {
        $before = self::$masked;
        self::$masked = true;
        try {
            return $read();
        } finally {
            self::$masked = $before;
        }
    }

    /**
     * The check kinds `$command` runs only behind a masking `|| true`, in the order of {@see self::recognizeChecks()}.
     *
     * @return list<string>
     */
    public static function recognizeMaskedChecks(string $command): array
    {
        return self::underMask(static fn(): array => self::recognizeChecks($command));
    }

    /**
     * True when some candidate invocation of `$command` ({@see ShellSegments}) matches `$regex`
     * (a pattern anchored at the candidate start, such as the catalog's).
     */
    public static function anyCandidateMatches(string $regex, string $command): bool
    {
        foreach (self::toolCandidates($command) as $candidate) {
            if (preg_match($regex, $candidate) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The candidates of `$command` whose first word is a word some recognizer knows. This is a cheap gate: most
     * commands (`echo`, `git`, …) never reach the pattern matching, which keeps recognition near linear.
     *
     * @return list<string>
     */
    public static function toolCandidates(string $command): array
    {
        return array_values(array_filter(
            self::candidates($command),
            static fn(string $candidate): bool => ShellWords::startsWithTool($candidate) && !self::isSetupMode($candidate),
        ));
    }

    /** True when the candidate runs its tool in a setup or listing mode (`phpcs --config-set …`). */
    private static function isSetupMode(string $candidate): bool
    {
        $modes = self::SETUP_MODES[ShellWords::firstWord($candidate)] ?? null;

        return $modes !== null && preg_match('~(?<!\S)(?:' . $modes . ')(?![^\s=])~', $candidate) === 1;
    }

    /** @return list<string> */
    private static function kindsOf(string $candidate): array
    {
        $kinds = [];
        if (preg_match(self::TEST_RE, $candidate) === 1) {
            $kinds[] = self::TEST;
        }
        if (preg_match(self::LINT_RE, $candidate) === 1) {
            $kinds[] = self::LINT;
        }
        if (preg_match(self::TYPECHECK_RE, $candidate) === 1 || self::isPhpstanCheck($candidate)) {
            $kinds[] = self::TYPECHECK;
        }

        return $kinds;
    }

    /** `phpstan analyse`, or `phpstan` with options only (its default command). */
    private static function isPhpstanCheck(string $candidate): bool
    {
        return preg_match(self::PHPSTAN_RE, $candidate) === 1;
    }

    /**
     * True when `$command` runs PHPStan's `analyse` command, explicitly or as its default. With `$config`, only a run that
     * uses that configuration counts: one with no `-c` / `--configuration` (PHPStan finds its default file) or one that names
     * `$config`; a run with another configuration is not shown to load what `$config` loads. With `$loads`, that decides instead: it
     * is given the configuration the run names (`null`: none) and says whether the run loads `$config` ({@see PhpstanIncludes::loads()}).
     *
     * @param Closure(string|null): bool|null $loads
     */
    public static function invokesPhpstanAnalyse(string $command, ?string $config = null, ?Closure $loads = null): bool
    {
        foreach (self::toolCandidates($command) as $candidate) {
            if (self::isPhpstanCheck($candidate) && ($config === null || self::phpstanConfigMatches($candidate, $config, $loads))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a PHPStan invocation uses the configuration file `$config`: it names no configuration, or names this one (or, with
     * `$loads`, a configuration that loads it).
     *
     * @param Closure(string|null): bool|null $loads
     */
    private static function phpstanConfigMatches(string $candidate, string $config, ?Closure $loads = null): bool
    {
        if (preg_match('~(?<!\S)(?:-c|--configuration)(?:=|\s*)(?:"([^"]*)"|\'([^\']*)\'|(\S+))~', $candidate, $m) !== 1) {
            return $loads === null || $loads(null);
        }
        // a path inside the repository, `./` segments and `..` resolved (`.phpstan.neon` is another file than `phpstan.neon`, `../phpstan.neon` is outside)
        $named = PhpstanIncludes::resolve('phpstan.neon', $m[1] !== '' ? $m[1] : ($m[2] ?? '') . ($m[3] ?? ''));
        if ($named === null) {
            return false;
        }

        return $loads !== null ? $loads($named) : $named === (PhpstanIncludes::resolve('phpstan.neon', $config) ?? $config);
    }

    /** True when `$command` invokes phpcpd (the copy/paste detector). */
    public static function invokesPhpcpd(string $command): bool
    {
        return self::anyCandidateMatches(self::PHPCPD_RE, $command);
    }

    /** True when `$command` invokes jscpd (also as `npx jscpd`). */
    public static function invokesJscpd(string $command): bool
    {
        return self::anyCandidateMatches(self::JSCPD_RE, $command);
    }

    /**
     * The opaque task runners (`phing`, `robo`) `$command` invokes, in order of
     * appearance. What their targets run is not in any file trellis reads.
     *
     * @return list<string>
     */
    public static function taskRunners(string $command): array
    {
        $runners = [];
        foreach (self::toolCandidates($command) as $candidate) {
            if (preg_match(self::TASK_RUNNER_RE, $candidate, $match) === 1) {
                $runners[] = $match[1];
            }
        }

        return array_values(array_unique($runners));
    }
    /**
     * True when `$command` invokes a check with an inline coverage minimum:
     * `pest --coverage --min=N` or `infection --min-msi=N` /
     * `--min-covered-msi=N`. The minimum is declarative (a literal number on
     * the enforcing command itself); nothing is executed.
     */
    public static function hasCoverageMinimum(string $command): bool
    {
        foreach (self::toolCandidates($command) as $candidate) {
            $pest = preg_match(self::PEST_RE, $candidate) === 1
                && preg_match(self::COVERAGE_FLAG_RE, $candidate) === 1
                && preg_match(self::MIN_FLAG_RE, $candidate) === 1;
            $infection = preg_match(self::INFECTION_RE, $candidate) === 1 && preg_match(self::MSI_FLAG_RE, $candidate) === 1;
            $artisan = preg_match(self::ARTISAN_TEST_RE, $candidate) === 1
                && preg_match(self::COVERAGE_FLAG_RE, $candidate) === 1
                && preg_match(self::MIN_FLAG_RE, $candidate) === 1;
            if ($pest || $infection || $artisan) {
                return true;
            }
        }

        return false;
    }

    /** True when `$command` invokes Infection (which reads its config by convention). */
    public static function invokesInfection(string $command): bool
    {
        return self::anyCandidateMatches(self::INFECTION_RE, $command);
    }
    /**
     * True when a composer command hands control to opaque executable code:
     * a PHP file run by the interpreter, or a composer PHP callback
     * (`Vendor\\Class::method` — composer's own rule: no space, contains
     * `::`). Wiring stops at such runners; their behavior is unverified.
     */
    public static function isExecutableRunner(string $command): bool
    {
        $trimmed = trim($command);
        if ($trimmed !== '' && !str_contains($trimmed, ' ') && str_contains($trimmed, '::')) {
            return true;
        }

        return preg_match(self::PHP_RUNNER_RE, $command) === 1 || self::taskRunners($command) !== [];
    }

    /**
     * Repo-local path references inside a command, normalized to repo-relative
     * POSIX form (leading `./` stripped, trailing `/` stripped), deduped in
     * order. Only the documented token shape is recognized; anything wrapped
     * in shell syntax (quotes are stripped; substitutions, globs, and command
     * separators are not paths) is skipped. Paths at or below an
     * `$installedDirs` entry are dependency-installed, never committed
     * configuration, and the arguments of a `composer …` command are package
     * names (`phpstan/phpstan`), not paths — both are skipped.
     *
     * @param list<string> $installedDirs
     * @return list<string>
     */
    public static function extractLocalPaths(string $command, array $installedDirs = self::DEFAULT_INSTALLED_DIRS): array
    {
        $paths = [];
        $seen = [];
        $composerArgs = false;
        foreach (preg_split('~\s+~', $command) ?: [] as $raw) {
            if (in_array($raw, ['&&', '||', ';', '|'], true)) {
                $composerArgs = false;
                continue;
            }
            $token = (string) preg_replace(['~^["\']+~', '~["\',;]+$~'], '', $raw);
            $endsCommand = str_ends_with($raw, ';');
            if (self::isComposerWord($token)) {
                $composerArgs = !$endsCommand;
                continue;
            }
            $rel = $composerArgs ? null : self::localPath($token, $installedDirs);
            $composerArgs = $composerArgs && !$endsCommand;
            if ($rel !== null && !isset($seen[$rel])) {
                $seen[$rel] = true;
                $paths[] = $rel;
            }
        }

        return $paths;
    }

    private static function isComposerWord(string $token): bool
    {
        return in_array(ltrim($token, '@'), ['composer', 'composer.phar'], true)
            || str_ends_with($token, '/composer') || str_ends_with($token, '/composer.phar');
    }

    /**
     * The repo-relative path a command word names, or `null` when it is not a local path.
     *
     * @param list<string> $installedDirs
     */
    private static function localPath(string $token, array $installedDirs): ?string
    {
        if ($token === '' || preg_match(self::NON_PATH_TOKEN, $token) === 1 || preg_match(self::PATH_TOKEN, $token) !== 1) {
            return null;
        }
        if (str_contains($token, '://') || str_contains($token, '..')) {
            return null;
        }
        $rel = (string) preg_replace(['~^\./~', '~/$~'], '', $token);

        return $rel !== '' && !self::isInstalled($rel, $installedDirs) ? $rel : null;
    }

    /** @param list<string> $installedDirs */
    private static function isInstalled(string $rel, array $installedDirs): bool
    {
        foreach ($installedDirs as $dir) {
            if ($rel === $dir || str_starts_with($rel, $dir . '/')) {
                return true;
            }
        }

        return false;
    }

    /** @param array<int, string> $match a COMPOSER_REFERENCE_RE match */
    private static function isScriptReference(array $match): bool
    {
        return ($match[1] ?? '') !== '' || !in_array($match[2], self::COMPOSER_COMMANDS, true);
    }
}
