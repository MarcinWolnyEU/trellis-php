<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * What the `set` commands of a command line do to the options of the shell (`errexit`, `pipefail`; no upstream file).
 *
 * The rule is asymmetric, because a verdict may only go down. An option that **turns off** (`set +e`, `set +o pipefail`, `set +eo
 * pipefail`) counts wherever it is written before the command: in a group, a function, a branch, behind `&&` or `||`, in a pipeline.
 * An option that **turns on** (`set -e`, `set -o errexit`, `set -o pipefail`, `set -euo pipefail`) counts only when the `set` is a plain
 * simple command of the top level of the script, that runs for sure and in the shell itself: not in a `( … )`, `{ … }`, function, `if`,
 * loop or `case`, not on the right of `&&` or `||`, not a stage of a pipeline, not in the background, and not on a line that starts
 * inside one of those ({@see ShellMarks::FLAG_NESTED}).
 *
 * The words of `set` are any sequence of `-letters`, `+letters`, `-o name` and `+o name` (`set -e -o pipefail`, `set -euxo pipefail`,
 * `set +eo pipefail`); `-e` and `-o errexit` are the same option. A word that is neither (`--`, a positional parameter) ends the options.
 */
final class SetOptions
{
    /** The longest `set` command read: more words than a script has options. */
    private const MAX_SET_WORDS = 64;
    private const SET_RE = '~^(?:(?:then|do|else)\s+)*(?:!\s+)?set(?:\s|$)~';

    /**
     * The effect of each `set` segment of a line.
     *
     * @param list<array{text: string, op: string}> $segments
     * @param bool $nested the line starts inside a group, a block or a function body
     * @return array<int, array{pipefail: bool|null, errexit: bool|null}> by segment index; only the segments that are a `set`
     */
    public static function effects(array $segments, bool $nested): array
    {
        $found = [];
        $depth = 0;
        $cases = 0;
        $previous = '';
        $background = self::background($segments);
        foreach ($segments as $i => $segment) {
            $text = $segment['text'];
            if (self::isSet($text)) {
                $top = !$nested && $depth === 0 && $cases === 0 && !$background[$i] && self::alone($previous, $segment['op']) && preg_match('~^set(?:\s|$)~', $text) === 1;
                $found[$i] = ['pipefail' => self::read($text, 'pipefail', $top), 'errexit' => self::read($text, 'errexit', $top)];
            }
            $depth = self::depth($depth, $text);
            $cases = self::cases($cases, $text);
            $previous = $segment['op'];
        }

        return $found;
    }

    /**
     * For each segment, whether its and-or list runs in the background (it ends with `&`): `set -o pipefail || x &` is a subshell's.
     *
     * @param list<array{text: string, op: string}> $segments
     * @return array<int, bool>
     */
    private static function background(array $segments): array
    {
        $found = [];
        for ($i = count($segments) - 1; $i >= 0; $i--) {
            $op = $segments[$i]['op'];
            $found[$i] = $op === '&' || (in_array($op, ['&&', '||', '|'], true) && ($found[$i + 1] ?? false));
        }

        return $found;
    }

    /** The depth of the groups open after the segment `$text` (a closer leaves one, an opener enters one). */
    private static function depth(int $depth, string $text): int
    {
        return ShellLexer::closes($text) ? max(0, $depth - 1) : $depth + (ShellLexer::opens($text) ? 1 : 0);
    }

    private static function isSet(string $text): bool
    {
        return str_contains($text, 'set') && preg_match(self::SET_RE, $text) === 1;
    }

    /** Whether a command is neither on the right of `&&` or `||` or a stage of a pipeline (`$before`: the operator before it, `$after`: the one after). */
    private static function alone(string $before, string $after): bool
    {
        return !in_array($before, ['&&', '||', '|'], true) && !in_array($after, ['|', '&'], true);
    }

    /** The number of `case` blocks open after the segment `$text`. */
    private static function cases(int $open, string $text): int
    {
        $opens = preg_match('~^(?:(?:then|do|else)\s+)*case\s~', $text) === 1 ? 1 : 0;

        return max(0, $open + $opens - (preg_match('~^esac(?:\s|$)~', $text) === 1 ? 1 : 0));
    }

    /**
     * What the `set` commands of the line `$text` do to `$option` as a whole: the last one that names it decides.
     *
     * @return bool|null `true` it turns the option on, `false` off, `null` nothing
     */
    public static function option(string $text, string $option, bool $nested = false): ?bool
    {
        if (!str_contains($text, 'set')) {
            return null;
        }
        $result = null;
        foreach (self::effects(ShellLexer::segments($text), $nested) as $effect) {
            $result = $effect[$option] ?? $result;
        }

        return $result;
    }

    /**
     * What the one `set` command `$text` does to `$option`; `$top`: a turn on counts (see the class).
     */
    private static function read(string $text, string $option, bool $top): ?bool
    {
        $words = preg_split('~\s+~', trim((string) preg_replace(self::SET_RE, 'set ', $text, 1)), self::MAX_SET_WORDS + 1) ?: [];
        $result = null;
        for ($i = 1, $count = min(count($words), self::MAX_SET_WORDS); $i < $count; $i++) {
            if (preg_match('~^([-+])([a-zA-Z]+)$~', $words[$i], $m) !== 1) {
                break;
            }
            foreach (str_split($m[2]) as $letter) {
                $name = self::named($letter, $words, $i);
                $result = $name === $option && ($m[1] === '+' || $top) ? $m[1] === '-' : $result;
            }
        }

        return $result;
    }

    /**
     * The option a letter of a word of `set` names: `-e` is `errexit`, `-o` takes the next word (`$i` moves to it).
     *
     * @param list<string> $words
     */
    private static function named(string $letter, array $words, int &$i): string
    {
        return $letter === 'o' ? ($words[++$i] ?? '') : ($letter === 'e' ? 'errexit' : '');
    }
}
