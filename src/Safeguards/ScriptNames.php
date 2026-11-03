<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * The names a value defines as functions, and which statements call them (no upstream file). A function that has the name of a command
 * (`phpstan() { :; }`, `composer() { … }`) replaces that command wherever the bare name is run, and a call of one may assign any variable
 * ({@see StatusEvents}); neither can be told from the text of the call alone, so a call of a name the value defines is not read as the
 * command it looks like ({@see ScriptFlow}).
 *
 * The definitions are found with two regular expressions over the text of the commands, without lexing them: `name()` and `function name`
 * (a name may hold `/`, bash allows it). A name defined by `eval`, `source` or a heredoc is not found: a false negative never lost, since
 * the commands that call it read as they look, as they did before.
 */
final class ScriptNames
{
    /** The most names kept: a value with more definitions is not read for them (the commands then read as they look). */
    private const MAX_NAMES = 512;
    private const DEFINITION_RE = '~(?:^|[\s;&|({])(?:function\s+([\w:./-]+)|([\w:./-]+)\s*\(\s*\))~';
    /** The command word of a statement: after the keywords of a compound, `!`, and assignments. */
    private const CALLEE_RE = '~^(?:(?:if|elif|while|until|then|do|else)\s+)*(?:!\s+)?(?:[A-Za-z_]\w*=\S*\s+)*([\w:./-]+)(?:\s|$)~';

    /** Whether a text may define a function (`f() {`, `function f`). */
    public static function defines(string $text): bool
    {
        return preg_match('~[\w:.-]\s*\(\s*\)|(?:^|[\s;&|({])function\s~', $text) === 1;
    }

    /**
     * @param list<string> $commands the logical commands of one value
     * @return array<string, true> the base names of the functions it defines
     */
    public static function functions(array $commands): array
    {
        $names = [];
        foreach ($commands as $text) {
            if (!str_contains($text, '(') && !str_contains($text, 'function')) {
                continue;
            }
            if (preg_match_all(self::DEFINITION_RE, $text, $found, PREG_SET_ORDER) === false) {
                continue;
            }
            foreach ($found as $match) {
                $names[basename(($match[1] ?? '') !== '' ? $match[1] : ($match[2] ?? ''))] = true;
            }
            if (count($names) > self::MAX_NAMES) {
                return array_slice($names, 0, self::MAX_NAMES, true);
            }
        }
        unset($names['']);

        return $names;
    }

    /** The word a statement runs, or `null` when it starts with something that is not a word. */
    public static function callee(string $text): ?string
    {
        return preg_match(self::CALLEE_RE, $text, $m) === 1 ? $m[1] : null;
    }

    /**
     * Whether the statement `$text` runs a word that is the name of a function the value defines (its base name is compared, so that
     * `vendor/bin/phpstan` is replaced by a function `phpstan`: the safe reading).
     *
     * @param array<string, true> $names
     */
    public static function calls(string $text, array $names): bool
    {
        $callee = self::callee($text);

        return $callee !== null && isset($names[basename($callee)]);
    }
}
