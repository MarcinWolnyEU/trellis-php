<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * A small Groovy lexer for Jenkinsfiles (no upstream file; see
 * {@see JenkinsSteps}). It only separates what a line-based reader cannot:
 * comments (`//`, block comments), string literals (single, double, and the
 * triple-quoted multi-line forms, with escapes and `${…}` interpolations kept
 * as raw text) and identifiers. Nothing is evaluated and a Jenkinsfile is
 * never run. Reading is total: an unterminated string or comment ends at the
 * end of its line or file.
 *
 * Token: `{type: 'ident'|'string'|'punct', text, line, endLine, first, triple}`
 * — `line`/`endLine` are 1-based, `first` is true for the first token on its
 * line, and `triple` marks a `'''…'''` or `"""…"""` string. A string token's
 * `text` is its decoded content.
 */
final class GroovyTokens
{
    /** More tokens than this is not a Jenkinsfile worth reading; it also bounds memory. */
    public const MAX_TOKENS = 60_000;
    /** The longest `${…}` interpolation scanned; a longer one is treated as plain text. */
    private const MAX_INTERPOLATION = 256;
    /**
     * The bytes all the interpolation scans of a file may add up to, per byte of the file: a `${` that never closes costs
     * {@see self::MAX_INTERPOLATION} bytes of scanning, and a file of nothing but `${` would cost 128 times its size. A
     * file over the allowance is not read ({@see CiLimitError}); the real Jenkinsfiles use about one byte per byte.
     */
    private const INTERPOLATION_WORK_PER_BYTE = 16;
    private const INTERPOLATION_WORK_FLOOR = 65_536;

    /** @var list<array{type: string, text: string, line: int, endLine: int, first: bool, triple: bool}> */
    private array $tokens = [];
    private int $pos = 0;
    private int $line = 1;
    private bool $first = true;
    private int $scanned = 0;

    private function __construct(private readonly string $text) {}

    /**
     * @return list<array{type: string, text: string, line: int, endLine: int, first: bool, triple: bool}>
     */
    public static function tokenize(string $text): array
    {
        $lexer = new self($text);
        $length = strlen($text);
        while ($lexer->pos < $length) {
            if (!$lexer->skipTrivia()) {
                $lexer->readToken();
            }
        }

        return $lexer->tokens;
    }

    /** Skip a newline, blanks or a comment; false when a token starts here. */
    private function skipTrivia(): bool
    {
        $ch = $this->text[$this->pos];
        if ($ch === "\n") {
            $this->line++;
            $this->first = true;
            $this->pos++;

            return true;
        }
        if (preg_match('~\G(?:[ \t\r\f]+|//[^\n]*)~A', $this->text, $m, 0, $this->pos) === 1) {
            $this->pos += strlen($m[0]);

            return true;
        }
        if (substr($this->text, $this->pos, 2) === '/*') {
            $end = strpos($this->text, '*/', $this->pos + 2);
            $comment = $end === false ? substr($this->text, $this->pos) : substr($this->text, $this->pos, $end + 2 - $this->pos);
            $this->line += substr_count($comment, "\n");
            $this->pos += strlen($comment);

            return true;
        }

        return false;
    }

    private function readToken(): void
    {
        $ch = $this->text[$this->pos];
        if ($ch === '"' || $ch === "'") {
            $this->readString($ch);

            return;
        }
        $word = preg_match('~\G[A-Za-z_$][\w$]*~A', $this->text, $m, 0, $this->pos) === 1;
        $text = $word ? $m[0] : $ch;
        $this->push($word ? 'ident' : 'punct', $text, $this->line, false);
        $this->pos += strlen($text);
    }

    private function readString(string $quote): void
    {
        $triple = substr($this->text, $this->pos, 3) === str_repeat($quote, 3);
        $open = $triple ? 3 : 1;
        $start = $this->pos;
        $startLine = $this->line;
        $i = $start + $open;
        $length = strlen($this->text);
        $content = '';
        while ($i < $length) {
            if ($this->closesAt($i, $quote, $triple)) {
                $i += $open;
                break;
            }
            if ($this->text[$i] === "\n" && !$triple) {
                break;
            }
            [$chunk, $advance] = $this->step($i, $quote);
            $content .= $chunk;
            $i += $advance;
        }
        $this->line += substr_count($this->text, "\n", $start, $i - $start);
        $this->pos = $i;
        $this->push('string', $content, $startLine, $triple);
    }

    private function closesAt(int $i, string $quote, bool $triple): bool
    {
        return $triple ? substr($this->text, $i, 3) === str_repeat($quote, 3) : $this->text[$i] === $quote;
    }

    /**
     * The decoded text of the string element at `$i` and how many bytes it spans: an escape, a raw
     * `${…}` interpolation (double-quoted strings), or a plain character.
     *
     * @return array{0: string, 1: int}
     */
    private function step(int $i, string $quote): array
    {
        $ch = $this->text[$i];
        $next = $this->text[$i + 1] ?? '';
        if ($ch === '\\' && $next !== '') {
            // a backslash at the end of a line is a continuation in a Groovy string: the newline is dropped (`\` and the line break are no text at all),
            // and the shell then reads the two lines as one
            $skip = $this->continuation($i);

            return $skip > 0 ? ['', $skip] : [self::unescape($next), 2];
        }
        if ($quote === '"' && $ch === '$' && $next === '{') {
            $raw = $this->interpolation($i);

            return [$raw, strlen($raw)];
        }

        return [$ch, 1];
    }

    /** How many bytes a backslash at `$i` that ends a line spans (the backslash and the line break: 2 or 3), or 0 when it escapes something else. */
    private function continuation(int $i): int
    {
        $next = $this->text[$i + 1] ?? '';

        return $next === "\n" ? 2 : ($next === "\r" && ($this->text[$i + 2] ?? '') === "\n" ? 3 : 0);
    }

    private function push(string $type, string $text, int $startLine, bool $triple): void
    {
        if (count($this->tokens) >= self::MAX_TOKENS) {
            throw new CiLimitError('the file has more than ' . self::MAX_TOKENS . ' tokens');
        }
        $this->tokens[] = [
            'type' => $type,
            'text' => $text,
            'line' => $startLine,
            'endLine' => $this->line,
            'first' => $this->first,
            'triple' => $triple,
        ];
        $this->first = false;
    }

    /** The character a backslash escape stands for (a backslash before a line break is a continuation, read in {@see self::step()}). */
    private static function unescape(string $ch): string
    {
        return match ($ch) {
            'n' => "\n",
            't' => "\t",
            default => $ch,
        };
    }

    /**
     * The raw `${…}` interpolation starting at `$at` (nested braces balanced; open-ended at the end of text). What is
     * scanned is charged to the allowance of the file, so the scans of a file add up to a constant times its size.
     */
    private function interpolation(int $at): string
    {
        $text = $this->text;
        $depth = 0;
        $length = strlen($text);
        $end = min($length, $at + self::MAX_INTERPOLATION);
        for ($i = $at + 1; $i < $end; $i++) {
            $depth += $text[$i] === '{' ? 1 : ($text[$i] === '}' ? -1 : 0);
            if ($depth === 0) {
                break;
            }
        }
        $this->scanned += $i - $at;
        if ($this->scanned > self::INTERPOLATION_WORK_PER_BYTE * $length + self::INTERPOLATION_WORK_FLOOR) {
            throw new CiLimitError('the file has more interpolation text to scan than ' . self::INTERPOLATION_WORK_PER_BYTE . ' times its size');
        }

        return $depth === 0 && $i < $end ? substr($text, $at, $i + 1 - $at) : '$';
    }
}
