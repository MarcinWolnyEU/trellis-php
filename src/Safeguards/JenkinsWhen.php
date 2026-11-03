<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * The `when { }` of a declarative Jenkins stage, and the `input` a pipeline waits for (no upstream file; round 24), for {@see JenkinsBlocks}. Round 20
 * took the credit of a file with a `when { expression { … } }` or a `when { not { … } }` and credited every other `when`: `when { environment name: 'X',
 * value: 'Y' }` over `environment { X = 'Z' }` and `when { equals expected: 1, actual: 2 }` never run their stage.
 *
 * A `when` is credited only as **one guard on the run** (Pipeline Syntax, "when"): one of `branch`, `tag`, `buildingTag`, `changeRequest`, `changeset`,
 * `changelog`, `triggeredBy`, or an `environment name:, value:` of a variable the file does not set, or an `anyOf { }` of such guards; beside it only
 * `beforeAgent`, `beforeInput` and `beforeOptions`. Two conditions together (Jenkins asks for all of them: `branch 'a'` with `branch 'b'`), `allOf`,
 * `not`, `equals`, `expression`, and an `environment` over a variable of an `environment { }` or a `withEnv` of the file (the stage's own block is read
 * after its `when`, the pipeline's before: which value the condition sees is not followed) cost the credit of the stage.
 *
 * An `input` (the directive of a stage, or the step) stops the pipeline until a person answers: what stands after it in the file does not run by itself.
 *
 * @phpstan-type Token array{type: string, text: string, line: int, endLine: int, first: bool, triple: bool}
 */
final class JenkinsWhen
{
    private const GUARDS = ['branch' => 1, 'tag' => 1, 'buildingTag' => 1, 'changeRequest' => 1, 'changeset' => 1, 'changelog' => 1, 'triggeredBy' => 1, 'environment' => 1];
    /** The words beside a condition that are none: the order of the evaluation, and their values. */
    private const FLAGS = ['beforeAgent' => 1, 'beforeInput' => 1, 'beforeOptions' => 1, 'true' => 1, 'false' => 1];
    public const WHY = 'its when { } is not one guard on the run (branch, tag, changeset, an environment variable the file does not set, or anyOf of these), or its matrix has excludes';
    public const INPUT = 'the pipeline waits for an input before it';

    /**
     * The stages whose `when` is not credited: the index of the `{` that opens each of them.
     *
     * @param list<Token> $tokens
     * @param array<int, int> $braces the index of each `{` and of the `}` that closes it
     * @param array<string, mixed> $names the variables the file sets, by name (`*`: any name)
     * @return array<int, true>
     */
    public static function stages(array $tokens, array $braces, array $names): array
    {
        $bad = [];
        $open = [];
        foreach ($tokens as $i => $token) {
            if ($token['type'] !== 'punct') {
                continue;
            }
            if ($token['text'] === '}') {
                array_pop($open);
            } elseif ($token['text'] === '{') {
                $outer = end($open);
                if ($outer !== false && self::skips($tokens, $i, $braces[$i] ?? $i, $names)) {
                    $bad[$outer] = true;
                }
                $open[] = $i;
            }
        }

        return $bad;
    }

    /**
     * Whether the block that opens at `$i` may keep the block around it from running: a `when` that is not one guard, or the `excludes` of a matrix
     * ("The matrix cells that match all the values from an `exclude` combination are removed from the matrix": which cells are left is not followed).
     *
     * @param list<Token> $tokens
     * @param array<string, mixed> $names
     */
    private static function skips(array $tokens, int $i, int $close, array $names): bool
    {
        $label = self::text($tokens, $i - 1);

        return $label === 'excludes' || ($label === 'when' && !self::guard($tokens, $i + 1, $close, $names));
    }

    /**
     * The text of the token at `$i`, or `''` outside the list.
     *
     * @param list<Token> $tokens
     */
    private static function text(array $tokens, int $i): string
    {
        return $tokens[$i]['text'] ?? '';
    }

    /**
     * Whether the token at `$i` is a word of its own: an identifier that is no member of something (`x.branch`) and no name of an argument (`name:`).
     *
     * @param list<Token> $tokens
     */
    private static function isWord(array $tokens, int $i): bool
    {
        return $tokens[$i]['type'] === 'ident' && self::text($tokens, $i - 1) !== '.' && self::text($tokens, $i + 1) !== ':';
    }

    /**
     * Whether the tokens of a `when` block, from `$from` up to `$to`, are one guard on the run.
     *
     * @param list<Token> $tokens
     * @param array<string, mixed> $names
     */
    private static function guard(array $tokens, int $from, int $to, array $names): bool
    {
        $counts = [0, 0];
        $depth = 0;
        for ($i = $from; $i < $to; $i++) {
            $text = $tokens[$i]['text'];
            $depth += $tokens[$i]['type'] === 'punct' ? (['{' => 1, '}' => -1][$text] ?? 0) : 0;
            if (!self::isWord($tokens, $i)) {
                continue;
            }
            if (self::refused($text, $depth, $counts[0]) || ($text === 'environment' && self::ofFile($tokens, $i, $to, $names))) {
                return false;
            }
            $counts[$depth] += (int) !isset(self::FLAGS[$text]);
        }

        return $counts[0] === 1 && $depth === 0;
    }

    /**
     * Whether a word of a `when` block is none the reading credits where it stands: a word that is neither a guard nor a flag (`allOf`, `not`, `equals`,
     * `expression`, a condition of a plugin), a second condition beside the first, an `anyOf` inside an `anyOf`, and anything more than one block deep.
     */
    private static function refused(string $text, int $depth, int $conditions): bool
    {
        if (isset(self::FLAGS[$text])) {
            return false;
        }

        return $depth > 1 || ($depth === 0 && $conditions > 0) || !($depth === 0 && $text === 'anyOf' || isset(self::GUARDS[$text]));
    }

    /**
     * Whether the `environment name: 'X', …` at `$at` names a variable the file sets, or names none that is read.
     *
     * @param list<Token> $tokens
     * @param array<string, mixed> $names
     */
    private static function ofFile(array $tokens, int $at, int $to, array $names): bool
    {
        for ($i = $at + 1; $i < min($to, $at + 8); $i++) {
            if ($tokens[$i]['text'] === 'name' && ($tokens[$i + 1]['text'] ?? '') === ':' && ($tokens[$i + 2]['type'] ?? '') === 'string') {
                return isset($names['*']) || array_key_exists($tokens[$i + 2]['text'], $names);
            }
        }

        return true;
    }

    /**
     * Whether the token at `$i` is an `input`: the directive of a stage (`input { … }`) or the step (`input 'Go on?'`, `input(message: …)`,
     * `input message: …`), and not a word of something else.
     *
     * @param list<Token> $tokens
     */
    public static function isInput(array $tokens, int $i): bool
    {
        $next = $tokens[$i + 1] ?? null;
        if ($tokens[$i]['text'] !== 'input' || $tokens[$i]['type'] !== 'ident' || $next === null || in_array(self::text($tokens, $i - 1), ['.', 'def'], true)) {
            return false;
        }

        return in_array($next['text'], ['{', '('], true) || ($next['line'] === $tokens[$i]['line'] && ($next['type'] === 'string' || self::text($tokens, $i + 2) === ':'));
    }
}
