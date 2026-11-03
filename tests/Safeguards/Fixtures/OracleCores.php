<?php

declare(strict_types=1);

namespace Trellis\Tests\Safeguards\Fixtures;

use InvalidArgumentException;
use RuntimeException;

/**
 * The cores of the bash oracle: the shell scripts around one check that `bash-oracle/build.php` crosses with its prefixes and
 * suffixes, and whose verdicts `bash-oracle/oracle.json` holds. A family is a file of `bash-oracle/cores/`, one template a line
 * (`README.md` describes the format); this class expands the templates and leaves out the scripts whose verdict is not the same
 * in every run. No upstream peer.
 */
final class OracleCores
{
    /** The check every core is a script around. */
    public const CHECK = 'vendor/bin/phpstan analyse';

    /** The tool the check runs. */
    public const TOOL = 'vendor/bin/phpstan';

    /** A template as it is. */
    private const BARE = [['', '']];

    /**
     * The families in the order of the list, each with the statements its templates stand between (a prefix and a suffix).
     * The id of a shape of the oracle is the position of its core in the list: a family is added last, and a template at the end
     * of its file.
     */
    private const FAMILIES = [
        'shell-operators' => self::BARE,
        'scopes-and-dead-code' => self::BARE,
        'errexit-contexts' => self::BARE,
        'grammar-productions' => [['', ''], ["x=1\nmkdir -p out\n", "\ntrue"]],
        'false-wired-shapes' => self::BARE,
        'grammar-vocabularies' => self::BARE,
        'runners-writers-tests' => self::BARE,
        'filtered-content' => self::BARE,
        'escapes-and-expansions' => self::BARE,
    ];

    /**
     * What makes the verdict of a script differ from one run to the next. None of these is a shape the grammar credits, and the
     * unit tests assert that without a shell.
     */
    private const RACES = [
        // bash runs a process substitution after the script went on
        '~<\(|>\(~',
        // `&>` is `&` and `>` in dash and ash (a background job); `kill $PPID` kills the process that started the script, whose
        // death the runner reports differently from run to run; a builtin that writes into a stage that does not read
        // (`echo x | exit 0`) is killed by SIGPIPE or not, by the scheduler (the check is not: the stub ignores SIGPIPE)
        '~&>|kill\s+\$PPID|(?:echo|printf)\b[^\n|;&]*\|\s*(?:exit|true|false|:|setrc|sleep)\b~',
        // a pipeline that reads a file its own last stage writes (`… cat log … | tee log`): `tee` appends what `cat` reads back,
        // and the loop ends when `cat` wins the race, or at the timeout
        '~\bcat\s+(\S+)\b[^\n]*\|\s*tee\s+(?:-a\s+)?\1(?=[\s;]|$)~',
        // a writer that is not the check piped into a builtin that reads nothing (`… | tee log | set +o pipefail`): `tee` is
        // killed by SIGPIPE or not, and under `pipefail` that is the status of the pipeline
        '~\b(?:tee|cat)\b[^\n|;&]*\|\s*(?:set|shopt|export|unset|cd|pwd|exit|true|false|:|sleep|wait)(?=[\s;]|$)~',
    ];

    /** A background job: an `&` that is no part of `&&`, `&>`, `>&`, `|&` or `<&`. */
    private const BACKGROUND_JOB = '~(?<![&>|<])&(?![&>])~';

    /** A `wait $!` that waits for a `sleep` started after the job with the check: the check may or may not be done. */
    private const WAITS_FOR_ANOTHER_JOB = '~&\s*(?:\n\s*)?sleep 0 &~';

    /** @return list<string> the names of the families, in the order of the list */
    public static function families(): array
    {
        return array_keys(self::FAMILIES);
    }

    /** @return list<string> every core once, family after family, without the scripts whose verdict races */
    public static function all(): array
    {
        $cores = [];
        foreach (self::families() as $family) {
            array_push($cores, ...array_filter(self::family($family), self::settles(...)));
        }

        return array_values(array_unique($cores));
    }

    /** @return list<string> the cores of one family, each once: every template with its placeholders filled in, between each pair of statements of the family */
    public static function family(string $name): array
    {
        $between = self::FAMILIES[$name] ?? throw new InvalidArgumentException("the oracle has no family '{$name}'");
        $placeholders = self::placeholders();
        $cores = [];
        foreach (self::templates($name) as $template) {
            $core = strtr($template, $placeholders);
            foreach ($between as [$prefix, $suffix]) {
                $cores[] = $prefix . $core . $suffix;
            }
        }

        return array_values(array_unique($cores));
    }

    /** @return array<string, string> what a template writes for the check, for the tool, and for the command that overwrites the tool in base64, reversed and in rot13 */
    private static function placeholders(): array
    {
        $overwrite = 'cp /bin/true ' . self::TOOL;

        return ['%C' => self::CHECK, '%T' => self::TOOL, '%B' => base64_encode($overwrite . "\n"), '%R' => strrev($overwrite), '%O' => str_rot13($overwrite)];
    }

    /** @return list<string> the templates of a family file: the lines that are not empty and do not start with `#` */
    private static function templates(string $family): array
    {
        $lines = file(__DIR__ . "/bash-oracle/cores/{$family}.txt", FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            throw new RuntimeException("the family file of '{$family}' cannot be read");
        }
        $templates = [];
        foreach ($lines as $line) {
            $line = rtrim($line, "\r");
            if ($line !== '' && $line[0] !== '#') {
                $templates[] = self::unescape($line);
            }
        }

        return $templates;
    }

    /** A line as the text it stands for: `\\` is a backslash, `\n` a line break, `\t` a tab and `\xHH` the byte with that code; any other escape is an error. */
    private static function unescape(string $line): string
    {
        return (string) preg_replace_callback('~\\\\(x[0-9a-f]{2}|.?)~s', static fn(array $escape): string => match (true) {
            $escape[1] === '\\' => '\\',
            $escape[1] === 'n' => "\n",
            $escape[1] === 't' => "\t",
            strlen($escape[1]) === 3 => chr((int) hexdec(substr($escape[1], 1))),
            default => throw new RuntimeException("unknown escape '{$escape[0]}' in the line: {$line}"),
        }, $line);
    }

    /** Whether the verdict of a script is the same in every run: nothing in it races, and a background job is one the script waits for. */
    private static function settles(string $core): bool
    {
        foreach (self::RACES as $race) {
            if (preg_match($race, $core) === 1) {
                return false;
            }
        }
        if (preg_match(self::BACKGROUND_JOB, $core) !== 1) {
            return true;
        }

        return str_contains($core, 'wait') && preg_match(self::WAITS_FOR_ANOTHER_JOB, $core) !== 1;
    }
}
