<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * The credit grammar of a PowerShell script (no upstream file; round 20): {@see CreditGrammar} for `shell: pwsh` and a shell nothing is known about.
 * A script is outside it, and credits nothing, unless every line is one of
 *
 * - a plain command: any line with no `exit`, `return`, `throw`, `break` or `continue`, no backtick, and none of the words that rewrite the run
 *   (`Invoke-Expression`, `iex`, `$ErrorActionPreference`, an alias, a function, a `trap`);
 * - the check on a line of its own: no block, pipe, `;`, `&&` or `||`, and no keyword in front of it (`if`, `foreach`, `try`, …); `&` and `.\` may call
 *   a path (`& vendor\bin\phpunit.bat`), never a script block;
 * - the end of the script: `exit $LASTEXITCODE`, `exit $v` of a variable that was set from `$LASTEXITCODE`, or `exit N` with `N` from 1 to 255;
 * - a block `if (cond) { … }` with one level of braces, holding plain commands only, and, when its condition reads a status (`$LASTEXITCODE -ne 0`, `$v -ne 0`), an
 *   `exit` that fails (`exit 1`, `exit $LASTEXITCODE`); an `exit 0` there only when the condition also holds a test of its own (`$flag -eq "true" -and $v -ne 0`: a
 *   failure that the run allows on purpose). A check inside a block is not credited.
 *
 * Quoted text is blanked before a line is read, so that a `;` or a `{` in a string is not syntax. Linear in the lines.
 */
final class PwshGrammar
{
    private const LEAVE_RE = '~(?<![\w$-])(?:exit|return|throw|break|continue)\b~i';
    private const REWRITE_RE = '~\b(?:Invoke-Expression|iex|Set-Alias|New-Alias|sal|nal|function|filter|trap|workflow)\b|\b(?:alias|function|variable):|\$ErrorActionPreference|\$PSNativeCommandUseErrorActionPreference|\$global:|\$script:~i';
    /**
     * The cmdlets a line that is no check may start a command with: they write, read or ask, and none of them defines a command, ends the script or changes how the
     * next line is read. Every other cmdlet (`Set-Item`, `Set-Variable`, `Invoke-Command`, `Import-Module`, `Add-Type`, ...), and every word that is neither a path nor one of the
     * programs below (it may be an alias: `sal`, `nal`, `sc`), is outside the grammar.
     */
    private const COMMANDS_RE = '~^(?:Write-(?:Host|Output|Verbose|Information|Warning)|Get-(?:ChildItem|Content|Location|Item|Date|Command|Process|Random)|Test-Path|New-Item|Copy-Item|Move-Item|Remove-Item|Set-Content|Add-Content|Out-File|Out-Null|Select-String|Measure-Object|Start-Sleep|Set-Location|echo|ls|dir|cat|cd|mkdir|cp|mv|rm|pwd|php|composer|git|npm|npx|node|yarn|pnpm|make|curl|wget|tar|unzip|7z|docker|python3?|pip|java|dotnet|where|which|sleep)$~i';
    private const KEYWORD_RE = '~^(?:if|elseif|else|foreach|for|while|do|switch|try|catch|finally)\b~i';
    private const STATUS_RE = '~(?:\$LASTEXITCODE|\$(\w+))\s+-(?:ne|gt)\s+0\b~i';

    /** @var array<string, true> the variables set from `$LASTEXITCODE` */
    private array $statuses = [];
    /** @var list<array{status: bool, allowed: bool}> the open blocks: whether the condition reads a status, and whether it also holds a test of its own (an exit 0 is then allowed) */
    private array $blocks = [];

    private function __construct() {}

    /**
     * Whether the script is outside the grammar.
     *
     * @param list<string> $texts the logical commands of one value, without marks
     * @param bool $expression the script holds a `${{ … }}` expression that may hold shell syntax ({@see ExpressionWords})
     */
    public static function outside(array $texts, bool $expression = false): bool
    {
        if (CreditGrammar::isLifted()) {
            return false;
        }
        if ($expression) {
            return true;
        }
        $grammar = new self();
        foreach ($texts as $k => $text) {
            if (ShellWords::exceedsCaps($text) || !$grammar->line(self::blanked(trim($text)), $k === count($texts) - 1)) {
                return true;
            }
        }

        return $grammar->blocks !== [];
    }

    /** `$text` with the contents of its quoted strings blanked and its trailing comment dropped. */
    private static function blanked(string $text): string
    {
        $text = (string) preg_replace(['~"(?:[^"`]|`.)*"~s', "~'(?:[^']|'')*'~s"], ['""', "''"], $text);

        return rtrim((string) preg_replace('~(?:^|\s)#.*$~', '', $text));
    }

    /** Whether a line is inside the grammar. */
    private function line(string $line, bool $last): bool
    {
        if (str_contains($line, '`') || preg_match(self::REWRITE_RE, $line) === 1) {
            return false;
        }
        if ($line === '}' || preg_match('~^\}\s*(?:else|elseif)\b~i', $line) === 1) {
            return $this->close($line);
        }

        return $this->blocks === [] ? ($this->opener($line) ?? $this->top($line, $last)) : $this->inside($line);
    }

    /** An `if (cond) {` that opens a block, or a one-line `if (cond) { … }`; `null` for any other line. */
    private function opener(string $line): ?bool
    {
        if (preg_match('~^(?:if|elseif)\s*\((.*)\)\s*\{$~i', $line, $m) === 1) {
            return $this->open($m[1]);
        }
        if (preg_match('~^if\s*\((.*)\)\s*\{(.*)\}$~i', $line, $m) === 1) {
            return $this->open($m[1]) && $this->inside(trim($m[2])) && $this->close('}');
        }

        return null;
    }
    private function open(string $condition): bool
    {
        $status = preg_match(self::STATUS_RE, $condition) === 1;
        $own = $status && preg_match('~-and\b|-or\b~i', $condition) === 1;
        $this->blocks[] = ['status' => $status, 'allowed' => $own];

        return true;
    }

    private function close(string $line): bool
    {
        if ($this->blocks === []) {
            return false;
        }
        array_pop($this->blocks);
        // `} else {` and `} elseif (…) {` open the next block of the same `if`
        return preg_match('~^\}\s*(?:else|elseif)\b.*\{$~i', $line) !== 1 || $this->open($line);
    }

    /** A line at the top of the script: a statement with a check, a status variable, an exit or a plain command. */
    private function top(string $line, bool $last): bool
    {
        if (preg_match('~^\$(\w+)\s*=\s*\$LASTEXITCODE$~i', $line, $m) === 1) {
            $this->statuses[strtolower($m[1])] = true;

            return true;
        }
        if (preg_match(self::LEAVE_RE, $line) === 1) {
            return $last && $this->endsWithStatus($line) || preg_match('~^exit\s+[1-9]\d{0,2}$~i', $line) === 1;
        }

        return $this->command($line);
    }

    /** `exit $LASTEXITCODE` or `exit $v` of a variable set from it. */
    private function endsWithStatus(string $line): bool
    {
        return preg_match('~^exit\s+\$(\w+)$~i', $line, $m) === 1 && (strtolower($m[1]) === 'lastexitcode' || isset($this->statuses[strtolower($m[1])]));
    }

    /** A line in a block: plain commands, and the exits its condition allows; a check is not credited there. */
    private function inside(string $line): bool
    {
        $block = $this->blocks[count($this->blocks) - 1] ?? ['status' => false, 'allowed' => false];
        if (preg_match(self::LEAVE_RE, $line) === 1) {
            $failing = preg_match('~^exit\s+[1-9]\d{0,2}$~i', $line) === 1 || $this->endsWithStatus($line);

            return $block['status'] && ($failing || $block['allowed']) && preg_match('~^exit\b[^;{}|]*$~i', $line) === 1;
        }

        return !$this->hasCheck($line) && preg_match('~[{}]~', $line) !== 1 && self::plain($line);
    }

    /** A line that is not an exit: a check must stand alone. */
    private function command(string $line): bool
    {
        if (!$this->hasCheck($line)) {
            return self::plain($line);
        }

        return preg_match('~[{}|;]|&&|\|\||^&\s*\{~', $line) !== 1 && preg_match(self::KEYWORD_RE, $line) !== 1;
    }

    /** Whether every command of a line that holds no check starts with a word of {@see self::COMMANDS_RE} or a path, or is an assignment to a variable. */
    private static function plain(string $line): bool
    {
        foreach (preg_split('~[;|{}()]|&&|\|\|~', $line) ?: [] as $part) {
            $word = preg_split('~\s+~', ltrim(trim($part), '&. '), 2)[0] ?? '';
            if ($word !== '' && preg_match('~^\$|[/\\\\]|^\d~', $word) !== 1 && preg_match(self::COMMANDS_RE, $word) !== 1) {
                return false;
            }
        }

        return true;
    }

    private function hasCheck(string $line): bool
    {
        return Shell::recognizeChecks($line) !== [] || Shell::recognizeMaskedChecks($line) !== [];
    }
}
