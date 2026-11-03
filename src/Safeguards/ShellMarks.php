<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * The marks {@see CiCommands} appends to the text of a command, and how {@see ShellSegments} reads them (no upstream file).
 * A mark is a control character no command contains; the marks are always at the very end of the text:
 *
 * - {@see self::NO_PIPEFAIL}: the shell has no `pipefail`, a pipeline exits with its last command;
 * - {@see self::IGNORED}: the command follows a `set +e` and nothing passes its status on to an `exit`;
 * - {@see self::NOT_LAST}: the shell goes on after a failed command (PowerShell, `cmd`, a POSIX shell without `-e`), the command is
 *   not the last of its value, and nothing passes its status on to an `exit`; it cannot fail the build either;
 * - {@see self::only()}: only the pipe position `n` is read (`${PIPESTATUS[n]}`), the other commands of the pipeline are lost;
 * - {@see self::OFF}: the line is the last of its value in a shell that has errexit off (Travis, a `set +e` before it): its status is the
 *   status of its last command, so every command of it but the last is lost;
 * - {@see self::FUNCTION}: the command is in the body of a function; a body runs where the function is called, which is not followed, so
 *   nothing in it is credited ({@see ScriptFlow});
 * - {@see self::DEAD}: the command never runs (after an `exit`, in a branch a constant test skips), or is not the command it looks like
 *   (a function or an alias of the same name), or follows a `trap` that exits ({@see ScriptFlow});
 * - {@see self::NESTED}: the command starts inside a group, a block or a function body, so a `set` in it does not turn the options of
 *   the shell on;
 * - {@see self::OUTSIDE}: the script the command is in is outside the shapes the credit grammar verifies, or the command is a copy of a
 *   kind of check that has another copy that is not credited ({@see CreditGrammar}, round 20): nothing in it is credited.
 */
final class ShellMarks
{
    public const NO_PIPEFAIL = "\x02";
    public const IGNORED = "\x03";
    public const NOT_LAST = "\x04";
    /** The command is not the last of its value: its `&&` lists are lost unless they exit, as the status of the step is the last command's. */
    public const MID = "\x05";
    /** The command is the last of its value: its last `&&` list is the status of the step, the lists before it are lost. */
    public const LAST = "\x07";
    /** The command is inside a compound that is a member of a list or a pipe (`fi || true`, `) | tee`): errexit is ignored for everything in it. */
    public const CONTEXT = "\x08";
    /** The condition of the `if` on the line is propagated: the branch taken on failure exits with a number ({@see ExitStatus}). */
    public const COND_OK = "\x06";
    /** The line is the last of its value and the shell has errexit off at its start: its commands before the last are lost. */
    public const OFF = "\x01";
    /** The command is in the body of a function: a call is not followed, so it is not credited. */
    public const FUNCTION = "\x0e";
    /** The command never runs, or is not the command it looks like: it is not credited. */
    public const DEAD = "\x0f";
    /** The command starts inside a group, a block or a function body. */
    public const NESTED = "\x7f";
    /** The command is in a script outside the credit grammar, or is a copy of a kind of check a copy of which is outside it: it is not credited. */
    public const OUTSIDE = "\x1f";
    /** The bits of the flags {@see self::split()} returns. */
    public const FLAG_MID = 1;
    public const FLAG_LAST = 4;
    public const FLAG_COND_OK = 2;
    public const FLAG_OFF = 8;
    public const FLAG_NESTED = 16;
    /** The marks that say the command cannot fail the build. */
    private const IGNORING = self::IGNORED . self::NOT_LAST . self::CONTEXT . self::FUNCTION . self::DEAD . self::OUTSIDE;
    /** The flag each mark that is no mark of a pipe position gives. */
    private const FLAG_OF = [
        self::MID => self::FLAG_MID,
        self::LAST => self::FLAG_LAST,
        self::COND_OK => self::FLAG_COND_OK,
        self::OFF => self::FLAG_OFF,
        self::NESTED => self::FLAG_NESTED,
    ];
    /** The first character of the marks for a pipe position; position `n` is `chr(0x10 + n)`. */
    private const ONLY_BASE = 0x10;
    /** The highest pipe position a mark can carry (the code point above it is {@see self::OUTSIDE}). */
    public const MAX_POSITION = 14;
    /** The characters the marks are made of; a linear `rtrim` strips them (a regular expression anchored at the end is quadratic on a run of them). */
    private const TAIL = "\x01\x02\x03\x04\x05\x06\x07\x08\x0e\x0f\x7f\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1a\x1b\x1c\x1d\x1e\x1f";

    /**
     * The mark for the pipe position `$position` (`0` to {@see self::MAX_POSITION}; a higher position never gets here, the status
     * analysis drops it). The clamp keeps the code point in `0x10..0x1e`, below {@see self::OUTSIDE}.
     */
    public static function only(int $position): string
    {
        return chr(self::ONLY_BASE + max(0, min($position, self::MAX_POSITION)));
    }

    /** `$command` without its marks. */
    public static function plain(string $command): string
    {
        return rtrim($command, self::TAIL);
    }

    /**
     * @return array{0: string, 1: bool, 2: bool, 3: int|null, 4: int} the text without marks, whether the shell has `pipefail`, whether the
     *         command is ignored (cannot fail the build), the only pipe position that counts (`null`: all), and the flags
     *         ({@see self::FLAG_MID}, {@see self::FLAG_LAST}, {@see self::FLAG_COND_OK}, {@see self::FLAG_OFF}, {@see self::FLAG_NESTED})
     */
    public static function split(string $command): array
    {
        $plain = self::plain($command);
        $marks = substr($command, strlen($plain));
        $only = null;
        for ($i = 0, $length = strlen($marks); $i < $length; $i++) {
            if (ord($marks[$i]) >= self::ONLY_BASE && $marks[$i] !== self::OUTSIDE) {
                $only = ord($marks[$i]) - self::ONLY_BASE;
            }
        }

        $flags = 0;
        foreach (self::FLAG_OF as $mark => $flag) {
            $flags |= str_contains($marks, (string) $mark) ? $flag : 0;
        }

        return [$plain, !str_contains($marks, self::NO_PIPEFAIL), strpbrk($marks, self::IGNORING) !== false, $only, $flags];
    }
}
