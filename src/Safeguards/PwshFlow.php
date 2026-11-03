<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * What PowerShell does not run, read from the lines of a value (no upstream file; the counterpart of {@see ScriptFlow} for a shell
 * that is not read with the bash lexer). Nothing is evaluated:
 *
 * - a `<# … #>` block comment is not code ({@see self::withoutBlockComments()}, applied to the text before it is split into lines);
 * - a statement at the top level (no brace open) that is `exit`, `return` or `throw` ends the script, and every line after it is
 *   {@see ScriptFlow::DEAD}; so is the rest of the line that has it in front of another statement (`exit 0; check`);
 * - the body of an `if ($false) { … }`, `elseif ($false)`, `while ($false)` (also `0` and `$null`) and `foreach ($x in @()) { … }` never
 *   runs, whatever line it is on.
 *
 * Braces are counted without reading quotes, as {@see StatusEvents} counts them: a line is read as the braces it has more of. Any other
 * condition is opaque and runs, as it did before.
 */
final class PwshFlow
{
    private const DEAD_OPENER_RE = '~^(?:(?:if|elseif|while)\s*\(\s*(?:\$false|\$null|0)\s*\)|(?:foreach|for)\s*\(\s*\$\w+\s+in\s+@\(\s*\)\s*\))~i';
    private const END_RE = '~^(?:exit|return|throw)\b~i';
    /** A condition that mentions a status (`$LASTEXITCODE`, `$?`, `-ne 0`, `-gt 0`): an exit in its block leaves after a failure. */
    private const STATUS_GUARD_RE = '~\$LASTEXITCODE|\$\?|-(?:ne|gt)\s+0\b~i';
    /** An `exit` that may leave with 0 (not `exit 1` to `exit 999`), and a `return`: `throw` always fails the step. */
    private const LEAVE_RE = '~(?<![\w$-])(?:exit(?!\s+[1-9]\d{0,2}\b)|return)\b~i';
    private const END_THEN_MORE_RE = '~^(?:exit|return|throw)\b[^;{}]*;\s*[^\s;]~i';

    /** @var list<bool> the braces open, each whether its body never runs */
    private array $frames = [];
    private int $deadCount = 0;
    private bool $ended = false;
    private bool $doubt = false;
    /** @var list<bool> the braces open, each whether its opener has a condition on a status */
    private array $guards = [];
    private int $guarded = 0;

    private function __construct() {}

    /**
     * @param list<string> $texts the logical commands of one value
     * @return array<int, int> the {@see ScriptFlow} flags of the commands that have any, by index
     */
    public static function scan(array $texts): array
    {
        $scan = new self();
        $flags = [];
        foreach ($texts as $k => $text) {
            $scan->line(trim($text)) && $flags[$k] = ScriptFlow::DEAD;
        }

        // round 19: a shape whose status is not followed credits nothing in the script
        return $scan->doubt ? array_fill(0, count($texts), ScriptFlow::DEAD) : $flags;
    }

    /** Reads a line; whether it never runs. */
    private function line(string $line): bool
    {
        // the braces a line starts by closing are closed before the line is read (`} else {` is in the `else`, not in the `if`)
        $leading = preg_match('~^\}+~', $line, $m) === 1 ? strlen($m[0]) : 0;
        $this->pop($leading);
        $body = ltrim($line, '} ');
        $opener = preg_match(self::DEAD_OPENER_RE, $body) === 1;
        $guard = preg_match(self::STATUS_GUARD_RE, $line) === 1;
        $this->doubt = $this->doubt || self::doubtful($line, $body, $this->frames !== [], $guard || $this->guarded > 0);
        $dead = $this->ended || $this->deadCount > 0 || $opener;
        if (!$dead && $this->frames === [] && preg_match(self::END_RE, $body) === 1) {
            $this->ended = true;
            $dead = preg_match(self::END_THEN_MORE_RE, $body) === 1;
        }
        $net = substr_count($line, '{') - (substr_count($line, '}') - $leading);
        $net < 0 ? $this->pop(-$net) : $this->push($net, $dead, $guard);

        return $dead;
    }

    /**
     * Whether the line has a shape whose status is not followed: an `exit`, `return` or `throw` anywhere but alone at the start of a
     * top-level line (in a block, after a `;`, in a pipeline, in a string: the reading is conservative), a backtick that continues the
     * line, or a pipe (`check | tee log` is a native pipeline on a Linux runner, which PowerShell reads as the status of its last command).
     */
    private static function doubtful(string $line, string $body, bool $inBlock, bool $guarded): bool
    {
        $words = preg_match_all(self::LEAVE_RE, $line);
        $first = preg_match(self::LEAVE_RE, $body, $m, 0) === 1 && str_starts_with($body, $m[0]) ? 1 : 0;
        $leaves = !$guarded && ($words > $first || ($inBlock && $words > 0));

        return $leaves || str_ends_with($line, '`') || preg_match('~(?<!\|)\|(?!\|)~', $line) === 1;
    }

    private function pop(int $count): void
    {
        for ($i = 0; $i < $count && $this->frames !== []; $i++) {
            $this->deadCount -= (int) array_pop($this->frames);
            $this->guarded -= (int) array_pop($this->guards);
        }
    }

    private function push(int $count, bool $dead, bool $guard): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->frames[] = $dead;
            $this->guards[] = $guard;
            $this->deadCount += (int) $dead;
            $this->guarded += (int) $guard;
        }
    }

    /**
     * `$text` without its `<# … #>` comments, outside quotes (a `#` line comment is read the way PowerShell does: at the start of a
     * word). The newlines of a comment stay, so that the lines keep their numbers. An unterminated comment runs to the end.
     */
    public static function withoutBlockComments(string $text): string
    {
        $out = '';
        $length = strlen($text);
        $quote = null;
        for ($i = 0; $i < $length;) {
            $step = $quote !== null ? self::insideQuote($text, $i, $quote) : self::outsideQuote($text, $i);
            $out .= $step[0];
            $quote = $step[1];
            $i += $step[2];
        }

        return $out;
    }

    /**
     * One step outside quotes at `$i`: a line comment is kept to the end of its line, a block comment becomes a space and its newlines,
     * anything else is one character (and may open a quote).
     *
     * @return array{0: string, 1: string|null, 2: int} the text taken, the quote after it, and how far to move
     */
    private static function outsideQuote(string $text, int $i): array
    {
        $c = $text[$i];
        if ($c === '#' && ($i === 0 || ctype_space($text[$i - 1]))) {
            return self::comment($text, $i, "\n", 0, false);
        }
        if ($c === '<' && ($text[$i + 1] ?? '') === '#') {
            return self::comment($text, $i, '#>', 2, true);
        }

        return [$c, $c === '"' || $c === "'" ? $c : null, 1];
    }

    /**
     * A comment from `$i` to `$close` (included `$skip` bytes of it): kept as it is for a line comment, a space and its newlines for a block.
     *
     * @return array{0: string, 1: null, 2: int}
     */
    private static function comment(string $text, int $i, string $close, int $skip, bool $block): array
    {
        $end = strpos($text, $close, $i + $skip);
        $comment = $end === false ? substr($text, $i) : substr($text, $i, $end + ($block ? strlen($close) : 0) - $i);

        return [$block ? ' ' . str_repeat("\n", substr_count($comment, "\n")) : $comment, null, strlen($comment)];
    }
    /**
     * One step inside a quote at `$i`: the text taken, the quote after it (`null` when it closed), and how far to move.
     *
     * @return array{0: string, 1: string|null, 2: int}
     */
    private static function insideQuote(string $text, int $i, string $quote): array
    {
        $c = $text[$i];
        if ($c === '`' && $quote === '"') {
            return [$c . ($text[$i + 1] ?? ''), $quote, 2];
        }
        if ($c === $quote && ($text[$i + 1] ?? '') === $quote) {
            return [$quote . $quote, $quote, 2];
        }

        return [$c, $c === $quote ? null : $quote, 1];
    }
}
