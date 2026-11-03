<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * The statements of a list that are not the check, for {@see CreditGrammar} (no upstream file; round 20): each must be a plain command, a failing exit,
 * a subshell or a group that ends in one. A word that ends, skips or rewrites the script puts the whole script outside the grammar; a check inside a
 * group or a subshell is not credited. What a list holds of checks is returned as kinds.
 */
final class GrammarStatements
{
    /**
     * Validate every part of a list and give the kinds of the checks in it. `$condition`: the list is the condition of an `if`, where a test is no statement.
     *
     * @param array<string, mixed> $n
     * @return array<string, true>
     */
    public static function checkParts(GrammarState $s, array $n, bool $condition = false): array
    {
        $kinds = [];
        $statement = !$condition && count($n['units']) === 1;
        foreach ($n['units'] as $unit) {
            foreach ($unit as $stage) {
                $kinds += isset($stage['g']) || isset($stage['s']) ? self::nested($s, $stage) : self::stage($s, $stage, count($unit) === 1, $statement && count($unit) === 1);
            }
        }

        return $kinds;
    }

    /**
     * @param array{x: string, ln: int} $stage
     * @return array<string, true> the kinds of the checks the stage runs
     */
    private static function stage(GrammarState $s, array $stage, bool $alone, bool $statement): array
    {
        $kinds = $s->kindsOf($stage['x'], $stage['ln']);
        if ($kinds !== []) {
            return self::check($s, $stage['x'], $kinds);
        }
        // a command that may run its arguments and has a check among them runs a copy of the check that nothing is known about
        $s->taint += GrammarTools::hiddenKinds($s, $stage['x']);
        $why = GrammarCommands::simple($stage['x'], $s->facts) ?: ($statement ? GrammarCommands::standalone($stage['x']) : '') ?: GrammarCommands::cdOut($stage['x']);
        self::exitAllowed($s, $stage['x'], $alone) || $why === '' || $s->fail($why . ':' . $stage['x']);
        // every `cd` counts, in the order the script is read: the tests and the `cd` after it are relative to another directory
        $s->noteCd($stage['x']);

        return [];
    }

    /**
     * A statement that runs a check: the kinds it runs. A statement that makes the whole script unreadable, or a tool the script writes (a check run by a path that
     * the script made is not the tool of the project), takes the check out.
     *
     * @param list<string> $kinds
     * @return array<string, true>
     */
    private static function check(GrammarState $s, string $text, array $kinds): array
    {
        GrammarTools::verdict($s, $text) === 'forbidden' && $s->fail('check:' . $text);
        GrammarTools::toolWritten($s, $text) && $s->taint += array_fill_keys($kinds, true);

        return array_fill_keys($kinds, true);
    }

    /** Whether the statement is an exit that leaves the script with a failure (or with the status a consumer reads). */
    private static function exitAllowed(GrammarState $s, string $text, bool $alone): bool
    {
        $name = GrammarCommands::exitVariable($text);

        return $alone && (GrammarCommands::failingExit($text) || ($name !== null && $name === $s->consumer));
    }

    /**
     * A group after `||` (plain commands and a failing exit last) or a subshell (plain commands; what they do stays in it). A check in either
     * is not credited.
     *
     * @param array<string, mixed> $stage
     * @return array<string, true>
     */
    private static function nested(GrammarState $s, array $stage): array
    {
        $subshell = isset($stage['s']);
        $body = $subshell ? $stage['s'] : $stage['g'];
        foreach ($body as $node) {
            $s->taint += $subshell ? self::subshellParts($s, $node) : self::checkParts($s, $node);
        }
        $end = GrammarState::loneText($body[count($body) - 1]);
        $subshell || ($end !== null && GrammarCommands::failingExit($end)) || $s->fail('group-end');

        return [];
    }

    /**
     * The kinds of the checks in a list of a subshell, whose commands are checked for the words that reach outside it only.
     *
     * @param array<string, mixed> $n
     * @return array<string, true>
     */
    private static function subshellParts(GrammarState $s, array $n): array
    {
        $kinds = [];
        foreach ($n['units'] as $unit) {
            foreach ($unit as $stage) {
                $kinds += isset($stage['x']) ? self::subshellStage($s, $stage) : self::nested($s, $stage);
            }
        }

        return $kinds;
    }

    /**
     * @param array{x: string, ln: int} $stage
     * @return array<string, true>
     */
    private static function subshellStage(GrammarState $s, array $stage): array
    {
        $kinds = $s->kindsOf($stage['x'], $stage['ln']);
        $kinds === [] && GrammarCommands::simple($stage['x'], $s->facts, true) !== '' && $s->fail('subshell:' . $stage['x']);

        return array_fill_keys($kinds, true) + ($kinds === [] ? GrammarTools::hiddenKinds($s, $stage['x']) : []);
    }
}
