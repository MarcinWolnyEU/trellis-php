<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * Reduces a shell command to the strings that could be a tool invocation (no
 * upstream file; SPEC §5.5 "command position").
 *
 * Upstream matches a tool word anywhere in a command. Here a tool counts only
 * at the **command position**: {@see ShellLexer} splits the command into
 * segments (outside quotes; comments, command substitutions, case arms and
 * function headers are not commands), and per segment leading assignments,
 * shell keywords and prefix wrappers (`sudo`, `env`, `time`, `nice`, `nohup`,
 * `exec`, `command`, `call`, `timeout`, `xargs`, `npx`, `travis_wait`,
 * `travis_retry`, `xvfb-run`, `gosu`, `su-exec`, `parallel`) are stripped by
 * moving a token index (never by lexing the rest again), with a cap. Each
 * segment then yields **candidates** that the tool patterns match anchored at
 * their start: the segment itself with its first word normalized (`\` to `/`,
 * script extensions, `$VAR/`, `%VAR%/`, `~/` prefixes stripped, `@php` as
 * `php`); the script behind `php`, `phpdbg`, `hhvm`, a bare variable that
 * names a PHP binary and `python`; the wrapped command behind `composer exec`,
 * `find … -exec … {} +` (with `\;` it is masked: `find` ignores the status of the command), `sh|bash|su -c "…"`, `cmd /c`, `powershell -Command`,
 * `docker|podman [container|compose] run|exec` (not detached: with `-d` it returns at once and is masked), `docker-compose run|exec`,
 * `ddev|fin|symfony|lando|sail`, `wp-env run`, and the JS/Python/Ruby package
 * runners. Any other first word yields only itself, which no tool pattern
 * matches. A candidate holding `--version`, `--help`, `-V` or `-h` is dropped.
 *
 * One pass per command ({@see self::analyse()}) yields both the **gating**
 * candidates and the **masked** ones — a segment, or a whole and-or list or
 * group, followed by `|| true`, `|| :`, `|| exit 0` or `|| echo …` runs but is
 * not gating ({@see ShellMasks}) — and is memoized ({@see ShellMemo}). A
 * command over the caps of {@see ShellWords::exceedsCaps()} yields nothing. Nothing
 * is executed or expanded.
 */
final class ShellSegments
{
    private const MAX_DEPTH = 4;
    private const MAX_SHELL_DEPTH = 3; // `sh -c "…"` bodies are lexed again, three deep
    private const MAX_PREFIXES = 8;
    private const MAX_CANDIDATES = 256;
    /** Segments one command may have expanded (wrappers inside wrappers); the rest is not read. */
    private const MAX_WORK = 400;
    private const MAX_EXECS = 8; // `-exec` occurrences of one `find` that are followed
    /** The most invocations a command may have after the tool-word filter; more, and it is "too complex" (real commands have at most 5). */
    public const MAX_RETAINED = 64;
    private const SHELLS = ['sh', 'bash', 'zsh', 'dash', 'su'];
    private const POWERSHELLS = ['powershell', 'pwsh'];
    /** JavaScript, Python and Ruby package runners and the subcommands that run a binary (`yarn <bin>` runs one too). */
    private const RUNNERS = ['pnpm' => ['exec', 'dlx'], 'yarn' => ['dlx', 'exec', 'run'], 'npm' => ['exec'], 'pipx' => ['run'], 'bundle' => ['exec'], 'uv' => ['run']];
    /** Runners that also take the binary directly (`yarn jscpd`, `pnpm lefthook run`). */
    private const BARE_RUNNERS = ['yarn', 'pnpm'];
    /** Prefix wrappers and the options of each that take a separate value. */
    private const PREFIXES = [
        'sudo' => ['-u', '-g', '-C', '-D', '-h', '-p', '-r', '-t', '-U'],
        'env' => ['-u', '-C', '-S'],
        'time' => [],
        'nice' => ['-n'],
        'nohup' => [],
        'exec' => ['-a'],
        'command' => [],
        'call' => [],
        'timeout' => ['-s', '-k'],
        'xargs' => ['-I', '-n', '-P', '-d', '-L', '-s', '-E', '-a'],
        'npx' => ['-p', '--package', '-c'],
        'bunx' => ['-p', '--package'],
        'pnpx' => ['-p', '--package'],
        'uvx' => ['--from', '-p', '--python', '--with'],
        'travis_wait' => [],
        'travis_retry' => [],
        'xvfb-run' => ['-s', '-e', '-f', '-n', '-l'],
        'gosu' => [],
        'su-exec' => [],
        'parallel' => ['-j', '-n', '-N', '-S', '-a', '--jobs'],
    ];
    /** Wrappers whose own arguments (`VAR=x`, a duration) precede the command. */
    private const ARGUMENTS = ['env' => '~^\w+=~', 'timeout' => '~^\d+[smhd]?$~', 'travis_wait' => '~^\d+[smhd]?$~'];
    /** Wrappers that take positional arguments before the command. */
    private const POSITIONAL = ['gosu' => 1, 'su-exec' => 1];
    private const PHP_RE = '~^(?:php(?:[\d.]+|\$\{?\w+\}?|\{\{[^}]*\}\}|%\w+%)?|phpdbg|hhvm)$~';
    /** The only candidate that starts with `php` and matches a recognizer: `php -l` (lint). Every other `php x` yields `x`. */
    private const PHP_LINT_RE = '~^php(?:\s+(?:-d\s+\S+|-d\S+|-[nq]|-c\s+\S+))*\s+(?:-l|--syntax-check)(?![^\s;&|()"\'`])~';
    private const VAR_ONLY_RE = '~^\$\{?\w+\}?$~';

    /** Appended to a command it says: the shell has no `pipefail` (set by {@see CiCommands}). */
    public const NO_PIPEFAIL = ShellMarks::NO_PIPEFAIL;
    /** Appended to a command it says: its exit status is not the status of the script, so it cannot fail the build. */
    public const IGNORED = ShellMarks::IGNORED;

    private static int $work = 0;
    /** Whether the shell of the command being analysed fails a pipeline when any of its commands fails. */
    private static bool $pipefail = true;
    /** The only pipe position whose status the script reads (`${PIPESTATUS[n]}`); the rest of a pipeline is lost. `null`: all count. */
    private static ?int $only = null;
    private static int $flags = 0;
    /** Whether the command being analysed hit a work or candidate cap (it then has no candidates). */
    private static bool $truncated = false;
    /** @var list<string> masked candidates of nested `sh -c` bodies, while one command is scanned */
    private static array $inner = [];

    /**
     * Every candidate invocation string of `$command` that gates, in order, without duplicates.
     *
     * @return list<string>
     */
    public static function candidates(string $command): array
    {
        return self::analyse($command)['gating'];
    }

    /**
     * The candidates of the segments a final `|| true` (or `|| :`, `|| exit 0`, `|| echo …`) masks: they run, but
     * their failure is discarded. Everything inside a masked segment is masked.
     *
     * @return list<string>
     */
    public static function maskedCandidates(string $command): array
    {
        return self::analyse($command)['masked'];
    }

    /**
     * The one analysis of a command, in a single memoized pass; a command over the caps has none.
     *
     * @return array{gating: list<string>, masked: list<string>}
     */
    public static function analyse(string $command): array
    {
        $known = ShellMemo::get($command);
        if ($known !== null) {
            return $known;
        }
        if (ShellWords::exceedsCaps($command)) {
            return ['gating' => [], 'masked' => []];
        }
        [$plain, self::$pipefail, $ignored, self::$only, self::$flags] = ShellMarks::split($command);
        self::$work = 0;
        self::$inner = [];
        self::$truncated = false;
        $found = self::ignored(self::expandAll($plain, 0), $ignored);
        $result = ['gating' => self::retained($found['gating']), 'masked' => self::retained($found['masked'])];
        if (self::truncated() || count($result['gating']) > self::MAX_RETAINED || count($result['masked']) > self::MAX_RETAINED) {
            ShellMemo::markUnread($command);

            return ShellMemo::remember($command, ['gating' => [], 'masked' => []]);
        }

        return ShellMemo::remember($command, $result);
    }

    private static function truncated(): bool
    {
        return self::$truncated;
    }

    /**
     * A command marked {@see self::IGNORED} fails nothing: all its candidates are masked.
     *
     * @param array{gating: list<string>, masked: list<string>} $found
     * @return array{gating: list<string>, masked: list<string>}
     */
    private static function ignored(array $found, bool $ignored): array
    {
        return $ignored ? ['gating' => [], 'masked' => [...$found['masked'], ...$found['gating']]] : $found;
    }

    /**
     * Whether `$command` has more invocations than are kept ({@see self::MAX_RETAINED}) or took more work than is
     * spent on one command: it then has **no** candidates, like a command over the caps, and the caller must say so.
     */
    public static function overflows(string $command): bool
    {
        self::analyse($command);

        return ShellMemo::isUnread($command);
    }

    /**
     * The distinct candidates a recognizer can use (a tool or hook first word, or `@name`), at most MAX_RETAINED.
     *
     * @param list<string> $candidates
     * @return list<string>
     */
    private static function retained(array $candidates): array
    {
        return array_values(array_unique(array_filter($candidates, ShellWords::retains(...))));
    }


    /**
     * A command line's candidates: unmasked segments' to `gating`, masked ones' (and all nested in them) to `masked`;
     * those masked inside a nested `sh -c` body bubble up through `$inner`.
     *
     * @return array{gating: list<string>, masked: list<string>}
     */
    private static function expandAll(string $command, int $depth): array
    {
        $segments = ShellLexer::segments($command);
        $masks = ShellMasks::of($segments, self::$pipefail, self::$only, self::$flags);
        $start = count(self::$inner);
        $out = ['gating' => [], 'masked' => []];
        foreach ($segments as $i => $segment) {
            if ($segment['text'] === '(' || $segment['text'] === ')') {
                continue;
            }
            $before = count(self::$inner);
            $found = self::expandFrom($segment['text'], ShellLexer::tokens($segment['text']), 0, $depth);
            if (isset($masks[$i])) {
                array_push($out['masked'], ...$found, ...array_splice(self::$inner, $before));
            } else {
                array_push($out['gating'], ...$found);
            }
            if (count($out['gating']) + count($out['masked']) > self::MAX_CANDIDATES) {
                self::$truncated = true;
                break;
            }
        }
        array_push($out['masked'], ...array_splice(self::$inner, $start));

        return $out;
    }

    /**
     * A segment's candidates from token `$from` on; prefix wrappers are stripped by moving the index, not by lexing.
     *
     * @param list<array{text: string, start: int, end: int}> $tokens
     * @return list<string>
     */
    private static function expandFrom(string $segment, array $tokens, int $from, int $depth): array
    {
        if (++self::$work > self::MAX_WORK) {
            self::$truncated = true;

            return [];
        }
        for ($guard = 0; $guard < self::MAX_PREFIXES; $guard++) {
            $i = ShellWrappers::leadingCount($tokens, $from);
            if ($i >= count($tokens)) {
                return [];
            }
            $special = self::specialForm($segment, $tokens, $i, $depth);
            if ($special !== null) {
                return $special;
            }
            $word = self::normalizeWord($tokens[$i]['text']);
            $base = strtolower(basename($word));
            if (!isset(self::PREFIXES[$base])) {
                $self = $word . substr($segment, $tokens[$i]['end']);

                return $depth >= self::MAX_DEPTH ? self::own($self, $tokens, $i) : self::dispatch($segment, $tokens, $i, $word, $self, $depth);
            }
            $next = self::afterPrefix($tokens, $i, $base);
            if ($next === null || $next >= count($tokens)) {
                return [];
            }
            $from = $next;
        }

        return [];
    }

    /**
     * The candidates of a command position that is not a program: a quoted command line that ends the segment
     * (`wp-env run cli 'phpunit --version'`), or Laravel Sail's `sail test`, which is `php artisan test` in the container; `null` for any other.
     *
     * @param list<array{text: string, start: int, end: int}> $tokens
     * @return list<string>|null
     */
    private static function specialForm(string $segment, array $tokens, int $i, int $depth): ?array
    {
        if ($i === count($tokens) - 1 && self::isQuotedCommandLine($tokens[$i]['text'])) {
            return self::throughQuotedLine($tokens, $i, $depth);
        }
        $isSail = strtolower(basename(self::normalizeWord($tokens[$i]['text']))) === 'sail';

        return $isSail && ($tokens[$i + 1]['text'] ?? '') === 'test' ? self::own('artisan ' . substr($segment, $tokens[$i + 1]['start']), $tokens, $i) : null;
    }

    /** Whether a command position holds one quoted word with a space in it: a command line given as a string (`wp-env run cli 'phpunit --version'`). */
    private static function isQuotedCommandLine(string $token): bool
    {
        return preg_match('~^(["\']).*\s.*\1$~s', $token) === 1;
    }

    /**
     * A quoted command line at a command position is a command line of its own, like the body of `sh -c`.
     *
     * @param list<array{text: string, start: int, end: int}> $tokens
     * @return list<string>
     */
    private static function throughQuotedLine(array $tokens, int $i, int $depth): array
    {
        if ($depth >= self::MAX_SHELL_DEPTH) {
            return [];
        }
        $nested = self::expandAll(ShellWrappers::scriptBody($tokens, $i), $depth + 1);
        array_push(self::$inner, ...$nested['masked']);

        return $nested['gating'];
    }

    /**
     * `$self` for the segment at token `$i`, unless it asks for `--version` or `--help`.
     *
     * @param list<array{text: string, start: int, end: int}> $tokens
     * @return list<string>
     */
    private static function own(string $self, array $tokens, int $i): array
    {
        return ShellWrappers::hasInfoFlag($tokens, $i) ? [] : [$self];
    }

    /**
     * The candidates of a segment whose first word is `$word` (token `$i`).
     *
     * @param list<array{text: string, start: int, end: int}> $tokens
     * @return list<string>
     */
    private static function dispatch(string $segment, array $tokens, int $i, string $word, string $self, int $depth): array
    {
        $base = strtolower(basename($word));
        $kind = self::interpreterKind($word, $base, $tokens, $i) ?? self::commandKind($base);

        return match ($kind) {
            'plain' => self::own($self, $tokens, $i),
            'php', 'variable', 'python' => self::throughInterpreter($kind, $segment, $tokens, $i, $base, $self, $depth),
            'container', 'devenv' => self::throughEnvironment($kind, $segment, $tokens, $i, $base, $depth),
            default => self::throughCommand($kind, $segment, $tokens, $i, $self, $base, $depth),
        };
    }

    /**
     * @param list<array{text: string, start: int, end: int}> $tokens
     * @return list<string>
     */
    private static function throughInterpreter(string $kind, string $segment, array $tokens, int $i, string $base, string $self, int $depth): array
    {
        return match ($kind) {
            'php' => [...(preg_match(self::PHP_LINT_RE, $self) === 1 ? self::own($self, $tokens, $i) : []), ...self::throughPhp($segment, $tokens, $i, $base, $depth)],
            'variable' => self::throughPhp($segment, $tokens, $i, 'php', $depth),
            default => self::throughPython($segment, $tokens, $i, $depth),
        };
    }

    /**
     * @param list<array{text: string, start: int, end: int}> $tokens
     * @return list<string>
     */
    private static function throughEnvironment(string $kind, string $segment, array $tokens, int $i, string $base, int $depth): array
    {
        if ($kind === 'devenv' && $base === 'lando' && ($tokens[$i + 1]['text'] ?? '') === 'ssh') {
            return self::throughPosixShell($tokens, $i, $depth);
        }
        $from = $kind === 'container' ? ShellWrappers::containerStart($tokens, $i, $base) : ShellWrappers::devEnvStart($tokens, $i, $base);
        if ($from === null) {
            return [];
        }
        $found = self::expandFrom($segment, $tokens, $from, $depth + 1);
        if ($kind === 'container' && ShellWrappers::detaches($tokens, $i, $from)) {
            // `docker run -d image check`: the container runs on in the background and the command returns at once
            array_push(self::$inner, ...$found);

            return [];
        }

        return $found;
    }

    /**
     * @param list<array{text: string, start: int, end: int}> $tokens
     * @return list<string>
     */
    private static function throughWpEnv(string $segment, array $tokens, int $i, int $depth): array
    {
        $from = ShellWrappers::wpEnvStart($tokens, $i);

        return $from === null ? [] : self::expandFrom($segment, $tokens, $from, $depth + 1);
    }

    /**
     * @param list<array{text: string, start: int, end: int}> $tokens
     * @return list<string>
     */
    private static function throughCommand(string $kind, string $segment, array $tokens, int $i, string $self, string $base, int $depth): array
    {
        return match ($kind) {
            'composer' => [...self::own($self, $tokens, $i), ...self::throughComposer($segment, $tokens, $i, $depth)],
            'find' => self::throughFind($segment, $tokens, $i, $depth),
            'wp-env' => self::throughWpEnv($segment, $tokens, $i, $depth),
            'shell' => self::throughPosixShell($tokens, $i, $depth),
            'cmd' => self::throughShell($tokens, $i, $depth, '~^/[ck]$~i'),
            'powershell' => self::throughShell($tokens, $i, $depth, '~^-c(?:ommand)?$~i'),
            'runner' => self::throughRunner($segment, $tokens, $i, $base, $depth),
            default => [],
        };
    }

    /**
     * An interpreter-like first word: `php`, `python`, or a variable that names a PHP binary; `null` otherwise.
     *
     * @param list<array{text: string, start: int, end: int}> $tokens
     */
    private static function interpreterKind(string $word, string $base, array $tokens, int $i): ?string
    {
        return match (true) {
            preg_match(self::PHP_RE, $base) === 1 => 'php',
            preg_match('~^python[\d.]*$~', $base) === 1 => 'python',
            preg_match(self::VAR_ONLY_RE, $word) === 1 => self::namesPhp($word, $tokens[$i + 1]['text'] ?? '') ? 'variable' : 'plain',
            default => null,
        };
    }

    /** What any other first word does with the rest of the segment. */
    private static function commandKind(string $base): string
    {
        $base = $base === 'composer.phar' ? 'composer' : $base;
        if (in_array($base, ['composer', 'find', 'function', 'cmd', 'wp-env'], true)) {
            return $base;
        }
        foreach (['shell' => self::SHELLS, 'powershell' => self::POWERSHELLS, 'container' => ShellWrappers::CONTAINERS, 'devenv' => ShellWrappers::DEV_ENVS] as $kind => $names) {
            if (in_array($base, $names, true)) {
                return $kind;
            }
        }

        return isset(self::RUNNERS[$base]) ? 'runner' : 'plain';
    }

    /** A leading variable is an interpreter when its name contains `php`, or the next word has a bin or tools directory. */
    private static function namesPhp(string $variable, string $next): bool
    {
        return stripos($variable, 'php') !== false || preg_match('~(?:^|/)(?:bin|tools)/~', str_replace('\\', '/', trim($next, '"\''))) === 1;
    }

    /**
     * The first word without quotes, with `\` as `/`, a script extension, a variable, expression,
     * substitution or home prefix, and an `@` before `php`/`composer` removed.
     */
    private static function normalizeWord(string $raw): string
    {
        $word = trim($raw, '"\'');
        $word = str_replace('\\', '/', $word);
        $word = (string) preg_replace('~\.(?:bat|cmd|exe)$~i', '', $word);
        $word = (string) preg_replace('~^(?:\$\{\{[^}]*\}\}|\$\{\w+\}|\$env:\w+|\$\w+|%\w+%|\$\([^)]*\)|\~)/~', '', $word);
        $word = (string) preg_replace('~^@(php|composer)(?=\s|$)~', '$1', $word);
        $word = (string) preg_replace('#@(?:\d|latest$|next$|[\^~])[\w.^~-]*$#', '', $word);
        if (str_ends_with($word, '.phar')) {
            $word = (string) preg_replace('~^\./~', '', $word);
        }
        $base = strtolower(basename($word));
        if (preg_match(self::PHP_RE, $base) !== 1) {
            return $word;
        }

        return $base === 'phpdbg' || $base === 'hhvm' ? $base : 'php';
    }

    /**
     * The index of the first token after a prefix wrapper's own options and arguments, or `null` for `command -v`.
     *
     * @param list<array{text: string, start: int, end: int}> $tokens
     */
    private static function afterPrefix(array $tokens, int $i, string $wrapper): ?int
    {
        if ($wrapper === 'command' && in_array($tokens[$i + 1]['text'] ?? '', ['-v', '-V'], true)) {
            return null;
        }
        $j = ShellWrappers::skipOptions($tokens, $i + 1, self::PREFIXES[$wrapper]) + (self::POSITIONAL[$wrapper] ?? 0);
        $argument = self::ARGUMENTS[$wrapper] ?? null;
        while ($argument !== null && $j < count($tokens) && preg_match($argument, $tokens[$j]['text']) === 1) {
            $j++;
        }

        return $j;
    }
    /**
     * `php`, `phpdbg`, `hhvm`: only a few options may precede the script (`php -l` has none to read).
     *
     * @param list<array{text: string, start: int, end: int}> $tokens
     * @return list<string>
     */
    private static function throughPhp(string $segment, array $tokens, int $i, string $base, int $depth): array
    {
        $j = $i + 1;
        while ($j < count($tokens) && str_starts_with($tokens[$j]['text'], '-')) {
            $option = $tokens[$j]['text'];
            if (in_array($option, ['-d', '-c', '-z'], true)) {
                $j += 2;
            } elseif ($option === '-f') {
                $j++;
                break;
            } elseif (preg_match('~^-(?:d\S+|n|q)$~', $option) === 1 || ($base === 'phpdbg' && in_array($option, ['-qrr', '-qr'], true))) {
                $j++;
            } else {
                return [];
            }
        }

        return $j < count($tokens) ? self::expandFrom($segment, $tokens, $j, $depth + 1) : [];
    }

    /**
     * `python script.py …` yields the script; any other use of python (`-m`, a module, a file that is not a script) does not.
     *
     * @param list<array{text: string, start: int, end: int}> $tokens
     * @return list<string>
     */
    private static function throughPython(string $segment, array $tokens, int $i, int $depth): array
    {
        $next = $tokens[$i + 1] ?? null;
        if ($next !== null && $next['text'] === '-m' && ($tokens[$i + 2]['text'] ?? '') === 'pre_commit') {
            return self::own('pre-commit' . substr($segment, $tokens[$i + 2]['end']), $tokens, $i + 2);
        }
        if ($next === null || preg_match('~\.py["\']?$~', $next['text']) !== 1) {
            return [];
        }

        return self::expandFrom($segment, $tokens, $i + 1, $depth + 1);
    }

    /**
     * `pnpm exec|dlx x`, `yarn [dlx|exec|run] x`, `npm exec x`, `pipx run x`, `bundle exec x`: the binary they run.
     *
     * @param list<array{text: string, start: int, end: int}> $tokens
     * @return list<string>
     */
    private static function throughRunner(string $segment, array $tokens, int $i, string $base, int $depth): array
    {
        $j = $i + 1;
        if (in_array($tokens[$j]['text'] ?? '', self::RUNNERS[$base], true)) {
            $j++;
        } elseif (!in_array($base, self::BARE_RUNNERS, true)) {
            return [];
        }
        $j = ShellWrappers::skipOptions($tokens, $j, ['-p', '--package', '-c']);
        $j += ($tokens[$j]['text'] ?? '') === '--' ? 1 : 0;

        return $j < count($tokens) ? self::expandFrom($segment, $tokens, $j, $depth + 1) : [];
    }

    /**
     * `composer exec [flags] [--] x` yields `x`.
     *
     * @param list<array{text: string, start: int, end: int}> $tokens
     * @return list<string>
     */
    private static function throughComposer(string $segment, array $tokens, int $i, int $depth): array
    {
        $j = ShellWrappers::skipOptions($tokens, $i + 1, ['-d', '--working-dir']);
        if (($tokens[$j]['text'] ?? '') !== 'exec') {
            return [];
        }
        $j = ShellWrappers::skipOptions($tokens, $j + 1, []);
        if (($tokens[$j]['text'] ?? '') === '--') {
            $j++;
        }

        return $j < count($tokens) ? self::expandFrom($segment, $tokens, $j, $depth + 1) : [];
    }

    /**
     * `find … -exec x {} +` yields `x`, which gates: `find` exits non-zero when an invocation does. `find … -exec x {} \;` (also `';'`,
     * `";"`, and every `-ok`, `-okdir`) ignores the status of `x`: its candidates run, but are masked. An `-exec` that no `;` or
     * `{} +` ends (a bare `;` ends the shell command, and `find` then refuses it) is read as masked as well.
     *
     * @param list<array{text: string, start: int, end: int}> $tokens
     * @return list<string>
     */
    private static function throughFind(string $segment, array $tokens, int $i, int $depth): array
    {
        $found = [];
        $execs = 0;
        for ($k = $i + 1, $count = count($tokens); $k < $count - 1 && $execs < self::MAX_EXECS; $k++) {
            if (in_array($tokens[$k]['text'], ['-exec', '-execdir', '-ok', '-okdir'], true)) {
                $execs++;
                $inner = self::expandFrom($segment, $tokens, $k + 1, $depth + 1);
                if (ShellWrappers::execPassesStatus($tokens, $k)) {
                    array_push($found, ...$inner);
                } else {
                    array_push(self::$inner, ...$inner);
                }
            }
        }

        return $found;
    }

    /**
     * `sh|bash -c "…"`: the body is a script of its own, with the options its flags give (`-e`, `-o pipefail`) and none of the outer
     * shell's: without `-e` only its last command decides (and an explicit exit), and a pipe loses its status without `pipefail`.
     *
     * @param list<array{text: string, start: int, end: int}> $tokens
     * @return list<string>
     */
    private static function throughPosixShell(array $tokens, int $i, int $depth): array
    {
        $saved = [self::$pipefail, self::$only, self::$flags];
        [$errexit, self::$pipefail] = ShellWrappers::shellOptions($tokens, $i);
        self::$only = null;
        self::$flags = ShellMarks::FLAG_LAST | ($errexit ? 0 : ShellMarks::FLAG_OFF);
        $found = self::throughShell($tokens, $i, $depth, '~^-[a-z]*c$~');
        [self::$pipefail, self::$only, self::$flags] = $saved;

        return $found;
    }

    /**
     * `sh|bash -c "…"`, `cmd /c …` and `powershell -Command "…"`: a quoted string is read as a command
     * line of its own, an unquoted rest as the command.
     *
     * @param list<array{text: string, start: int, end: int}> $tokens
     * @return list<string>
     */
    private static function throughShell(array $tokens, int $i, int $depth, string $flag): array
    {
        if ($depth >= self::MAX_SHELL_DEPTH) {
            return [];
        }
        for ($k = $i + 1, $count = count($tokens); $k < $count - 1; $k++) {
            if (preg_match($flag, $tokens[$k]['text']) !== 1) {
                continue;
            }
            $body = ShellWrappers::scriptBody($tokens, $k + 1);
            $nested = self::expandAll($body, $depth + 1);
            // a function defined in the body is called there, and the body is not read for calls: nothing in it is credited
            $defines = ScriptNames::defines($body);
            array_push(self::$inner, ...$nested['masked'], ...($defines ? $nested['gating'] : []));

            return $defines ? [] : $nested['gating'];
        }

        return [];
    }
}
