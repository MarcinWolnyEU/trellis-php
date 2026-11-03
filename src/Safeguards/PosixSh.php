<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * The words of bash that `/bin/sh` does not read the same way (no upstream file; round 21). A Jenkins `sh` step, `shell: sh`, a CircleCI `shell: /bin/sh` and a
 * GitLab job without a bash image run a script with dash (Debian, Ubuntu) or busybox ash (Alpine), and {@see CreditGrammar} has been verified for bash. A script
 * of such a shell that uses any of the constructs below is outside the grammar, and credits nothing:
 *
 * - tests and conditions: `[[ … ]]`, `==` and `=~` (the operators `-v`, `-nt`, `-ot` and `-ef` are no guard in any shell: {@see GrammarTests} lists the operators of one);
 * - redirections and substitutions: `&>`, `&>>`, `|&`, `<(…)`, `>(…)`, `<<<`, `$(< file)`, `$'…'`, `$"…"`, `$[ … ]` (an old arithmetic expansion that dash reads as a here-document);
 * - expansions: `${…}` other than `${NAME}`, `${NAME:-w}`, `${NAME-w}`, `${NAME:+w}`, `${NAME:=w}`, `${NAME#w}`, `${NAME%w}` and `${#NAME}` (so arrays, `${NAME/a/b}`,
 *   `${NAME:1:2}`, `${NAME^^}`, `${PIPESTATUS[0]}` and `${!NAME}` are out); the variables only bash sets (`RANDOM`, `SECONDS`, `PIPESTATUS`, `BASH_*`, `OSTYPE`, `EPOCH*`);
 *   brace expansion `{a,b}` and `{1..3}`, which dash does not expand;
 * - words and builtins: arrays (`a=(…)`, `a[0]=1`), `(( … ))`, `function f`, `select`, `coproc`, `time` as a keyword (dash has none), `let`, `declare`, `printf %q` and `%(…)T`;
 * - `set -o pipefail` (an older dash stops with an error; the dash 0.5.12 of Debian and busybox ash 1.37 accept it), read by {@see GrammarSets}.
 *
 * The check is a pass of patterns over the text of each command: a construct inside a quoted string is out as well (the grammar errs towards `configured`).
 */
final class PosixSh
{
    private const BASH_ONLY_RE = '~(?:(?<![\w$])\[\[(?=\s)|(?<=\s|^)(?:==|=\~)(?=\s|$)|&>|\|&|<\(|>\(|<<<|\$\(<|\$\[|\$\'|\$"|\(\((?<!\$\(\()|(?<=^|[\s;&|(])function\s|\$\{(?:[^}]*\[|!)|\w=\(|\w\[[^\]]*\]\+?=|(?<![\w$])(?:select|coproc|let|declare|typeset|time)\s|printf\s[^|;&]*%(?:q|\())~';
    private const BASH_VARIABLE_RE = '~\$\{?(?:RANDOM|SRANDOM|SECONDS|PIPESTATUS|BASH\w*|OSTYPE|HOSTTYPE|MACHTYPE|EPOCH\w+|FUNCNAME|GROUPS|EUID|UID)\b~';
    /** The one-name forms of `${…}`: the name, `#name`, and the name with `:-`, `-`, `:+`, `+`, `:=`, `=`, `:?`, `?`, `#` or `%` and a word. */
    private const EXPANSION_RE = '~^(?:#?[A-Za-z_]\w*|[#?$!*@0-9-]|[A-Za-z_]\w*(?::?[-+=?]|#{1,2}|%{1,2}).*)$~s';
    private const BRACE_RE = '~(?<![\w$])\{[^{}\s]*(?:,|\.\.)[^{}\s]*\}~';

    /**
     * The first reason the script is not for `/bin/sh`, or `''`.
     *
     * @param list<string> $texts the logical commands of the value
     */
    public static function outside(array $texts): string
    {
        foreach ($texts as $text) {
            $why = self::reason($text);
            if ($why !== '') {
                return $why;
            }
        }

        return '';
    }

    private static function reason(string $text): string
    {
        if (preg_match(self::BASH_ONLY_RE, $text) === 1 || preg_match(self::BASH_VARIABLE_RE, $text) === 1 || preg_match(self::BRACE_RE, $text) === 1) {
            return 'bashism:' . $text;
        }
        if (str_contains($text, '${') && !self::expansionsPlain($text)) {
            return 'expansion:' . $text;
        }

        return '';
    }

    /** Whether every `${…}` of the text is one of the forms of POSIX sh; `${{ … }}` expressions of GitHub are not shell. */
    private static function expansionsPlain(string $text): bool
    {
        preg_match_all('~\$\{(?!\{)([^}]*)\}~', $text, $found);
        foreach ($found[1] as $inner) {
            if (preg_match(self::EXPANSION_RE, $inner) !== 1) {
                return false;
            }
        }

        return true;
    }
}
