<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * The wrappers that run a command in another environment (no upstream file; see {@see ShellSegments}): containers
 * (`docker|podman [container|compose] run|exec`, `docker-compose run|exec`), dev environments (`ddev`, `fin`,
 * `symfony`, `lando`, `sail`) and `wp-env run`. Each finds where the wrapped command starts among the tokens and has
 * {@see ShellSegments} read it from there.
 */
final class ShellWrappers
{
    public const CONTAINERS = ['docker', 'podman', 'docker-compose', 'podman-compose'];
    public const COMPOSE_ONLY = ['docker-compose', 'podman-compose'];
    public const DEV_ENVS = ['ddev', 'fin', 'symfony', 'lando', 'sail'];
    /** Where the command starts after a dev-environment wrapper (`ddev exec x`: two tokens on); `lando` and `sail` run position 1. */
    public const DEV_ENV_COMMANDS = [
        'ddev' => ['exec' => 2, 'composer' => 1, 'php' => 1],
        'fin' => ['exec' => 2, 'composer' => 1, 'php' => 1],
        'symfony' => ['run' => 2, 'composer' => 1, 'php' => 1],
    ];
    /** Flags of `docker run|exec` and friends that take no value; any other option without `=` consumes the next token. */
    public const BOOLEAN_FLAGS = [
        '--rm', '-t', '-i', '-it', '-ti', '-d', '-T', '--init', '--privileged', '--no-deps', '--service-ports', '--tty',
        '--interactive', '--detach',
    ];
    public const WP_ENV_VALUE_OPTIONS = ['--env-cwd'];
    /** Flags that only print information: a command asked for one runs nothing. */
    private const INFO_FLAGS = ['--version', '--help', '-V', '-h'];
    /** The words that may precede a command on its line. */
    private const KEYWORDS = ['if', 'then', 'else', 'elif', 'do', 'while', 'until', '!', '{'];

    /**
     * `docker|podman [container|compose] run|exec`, `docker-compose|podman-compose run|exec`: the first operand
     * after the options is the image, service or container; the command is what follows it.
     *
     * @param list<array{text: string, start: int, end: int}> $tokens
     * @return int|null the index where the wrapped command starts
     */
    public static function containerStart(array $tokens, int $i, string $base): ?int
    {
        $j = self::operand($tokens, $i + 1);
        if ($j !== null && in_array($tokens[$j]['text'], ['container', 'compose'], true) && !in_array($base, self::COMPOSE_ONLY, true)) {
            $j = self::operand($tokens, $j + 1);
        }
        if ($j === null || !in_array($tokens[$j]['text'], ['run', 'exec'], true)) {
            return null;
        }
        $image = self::operand($tokens, $j + 1);

        return $image !== null && isset($tokens[$image + 1]) ? $image + 1 : null;
    }

    /**
     * Whether the `-exec` at token `$k` ends with `{} +` (as `find` sees the words, quotes removed): the only form that passes a failure on.
     *
     * @param list<array{text: string, start: int, end: int}> $tokens
     */
    public static function execPassesStatus(array $tokens, int $k): bool
    {
        if ($tokens[$k]['text'] === '-ok' || $tokens[$k]['text'] === '-okdir') {
            return false;
        }
        $previous = '';
        for ($j = $k + 1, $count = count($tokens); $j < $count; $j++) {
            $word = str_replace([chr(92), '"', "'"], '', $tokens[$j]['text']);
            if ($word === ';' || in_array($tokens[$j]['text'], ['-exec', '-execdir', '-ok', '-okdir'], true)) {
                return false;
            }
            if ($word === '+' && $previous === '{}') {
                return true;
            }
            $previous = $word;
        }

        return false;
    }

    /**
     * Whether a container command asks for the container or the command to run detached (`-d`, `-itd`, `--detach`) between the wrapper and
     * the wrapped command (token `$from`): it then returns at once, whatever the command does.
     *
     * @param list<array{text: string, start: int, end: int}> $tokens
     */
    public static function detaches(array $tokens, int $i, int $from): bool
    {
        for ($k = $i + 1; $k < $from; $k++) {
            if (preg_match('~^(?:-[A-Za-z]*d[A-Za-z]*|--detach(?:=.*)?)$~', $tokens[$k]['text']) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * `ddev|fin exec|composer|php x`, `symfony php|composer|run x`, `lando x`, `sail x`: the rest from position 1 only.
     *
     * @param list<array{text: string, start: int, end: int}> $tokens
     * @return int|null the index where the wrapped command starts
     */
    public static function devEnvStart(array $tokens, int $i, string $base): ?int
    {
        $sub = $tokens[$i + 1]['text'] ?? '';
        $offset = self::DEV_ENV_COMMANDS[$base][$sub] ?? (isset(self::DEV_ENV_COMMANDS[$base]) ? null : 1);
        $from = $offset === null ? null : $i + $offset;

        return $from !== null && isset($tokens[$from]) ? $from : null;
    }

    /**
     * `wp-env run <container> [--env-cwd=dir] [--] x`: the index of `x`.
     *
     * @param list<array{text: string, start: int, end: int}> $tokens
     * @return int|null the index where the wrapped command starts
     */
    public static function wpEnvStart(array $tokens, int $i): ?int
    {
        $j = self::skipOptions($tokens, $i + 1, self::WP_ENV_VALUE_OPTIONS);
        if (($tokens[$j]['text'] ?? '') !== 'run') {
            return null;
        }
        $j = self::skipOptions($tokens, $j + 1, self::WP_ENV_VALUE_OPTIONS);
        $j = self::skipOptions($tokens, $j + 1, self::WP_ENV_VALUE_OPTIONS);
        $j += ($tokens[$j]['text'] ?? '') === '--' ? 1 : 0;

        return $j < count($tokens) ? $j : null;
    }

    /**
     * The index of the first token from `$from` that is not an option (an option in `$valueOptions` takes the next token).
     *
     * @param list<array{text: string, start: int, end: int}> $tokens
     * @param list<string> $valueOptions
     */
    public static function skipOptions(array $tokens, int $from, array $valueOptions): int
    {
        $j = $from;
        while ($j < count($tokens) && str_starts_with($tokens[$j]['text'], '-') && $tokens[$j]['text'] !== '--') {
            $j += in_array($tokens[$j]['text'], $valueOptions, true) ? 2 : 1;
        }

        return $j;
    }
    /**
     * The index of the first operand from `$from`: an option with no `=` consumes the next token unless it is a known boolean flag.
     *
     * @param list<array{text: string, start: int, end: int}> $tokens
     */
    private static function operand(array $tokens, int $from): ?int
    {
        $j = $from;
        while ($j < count($tokens)) {
            $text = $tokens[$j]['text'];
            if ($text === '--') {
                return isset($tokens[$j + 1]) ? $j + 1 : null;
            }
            if (!str_starts_with($text, '-')) {
                return $j;
            }
            $j += str_contains($text, '=') || in_array($text, self::BOOLEAN_FLAGS, true) ? 1 : 2;
        }

        return null;
    }

    /**
     * The index of the first token from `$from` that is not a leading assignment or shell keyword.
     *
     * @param list<array{text: string, start: int, end: int}> $tokens
     */
    public static function leadingCount(array $tokens, int $from): int
    {
        $i = $from;
        while ($i < count($tokens) && (in_array($tokens[$i]['text'], self::KEYWORDS, true) || preg_match('~^[A-Za-z_]\w*=~', $tokens[$i]['text']) === 1)) {
            $i++;
        }

        return $i;
    }

    /**
     * Whether a token from `$from` on is exactly `--version`, `--help`, `-V` or `-h`. A quoted word is one token: the argument
     * `"foo --help"` of `phpunit --filter` is not a flag, and a quoted command line is read as one instead.
     *
     * @param list<array{text: string, start: int, end: int}> $tokens
     */
    public static function hasInfoFlag(array $tokens, int $from): bool
    {
        for ($k = $from, $count = count($tokens); $k < $count; $k++) {
            if (in_array($tokens[$k]['text'], self::INFO_FLAGS, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The options of the shell `sh|bash [options] -c "…"` starts, from its flags: it is a script of its own and has neither the `-e`
     * nor the `pipefail` of the shell around it unless they are given (`-e`, `-ec`, `-o errexit`, `-o pipefail`).
     *
     * @param list<array{text: string, start: int, end: int}> $tokens
     * @return array{0: bool, 1: bool} `errexit` and `pipefail`
     */
    public static function shellOptions(array $tokens, int $i): array
    {
        $errexit = false;
        $pipefail = false;
        for ($k = $i + 1, $count = count($tokens); $k < $count && preg_match('~^[-+][a-zA-Z]+$~', $tokens[$k]['text']) === 1; $k++) {
            $flag = $tokens[$k]['text'];
            // `-o name` and `-eo name`: the option that takes the next token
            $name = str_ends_with($flag, 'o') ? ($tokens[++$k]['text'] ?? '') : '';
            $errexit = $errexit || self::turnsOn($flag, 'e', $name, 'errexit');
            $pipefail = $pipefail || self::turnsOn($flag, '', $name, 'pipefail');
        }

        return [$errexit, $pipefail];
    }

    /** Whether the flag (`-e`, `-eo`) or the option it names (`-o errexit`) turns the option on: `+` turns it off. */
    private static function turnsOn(string $flag, string $letter, string $name, string $option): bool
    {
        return $flag[0] === '-' && ($name === $option || ($letter !== '' && str_contains($flag, $letter)));
    }
    /**
     * The command line a `-c` flag introduces: the next token, unquoted (what follows belongs to the outer command).
     *
     * @param list<array{text: string, start: int, end: int}> $tokens
     */
    public static function scriptBody(array $tokens, int $from): string
    {
        if (preg_match('~^(["\'])(.*)\1$~s', $tokens[$from]['text'], $m) === 1) {
            return str_replace(['\\"', '\\\\'], ['"', '\\'], $m[2]);
        }

        return implode(' ', array_column(array_slice($tokens, $from), 'text'));
    }
}
