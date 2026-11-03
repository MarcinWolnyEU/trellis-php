<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * The quote-aware scanner under {@see ShellSegments} (no upstream file).
 *
 * `segments()` splits a command on `&&`, `||`, `;`, `;;`, `|`, `&`, newlines
 * and parentheses **outside quotes**, and reads shell syntax that is not a
 * command:
 *
 * - comments (a `#` at a word start, outside quotes) are dropped and a
 *   backslash-newline joins lines;
 * - redirects (`2>&1`, `&>f`) stay inside their segment;
 * - command and process substitutions (`$(…)`, backticks, `<(…)`, `>(…)`), `${{ … }}` expressions and array
 *   assignments (`TOOLS=(phpunit psalm)`) are one opaque word, never read;
 * - a `case` arm head at the start of a line (`phpunit)`, `psalm|phan)`) is
 *   dropped and a function header (`phpunit() {`) is not a command;
 * - `(` and `)` are kept as group markers, so a mask on a group applies to
 *   all of it; `{ cmd` is split into `{` and `cmd`, and the opener of a function body (`f() {`, `f()` and `{` on the next line,
 *   `f() ( … )`, `function f {`) carries the name of the function as `fn`, the only trace of the dropped header ({@see ScriptFlow}).
 *
 * `tokens()` splits one segment into words on whitespace outside quotes and
 * opaque words, with each word's raw text and offsets. Nothing is expanded or
 * evaluated, and malformed input (an open quote) simply runs to the end.
 */
final class ShellLexer
{
    private const ARM_HEAD_RE = '~\G[^\s()|;&]+(?:\|[^\s()|;&]+)*\)~';

    private string $buffer = '';
    private int $pos = 0;
    private bool $lineStart = true;
    /** The name of a function whose header was read and whose body has not opened yet. */
    private ?string $function = null;
    /** @var list<array{text: string, op: string, fn?: string}> */
    private array $segments = [];

    private function __construct(private readonly string $text) {}

    /**
     * @return list<array{text: string, op: string, fn?: string}> each segment and the operator that ends it (`''` at the end); `(` and `)` are
     *         group markers; `fn` is the name of the function an opener starts the body of
     */
    public static function segments(string $command): array
    {
        $lexer = new self($command);
        $length = strlen($command);
        while ($lexer->pos < $length) {
            $lexer->step();
        }
        $lexer->flush('');

        return $lexer->segments;
    }

    /**
     * Whether a segment opens a group that a later segment closes: `(`, `{` (the lexer splits `{ cmd` into `{` and `cmd`), or the head of a block (`if …`, `for …`, `while …`,
     * `until …`) that `fi` or `done` closes, after the keywords that may precede it (`then if …`). The `case` block is not paired: its arm
     * heads (`a)`) are read as `)` markers.
     */
    public static function opens(string $text): bool
    {
        return preg_match('~^(?:(?:then|do|else)\s+)*(?:\(|\{(?:\s|$))~', $text) === 1 || self::opensBlock($text);
    }

    /** Whether a segment is the head of an `if`, `for`, `while` or `until` block, whose first command is its test (`if ! check`). */
    public static function opensBlock(string $text): bool
    {
        return preg_match('~^(?:(?:then|do|else)\s+)*(?:!\s+)?(?:if|for|while|until)\s~', $text) === 1;
    }

    /** Whether a segment closes a group or block: `)`, `}`, `} …`, `fi …`, `done …` (see {@see self::opens()}). */
    public static function closes(string $text): bool
    {
        return preg_match('~^(?:\)|\}(?:\s|$)|(?:fi|done)(?:\s|$))~', $text) === 1;
    }

    /**
     * @return list<array{text: string, start: int, end: int}>
     */
    public static function tokens(string $segment): array
    {
        $tokens = [];
        $length = strlen($segment);
        $i = 0;
        while ($i < $length) {
            if (ctype_space($segment[$i])) {
                $i++;
                continue;
            }
            $start = $i;
            $i = self::wordEnd($segment, $i);
            $tokens[] = ['text' => substr($segment, $start, $i - $start), 'start' => $start, 'end' => $i];
        }

        return $tokens;
    }

    private function step(): void
    {
        $c = $this->text[$this->pos];
        if ($this->lineStart && $this->buffer === '' && $this->skipLineStart($c)) {
            return;
        }
        if (!$this->takeOpaque() && !$this->takeEscape($c) && !$this->takeComment($c)) {
            $this->operatorOrChar($c);
        }
    }

    /** Append a quote, substitution or expression to the buffer whole. */
    private function takeOpaque(): bool
    {
        $end = self::opaqueEnd($this->text, $this->pos) ?? $this->arrayAssignmentEnd() ?? $this->arithmeticEnd();
        if ($end === null) {
            return false;
        }
        $this->buffer .= substr($this->text, $this->pos, $end - $this->pos);
        $this->pos = $end;

        return true;
    }

    /** `(( rc &= 0 ))` at the start of a statement: an arithmetic command is one opaque word (its `&`, `|` and `<` are operators of the expression). */
    private function arithmeticEnd(): ?int
    {
        if ($this->buffer !== '' || substr($this->text, $this->pos, 2) !== '((') {
            return null;
        }
        $end = self::parenEnd($this->text, $this->pos + 1);

        return $end <= strlen($this->text) && substr($this->text, $end - 2, 2) === '))' ? $end : null;
    }

    /** `NAME=(a b)`: an array assignment is one opaque word, not a group of commands. */
    private function arrayAssignmentEnd(): ?int
    {
        if ($this->text[$this->pos] !== '(' || !str_ends_with($this->buffer, '=')) {
            return null;
        }

        return self::parenEnd($this->text, $this->pos + 1);
    }

    private function takeEscape(string $c): bool
    {
        if ($c !== '\\') {
            return false;
        }
        $next = $this->text[$this->pos + 1] ?? '';
        $this->buffer .= $next === "\n" ? ' ' : '\\' . $next;
        $this->pos += 2;

        return true;
    }

    /** A `#` at a word start drops the rest of the line. */
    private function takeComment(string $c): bool
    {
        if ($c !== '#' || ($this->buffer !== '' && !ctype_space(substr($this->buffer, -1)))) {
            return false;
        }
        $newline = strpos($this->text, "\n", $this->pos);
        $this->pos = $newline === false ? strlen($this->text) : $newline;

        return true;
    }
    /** At a line start: skip blanks and a `case` arm head; true when the character was consumed. */
    private function skipLineStart(string $c): bool
    {
        if ($c === ' ' || $c === "\t") {
            $this->pos++;

            return true;
        }
        $this->lineStart = false;
        if (preg_match(self::ARM_HEAD_RE, $this->text, $match, 0, $this->pos) === 1) {
            $this->pos += strlen($match[0]);

            return true;
        }

        return false;
    }

    private function operatorOrChar(string $c): void
    {
        $op = self::operatorAt($this->text, $this->pos);
        if ($op === null) {
            $this->buffer .= $c;
            $this->pos++;
            $this->lineStart = false;

            return;
        }
        if ($op === '(' && $this->emptyParens()) {
            return;
        }
        $this->flush($op);
        $this->pos += strlen($op);
        if ($op === '(' || $op === ')') {
            $this->segments[] = ['text' => $op, 'op' => ''] + $this->body($op);
        }
        $this->lineStart = $op === "\n" || $op === ';;';
    }

    /** `name()`: a function header. Drops a single-word name and the parentheses; true when consumed. */
    private function emptyParens(): bool
    {
        if (preg_match('~\G\(\s*\)~', $this->text, $match, 0, $this->pos) !== 1) {
            return false;
        }
        $this->pos += strlen($match[0]);
        if (!str_contains(trim($this->buffer), ' ')) {
            $this->function = trim($this->buffer) === '' ? null : trim($this->buffer);
            $this->buffer = '';
        }

        return true;
    }

    /**
     * The `fn` of an opener that follows a function header: the pending name when the body opens with `(` or `{`, which ends the wait.
     *
     * @return array{fn?: string}
     */
    private function body(string $text): array
    {
        $name = $this->function;
        $this->function = null;

        return $name !== null && ($text === '(' || str_starts_with($text, '{')) ? ['fn' => $name] : [];
    }

    /** End the buffered segment with `$op`; an operator that follows a `)` marker belongs to it. */
    private function flush(string $op): void
    {
        $last = count($this->segments) - 1;
        $text = trim($this->buffer);
        if ($text !== '') {
            // `{ cmd`: the brace is a group marker of its own, as `{` before a newline is (so `{ if x; then y; fi; }` closes twice)
            if (preg_match('~^function\s+([\w:.-]+)(?:\s*\(\s*\))?\s*\{(?:\s+(.*))?$~s', $text, $m) === 1) {
                // `function f { cmd`: the opener of the body of `f`
                $this->function = $m[1];
                $text = trim('{ ' . ($m[2] ?? ''));
            }
            if (preg_match('~^!\s+(\{\s+\S.*)$~s', $text, $negated) === 1) {
                // `! { cmd`: the negation, then the group
                $this->segments[] = ['text' => '!', 'op' => ''];
                $text = $negated[1];
            }
            if (preg_match('~^\{\s+\S~', $text) === 1) {
                $this->segments[] = ['text' => '{', 'op' => ''] + $this->body('{');
                $text = ltrim(substr($text, 1));
            }
            $this->segments[] = ['text' => $text, 'op' => $op] + $this->body($text);
        } elseif ($op !== '' && $last >= 0 && $this->segments[$last] === ['text' => ')', 'op' => '']) {
            $this->segments[$last]['op'] = $op;
        }
        $this->buffer = '';
    }

    /** The separator at `$at`, or `null` (a redirect `>&` / `&>` is not one). */
    private static function operatorAt(string $text, int $at): ?string
    {
        $c = $text[$at];
        $pair = substr($text, $at, 2);
        if ($pair === '&&' || $pair === '||' || $pair === ';;') {
            return $pair;
        }
        if ($c === '&') {
            return self::isRedirect($text, $at) ? null : '&';
        }

        return in_array($c, [';', '|', "\n", '(', ')'], true) ? $c : null;
    }

    /** True for the `&` of `>&2`, `<&3` and `&>file`. */
    private static function isRedirect(string $text, int $at): bool
    {
        return in_array($text[$at - 1] ?? '', ['>', '<'], true) || ($text[$at + 1] ?? '') === '>';
    }

    /**
     * The offset just past the unit opening at `$at` that is read as one piece (a quoted string, a
     * `$(…)` or backtick substitution, a `${{ … }}` expression), or `null` when none opens here.
     */
    private static function opaqueEnd(string $text, int $at): ?int
    {
        $c = $text[$at];
        $pair = substr($text, $at, 2);

        return match (true) {
            $c === '"' || $c === "'" => self::quoteEnd($text, $at),
            $c === '`' => self::closeEnd($text, $at + 1, '`'),
            $pair === '$(' || $pair === '<(' || $pair === '>(' => self::parenEnd($text, $at + 2),
            substr($text, $at, 3) === '${{' => self::closeEnd($text, $at + 3, '}}'),
            default => null,
        };
    }

    /** The offset just past the quoted string opening at `$at` (end of text when unterminated). */
    private static function quoteEnd(string $text, int $at): int
    {
        $quote = $text[$at];
        $length = strlen($text);
        for ($i = $at + 1; $i < $length; $i++) {
            if ($text[$i] === '\\' && $quote === '"') {
                $i++;
            } elseif ($text[$i] === $quote) {
                return $i + 1;
            }
        }

        return $length;
    }

    /** The offset just past `$close`, searching from `$from` (end of text when absent). */
    private static function closeEnd(string $text, int $from, string $close): int
    {
        $found = strpos($text, $close, $from);

        return $found === false ? strlen($text) : $found + strlen($close);
    }

    /** The offset just past the `)` closing a `$(` whose body starts at `$from` (nested parentheses and quotes balanced). */
    private static function parenEnd(string $text, int $from): int
    {
        $depth = 1;
        $length = strlen($text);
        for ($i = $from; $i < $length; $i++) {
            $c = $text[$i];
            if ($c === '"' || $c === "'") {
                $i = self::quoteEnd($text, $i) - 1;
            } elseif ($c === '(') {
                $depth++;
            } elseif ($c === ')' && --$depth === 0) {
                return $i + 1;
            }
        }

        return $length;
    }

    /** The offset just past the word starting at `$at`. */
    private static function wordEnd(string $segment, int $at): int
    {
        $length = strlen($segment);
        $i = $at;
        while ($i < $length && !ctype_space($segment[$i])) {
            $opaque = self::opaqueEnd($segment, $i);
            $i = $opaque ?? $i + ($segment[$i] === '\\' ? 2 : 1);
        }

        return min($i, $length);
    }
}
