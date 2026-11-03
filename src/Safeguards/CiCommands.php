<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * From walked command values to located logical commands (no upstream file).
 *
 * **Logical commands.** A walked value may span lines (a block scalar, a
 * Jenkins triple-quoted string). {@see self::logical()} splits it the way a
 * shell would read it: blank and comment-only lines are dropped, a trailing
 * `\` joins the next line, a line that leaves a quote open joins the
 * following lines (with newlines kept, so `bash -c "…"` splits into commands when
 * it is read) until it closes (a `#` comment never opens a quote, and an
 * unterminated quote is left as it is); a line over 16 KiB ({@see ShellWords::MAX_COMMAND_BYTES}) is left alone for the
 * caller to refuse, and the body of a heredoc
 * (`cat <<EOF` … `EOF`, `<<-`, `<<\EOF`, quoted and hyphenated delimiters) is
 * dropped while its opening line stays. A here-string (`<<<`), a `<<` inside
 * quotes and CircleCI's `<< parameters.x >>` are not heredocs. Each command
 * carries the index of its first physical line.
 *
 * **Locator.** {@see self::locate()} gives each command its 1-based line with
 * an index of the file: each line's *value part* (indent, leading `- `, a
 * `key:` prefix when the key is one of the provider's command keys, block
 * indicators, surrounding quotes and a trailing comment removed) maps to its
 * line numbers. A command's first physical line is looked up exactly — the
 * first line at or after the previous command's, else the first overall
 * (aliases and anchors point backwards) — and, for a value the parser
 * rewrote (a fold, an unescaped quote), by its first token. The last resort
 * is the last good line, or 1. Lookups cost no scanning; an earlier copy of
 * the same text that is not gating (a hidden or manual job) is not told apart.
 */
final class CiCommands
{
    /** Mode: the shell has no `pipefail` by default (Travis, Semaphore, a Jenkins `sh`, `shell: sh`): a pipeline exits with its last command. */
    public const NO_PIPEFAIL = 1;
    /** Mode: only the last command of the value counts (PowerShell, `cmd` and `bat` go on after a failed command and exit with the last one's status). */
    public const LAST_ONLY = 2;
    /** Mode: the shell starts without `errexit` (a POSIX shell run without `-e`: Travis, `bash {0}`); a `set -e` of the value turns it on. */
    public const NO_ERREXIT = 4;
    /**
     * Mode: with {@see self::LAST_ONLY}, the shell is not known (`shell: ${{ inputs.shell }}`, a matrix that lists no value): only the
     * forms of {@see ExitStatus} that both bash and PowerShell read count.
     */
    public const UNKNOWN_SHELL = 16;
    /**
     * Mode: the shell is `/bin/sh` (dash on Debian and Ubuntu, busybox ash on Alpine) or a shell nothing is known about, not bash: a Jenkins `sh` step, `shell: sh`, a
     * GitLab job whose image may lack bash, a Semaphore command. {@see CreditGrammar} then reads only the productions of POSIX sh.
     */
    public const POSIX_SH = 32;
    /** Mode: the script holds a `${{ … }}` expression that may hold shell syntax ({@see ExpressionWords}): the credit grammar reads nothing of it. */
    public const EXPRESSION = 64;
    /** Mode: the script starts in a directory of the checkout that the file names (a `working-directory`): like a `cd` into it, no test of a path is a guard after it. */
    public const CWD_INSIDE = 128;
    /** Mode: the script starts in a directory the reading does not follow (a `working-directory` that is absolute, has `..` or an expression): no guard of any kind is credited. */
    public const CWD_OUTSIDE = 256;
    /** Mode: with {@see self::LAST_ONLY}, the shell is PowerShell, whose exit forms {@see ExitStatus} reads (`cmd` and `bat` have none). */
    public const POWERSHELL = 8;
    /**
     * Mode: the shell is started in a way the reading does not verify (round 23): a `shell:` line outside the forms of {@see ShellModes} (`bash -n {0}`,
     * `bash -s {0}`, `sh --noprofile {0}`), or a variable the file sets that changes how a shell starts or what a runner runs (`SHELLOPTS: noexec`,
     * `BASH_ENV`, `PATH`: {@see CiEnvironment::modes()}). Like {@see self::EXPRESSION}, nothing of the script is credited.
     */
    public const UNVERIFIED = 512;

    /**
     * Every byte, line and command is charged to `$budget` (when given) **before** it is copied or scanned, a repeated
     * string each time it is given, so a value of a million short lines or of a hundred thousand bytes aliased
     * thousands of times stops early with a {@see CiLimitError} instead of exhausting memory or time. The work is
     * linear in the bytes charged: the lines of a continuation or of an open quote are appended to a list of parts
     * and joined once, and the quote state is carried from line to line (never recomputed over the joined text).
     *
     * The `$modes` and the `set` commands of the value mark a command that cannot fail the build: one that is not the last
     * of the value in {@see self::LAST_ONLY} mode (or {@see self::NO_ERREXIT} until a `set -e`), or that follows a `set +e`
     * ({@see ShellMarks}), unless the value passes its status on to an `exit` ({@see ExitStatus}); and one with a
     * pipe, in {@see self::NO_PIPEFAIL} mode or after a `set +o pipefail`, which is analysed as a pipeline that exits with its
     * last command ({@see ShellSegments::NO_PIPEFAIL}). The marks are appended to the text of the command. Every value is given to {@see CiMarks}, a value of one
     * command too (round 22: such a value went by the credit grammar, and `bash -n -c 'check'` alone was credited).
     *
     * @param list<string> $names the variables the CI file sets for the script
     * @return list<array{text: string, first: int, hint: string}>
     */
    public static function logical(string $value, ?CiBudget $budget = null, int $modes = 0, array $names = []): array
    {
        // (round 29: once for the budget of a file for each value, modes and names: the same script of many steps or jobs was read again for each)
        return $budget === null ? self::read($value, null, $modes, $names) : $budget->once($value, $modes, $names, static fn(): array => self::read($value, $budget, $modes, $names));
    }

    /**
     * {@see self::logical()}, worked out.
     *
     * @param list<string> $names
     * @return list<array{text: string, first: int, hint: string}>
     */
    private static function read(string $value, ?CiBudget $budget, int $modes, array $names): array
    {
        $budget?->bytes(strlen($value));
        $budget?->node(substr_count($value, "\n") + 1);
        // (round 29: the grammar reads the words of the variables the file gives the value, and copies them; the same words are given to every command of
        // a job, a step or a file, so their bytes are charged to the work meter before)
        CiRegex::bytes($names === [] ? 0 : array_sum(array_map(strlen(...), $names)));
        if (($modes & (self::POWERSHELL | self::UNKNOWN_SHELL)) !== 0 && str_contains($value, '<#')) {
            $value = PwshFlow::withoutBlockComments($value);
        }
        $lines = explode("\n", str_replace("\r", '', $value));
        $unread = false;
        $commands = self::commandsOf($lines, $budget, $unread);

        return CiMarks::apply($commands, self::shellOf($modes, $names), $budget, ScriptNames::defines($value), $unread);
    }

    /**
     * The shell a set of modes names, as {@see CiMarks} and {@see CreditGrammar} read it.
     *
     * @param list<string> $names
     * @return array{noPipefail: bool, noErrexit: bool, lastOnly: bool, powershell: bool, unknownShell: bool, posix: bool, expression: bool, cwd: int, names: list<string>}
     */
    private static function shellOf(int $modes, array $names): array
    {
        return [
            'noPipefail' => ($modes & self::NO_PIPEFAIL) !== 0,
            'noErrexit' => ($modes & self::NO_ERREXIT) !== 0,
            'lastOnly' => ($modes & self::LAST_ONLY) !== 0,
            'powershell' => ($modes & self::POWERSHELL) !== 0,
            'unknownShell' => ($modes & self::UNKNOWN_SHELL) !== 0,
            'posix' => ($modes & self::POSIX_SH) !== 0,
            'expression' => ($modes & (self::EXPRESSION | self::UNVERIFIED)) !== 0,
            'cwd' => ($modes & self::CWD_OUTSIDE) !== 0 ? 2 : (($modes & self::CWD_INSIDE) !== 0 ? 1 : 0),
            'names' => $names,
        ];
    }

    /**
     * The logical commands of the lines; `$unread` is set when a quote or a substitution stayed open ({@see CiLines::join()}).
     *
     * @param list<string> $lines
     * @return list<array{text: string, first: int, hint: string}>
     */
    private static function commandsOf(array $lines, ?CiBudget $budget, bool &$unread): array
    {
        $commands = [];
        for ($i = 0, $count = count($lines); $i < $count; $i++) {
            $command = self::commandAt($lines, $i, $budget, $unread);
            if ($command !== null) {
                $commands[] = $command;
            }
        }

        return $commands;
    }

    /**
     * The command that starts at line `$i` (`$i` becomes its last line, after a heredoc body), or `null` for a blank or comment line.
     *
     * @param list<string> $lines
     * @return array{text: string, first: int, hint: string}|null
     */
    private static function commandAt(array $lines, int &$i, ?CiBudget $budget, bool &$unread): ?array
    {
        $first = trim($lines[$i]);
        if ($first === '' || $first[0] === '#') {
            return null;
        }
        $budget?->command();
        if (ShellWords::exceedsCaps($first)) {
            return ['text' => $first, 'first' => $i, 'hint' => substr($first, 0, 200)];
        }
        $start = $i;
        $text = CiLines::join($lines, $i, $first, $budget, $unread);
        $i = CiHeredocs::end($text, $lines, $i);

        return ['text' => $text, 'first' => $start, 'hint' => $first];
    }

    /**
     * Give each command its line in `$fileText`.
     *
     * @param list<array{text: string, hint: string, why?: string}> $commands a command's `why` (why it does not gate) is carried over
     * @param list<string> $keys the provider's command keys (`script`, `run`, …), stripped from a line's value part
     * @return list<array{text: string, line: int, why?: string}>
     */
    public static function locate(string $fileText, array $commands, array $keys = []): array
    {
        [$byValue, $byToken] = self::index(ConfigText::lines($fileText), $keys);
        $cursor = 1;
        $last = 1;
        $located = [];
        foreach ($commands as $command) {
            $token = substr($command['hint'], 0, strcspn($command['hint'], " 	"));
            $line = self::pick($byValue[$command['hint']] ?? [], $cursor) ?? self::pick($byToken[$token] ?? [], $cursor);
            if ($line !== null) {
                $last = $line;
                $cursor = max($cursor, $line + 1);
            }
            $located[] = ['text' => $command['text'], 'line' => $last] + (isset($command['why']) ? ['why' => $command['why']] : []);
        }

        return $located;
    }

    /**
     * The index of a file: value part => line numbers, and first token of a value part => line numbers.
     *
     * @param list<string> $lines
     * @param list<string> $keys
     * @return array{0: array<string, list<int>>, 1: array<string, list<int>>}
     */
    private static function index(array $lines, array $keys): array
    {
        $byValue = [];
        $byToken = [];
        foreach ($lines as $i => $line) {
            $value = self::valuePart($line, $keys);
            if ($value === null || $value === '') {
                continue;
            }
            $byValue[$value][] = $i + 1;
            $byToken[substr($value, 0, strcspn($value, " 	"))][] = $i + 1;
        }

        return [$byValue, $byToken];
    }

    /**
     * What a file line holds as a command value, or `null` for a blank or comment line.
     *
     * @param list<string> $keys
     */
    private static function valuePart(string $line, array $keys): ?string
    {
        $value = trim($line);
        if ($value === '' || $value[0] === '#') {
            return null;
        }
        while (preg_match('~^-(?:\s+(.*))?$~s', $value, $match) === 1) {
            $value = trim($match[1] ?? '');
        }

        return self::unquoted(self::withoutKey($value, $keys));
    }

    /**
     * `$value` without a leading `key:` when the key is one of `$keys`.
     *
     * @param list<string> $keys
     */
    private static function withoutKey(string $value, array $keys): string
    {
        if (preg_match('~^([A-Za-z_][\w.-]*):(?:\s+(.*))?$~s', $value, $match) === 1 && in_array($match[1], $keys, true)) {
            return trim($match[2] ?? '');
        }

        return $value;
    }

    /** A value without surrounding quotes or a trailing comment; `''` for nothing or a block indicator. */
    private static function unquoted(string $value): string
    {
        if ($value === '' || preg_match('~^[|>][-+0-9]*(?:\s+#.*)?$~', $value) === 1) {
            return '';
        }
        if (preg_match('~^(["\'])(.*)\1(?:\s+#.*)?$~s', $value, $match) === 1) {
            return $match[2];
        }

        return $value[0] === '"' || $value[0] === "'" ? $value : trim((string) preg_replace('~\s+#.*$~', '', $value));
    }
    /**
     * The first of the ascending `$lines` at or after `$cursor`, else the first overall, or `null` when empty.
     *
     * @param list<int> $lines
     */
    private static function pick(array $lines, int $cursor): ?int
    {
        $low = 0;
        $high = count($lines);
        while ($low < $high) {
            $mid = intdiv($low + $high, 2);
            if ($lines[$mid] < $cursor) {
                $low = $mid + 1;
            } else {
                $high = $mid;
            }
        }

        return $lines[$low] ?? $lines[0] ?? null;
    }
}
