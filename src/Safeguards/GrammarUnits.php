<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * The pipelines of a list, for {@see CreditGrammar} (no upstream file; round 20): whether the status of the check in one reaches the list, and
 * where in the pipe the check is. A pipeline is a list of stages; a stage is `['x' => text, 'ln' => n]`, a group or a subshell.
 */
final class GrammarUnits
{
    /**
     * Whether every check statement of the list is accepted and the pipelines that run one keep its status.
     *
     * @param array<string, mixed> $n
     */
    public static function checksOk(GrammarState $s, array $n): bool
    {
        foreach ($n['units'] as $unit) {
            if ($s->hasCheck($unit) && !self::unitOk($s, $unit)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a pipeline that runs a check is accepted: it keeps the status of the check, and every check statement in it is one.
     *
     * @param list<array<string, mixed>> $unit
     */
    public static function unitOk(GrammarState $s, array $unit): bool
    {
        if (!self::statusKept($s, $unit)) {
            return false;
        }
        foreach ($unit as $stage) {
            if (self::isCheck($s, $stage) && GrammarTools::verdict($s, $stage['x']) !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a pipeline keeps the status of its check: `pipefail` is on, or the check is the last stage (or the one before `cs2pr`, which fails
     * when the report it reads holds errors), or it is no pipeline. The stage before `cs2pr` is credited only in the directory the script starts in (round 22):
     * after a `cd`, or under a `working-directory`, the tool may not be there, and a check that is not found writes no report for `cs2pr` to fail on.
     *
     * @param list<array<string, mixed>> $unit
     */
    public static function statusKept(GrammarState $s, array $unit): bool
    {
        if ($s->pipefail || count($unit) === 1) {
            return true;
        }
        $last = count($unit) - 1;
        foreach ($unit as $i => $stage) {
            if (self::isCheck($s, $stage) && $i !== $last && !($i === $last - 1 && $s->cds === 0 && self::reporter($unit[$last]) && self::feedsPipe($stage))) {
                return false;
            }
        }

        return true;
    }

    /**
     * The place of the check in its pipeline, or a negative number when it is not the only one.
     *
     * @param list<array<string, mixed>> $unit
     */
    public static function checkPlace(GrammarState $s, array $unit): int
    {
        $place = -1;
        foreach ($unit as $i => $stage) {
            $place = self::isCheck($s, $stage) ? ($place === -1 ? $i : -2) : $place;
        }

        return $place;
    }

    /**
     * Whether every member of a list is one check statement.
     *
     * @param list<list<array<string, mixed>>> $units
     */
    public static function allChecks(GrammarState $s, array $units): bool
    {
        foreach ($units as $unit) {
            if (count($unit) !== 1 || !$s->hasCheck($unit)) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, mixed> $stage */
    private static function isCheck(GrammarState $s, array $stage): bool
    {
        return isset($stage['x']) && $s->kindsOf($stage['x'], $stage['ln']) !== [];
    }

    /**
     * Whether the output of the stage still goes down the pipe: its only redirections are those of the error stream (`2>&1`, `2>/dev/null`, `2> err.txt`); a
     * `>`, `>>`, `&>` or `>&` left anywhere in the text sends the report elsewhere, and `cs2pr` reads nothing and passes.
     *
     * @param array<string, mixed> $stage
     */
    private static function feedsPipe(array $stage): bool
    {
        $text = (string) preg_replace('~(?<![\w&>])2>&1|(?<![\w&>])2>>?\s*[^\s<>|&;]+~', '', (string) ($stage['x'] ?? ''));

        return !str_contains($text, '>');
    }

    /**
     * `cs2pr` fails the step when the report it reads holds errors, unless it is told to let them pass: `--graceful-warnings` (exit 0 for warnings only) and
     * `--errors-as-warnings` make it exit 0. It is the reporter of a check only with the options below and no other word: given a file, it reads the file and not the pipe.
     *
     * @param array<string, mixed> $stage
     */
    private static function reporter(array $stage): bool
    {
        // with a redirection it does not read the pipe either (`C | cs2pr < /dev/null` passes whatever the check reports)
        if (!isset($stage['x']) || preg_match('~^(?:\S*/)?cs2pr(?:\s|$)~', $stage['x']) !== 1 || strpbrk($stage['x'], '<>') !== false) {
            return false;
        }
        return array_diff(array_slice(GrammarCommands::words($stage['x']), 1), ['--colorize', '--prepend-filename', '--prepend-source', '--notices-as-warnings']) === [];
    }
}
