<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * The statements of a script as a stream of tokens for {@see CreditGrammar} (no upstream file; round 20). Every logical command of the
 * value is lexed by {@see ShellLexer}; the keywords the lexer leaves at the start of a segment (`then C`, `else C`, `do C`, `if test`,
 * `for x in a b`) become tokens of their own, so the parser sees a keyword and a statement, never a statement that begins with one. The
 * lexer does not know `[[ … ]]`, where `&&`, `||`, `(` and `|` are part of the test: the pieces it cuts the test into are put together again.
 *
 * A token is `['k' => 'kw'|'seg', 't' => text, 'op' => the operator after it, 'ln' => the index of the logical command]`. The result is
 * a reason (a string) when the value cannot be read at all: a command over the caps, `$'…'` (its quotes mislead the lexer), the opener of
 * a function body, a `[[` that is not closed, or a keyword the grammar has no use for (`while`, `case`, `until`, `select`, `coproc`).
 */
final class GrammarTokens
{
    /** What the lexer does not read as bash does: `$'…'` (its quotes), and `>|` (round 22: cut at the `|`, into a command and a pipeline stage that is its target). */
    private const UNREAD_RE = '~\$\x27|>\|~';
    /** The most tokens one value is read for; a value with more is outside the grammar. */
    private const MAX_TOKENS = 40000;
    private const KEYWORD_RE = '~^(then|do|else|elif|if|for|fi|done|\{|\}|while|until|case|esac|select|function|coproc|\(|\))(?=\s|$)\s*(.*)$~s';
    /** The keywords that open a statement or a list of them: what follows them on the segment is read as a segment of its own. */
    private const OPENING = ['then' => 1, 'do' => 1, 'else' => 1, 'elif' => 1, 'if' => 1, 'for' => 1, '{' => 1];
    /** The keywords the grammar reads. */
    private const READ = ['then' => 1, 'do' => 1, 'else' => 1, 'elif' => 1, 'if' => 1, 'for' => 1, 'fi' => 1, 'done' => 1, '{' => 1, '}' => 1, '(' => 1, ')' => 1];

    /**
     * @param list<string> $texts the logical commands of one value, without marks
     * @return list<array{k: string, t: string, op: string, ln: int}>|string the tokens, or why the value cannot be read
     */
    public static function of(array $texts): array|string
    {
        $out = [];
        $open = null;
        foreach ($texts as $ln => $text) {
            if (ShellWords::exceedsCaps($text) || preg_match(self::UNREAD_RE, $text) === 1) {
                return 'caps-or-ansi-quote';
            }
            foreach (ShellLexer::segments($text) as $segment) {
                if (isset($segment['fn'])) {
                    return 'function';
                }
                [$piece, $open] = self::joinTest($segment, $open);
                if ($piece !== null && !self::push($out, $piece['text'], $piece['op'], $ln)) {
                    return 'keyword';
                }
                if (count($out) > self::MAX_TOKENS) {
                    return 'size';
                }
            }
        }

        return $open === null ? $out : 'open-test';
    }

    /**
     * Put the pieces of a `[[ … ]]` test back together: the segment to read (`null` while the test is open) and the test still open.
     *
     * @param array{text: string, op: string} $segment
     * @param array{text: string, op: string, dead?: true}|null $open
     * @return array{0: array{text: string, op: string}|null, 1: array{text: string, op: string, dead?: true}|null}
     */
    private static function joinTest(array $segment, ?array $open): array
    {
        if (isset($open['dead'])) {
            return [null, $open];
        }
        if ($open === null) {
            // a test is open when its `[[` has no closing `]]` word yet: `[[ a ]] > log` is closed and followed by words, and swallows nothing
            $starts = preg_match('~^(?:(?:if|elif|then|else|do)\s+)*\[\[\s~', $segment['text']) === 1 && !self::closes($segment['text']);

            return $starts ? [null, $segment] : [$segment, null];
        }
        $open = ['text' => $open['text'] . ' ' . $open['op'] . ' ' . $segment['text'], 'op' => $segment['op']];
        if (strlen($open['text']) > ShellWords::MAX_COMMAND_BYTES) {
            // a test too long to be put together stays open to the end of the value, which is then not read
            return [null, ['text' => '', 'op' => '', 'dead' => true]];
        }

        return self::closes($segment['text']) ? [$open, null] : [null, $open];
    }

    /** Whether the text holds the word `]]` outside quotes (a `]]` inside a quoted string is no end of the test). */
    private static function closes(string $text): bool
    {
        $text = (string) preg_replace('~"(?:[^"\\\\]|\\\\.)*"|\'[^\']*\'~s', '""', $text);

        return preg_match('~(?<![^\s;&|(])\]\](?=[\s;&|<>)]|$)~', $text) === 1;
    }

    /**
     * Append the tokens of a segment: its leading keywords, then the rest as a segment.
     *
     * @param list<array{k: string, t: string, op: string, ln: int}> $out
     */
    private static function push(array &$out, string $text, string $op, int $ln): bool
    {
        while (preg_match(self::KEYWORD_RE, $text, $m) === 1) {
            $word = $m[1];
            $rest = $m[2];
            if (!isset(self::READ[$word]) || ($rest !== '' && !isset(self::OPENING[$word]))) {
                return false;
            }
            $out[] = ['k' => 'kw', 't' => $word, 'op' => $rest === '' ? $op : '', 'ln' => $ln];
            $text = $rest;
        }
        if ($text !== '') {
            $out[] = ['k' => 'seg', 't' => $text, 'op' => $op, 'ln' => $ln];
        }

        return true;
    }
}
