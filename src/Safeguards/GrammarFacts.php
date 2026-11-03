<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * What the whole script says about its names, for {@see CreditGrammar} (no upstream file; round 20): the variables it assigns anywhere and
 * the statements that may write a file. A test is a guard on the environment only when it asks about a variable the script never assigns and a file the
 * script never touches (`[ -n "$SKIP" ]`, `[ -f composer.json ]`; {@see GrammarPaths}); a test of a name the script itself sets decides nothing about
 * the environment, and the grammar does not credit a check behind it. The sets are read with patterns over the text of the statements and err on
 * the side of more names: a name that merely looks assigned (`--opt=1` aside) takes the test out of the grammar.
 *
 * An assignment `NAME=…` is counted, so that the status a script captures in a variable can be checked to be set by the capture alone
 * ({@see GrammarCaptures}); any other way to set a name takes it out of the count and marks it as tampered with (round 21): a command that sets the
 * names it is given (`read`, `mapfile`, `unset`, `let`, `declare`, `printf -v` in any spelling, `getopts`), `for`, `select`, any arithmetic (`(( ))`,
 * `$(( ))`, `$[ ]`) and any subscript (`x[rc=0]=1`, whose `rc` is set by the subscript, not by an assignment to `x`), and `${x:=…}` / `${x=…}`.
 */
final class GrammarFacts
{
    /** The commands whose words are all names they set, wherever they stand in a statement (a list joins them to others). */
    private const SETTERS_RE = '~(?:^|[\s;&|({!])(?:read|mapfile|readarray|getopts|unset|let|declare|typeset|local|select|coproc|export\s+-n|printf\s+(?:\S+\s+)*?-v)(?=[\s]|$)~';
    private const ASSIGN_RE = '~(?<![\w$.-])([A-Za-z_]\w*)(?:\[[^\]]*\])?\+?=~';
    /** Arithmetic and subscripts: `(( … ))`, `$(( … ))`, `$[ … ]`, `name[ … = … ]`, and the default-assigning expansions. */
    private const ARITHMETIC_RE = '~\(\(|\$\[|\w\[[^\]]*[=+\-*/%<>&|^,][^\]]*\]|\$\{[^}]*:?=~';

    /** @var array<string, int> */
    private array $assigned = [];
    /** @var array<string, true> */
    private array $tampered = [];
    /** @var array<string, list<string>> the values of the assignments that are a word of their own (`NAME=value`, `export NAME=value`), as they are written */
    private array $values = [];
    /** The most values of one variable that are kept: with more, what the variable holds is not followed. */
    private const MAX_VALUES = 8;
    /** @var array<string, true> the texts of the statements whose output is piped into another */
    private array $piped = [];
    /** @var array<string, list<string>> by the text of a statement, the texts of the statements that are piped into it */
    private array $feeders = [];
    /** @var array<string, true> the distinct texts of the statements, for the paths they touch */
    private array $segments = [];
    /** @var array<string, list<string>> the values the CI file gives a variable, as the words it wrote them in */
    private array $given = [];
    /** @var array<string, list<string>> the values that are known for the arguments of a check only (`?NAME=word`, `?{{matrix.x}}=text`) */
    private array $known = [];
    /** @var array<string, string>|null the memo of {@see self::constants()} */
    private ?array $constants = null;

    /**
     * @param list<array{k: string, t: string, op: string, ln: int}> $tokens
     * @param list<string> $names the variables the CI file sets for the script (an `env:` of the step, the job or the workflow; `*` for every variable): they are
     *        not the environment's. Round 23: `NAME=word` is a variable with a value the file writes out ({@see CiEnvironment::names()}), read like an
     *        assignment at the top of the script: a word with the variable is read with that value. `?NAME=word` and `?{{matrix.x}}=text` are values
     *        that are known for the arguments of a check only ({@see self::argumentsOf()})
     */
    public function __construct(array $tokens, array $names = [])
    {
        array_map($this->give(...), $names);
        $from = null;
        foreach ($tokens as $t) {
            if ($t['k'] === 'seg') {
                $this->read($t['t']);
                $from === null || $this->feeders[$t['t']][] = $from;
                $this->piped += $t['op'] === '|' ? [$t['t'] => true] : [];
            }
            $from = $t['k'] === 'seg' && $t['op'] === '|' ? $t['t'] : null;
        }
    }

    /** A variable the CI file sets: `NAME` (its value is not written out), or `NAME=word`, which counts like an assignment of the script. */
    private function give(string $name): void
    {
        $at = strpos($name, '=');
        if ($at === false) {
            $this->tampered[$name] = true;

            return;
        }
        if ($name[0] === '?') {
            // a value that is known for the arguments of a check only ({@see self::argumentsOf()}): the variable itself is given by its name
            count($this->known[substr($name, 1, $at - 1)] ?? []) > self::MAX_VALUES || $this->known[substr($name, 1, $at - 1)][] = substr($name, $at + 1);

            return;
        }
        $key = substr($name, 0, $at);
        $this->assigned[$key] = ($this->assigned[$key] ?? 0) + 1;
        $this->given[$key][] = substr($name, $at + 1);
        count($this->values[$key] ?? []) > self::MAX_VALUES || $this->values[$key][] = substr($name, $at + 1);
    }

    /**
     * The texts a variable (or, as `{{matrix.x}}`, an expression of a GitHub workflow) is known to have where it stands among the arguments of a check: the
     * values the CI file gives it, else the ones the script assigns; none when they are not known.
     *
     * @return list<string>
     */
    public function argumentsOf(string $key): array
    {
        $texts = [];
        foreach ($this->known[$key] ?? $this->valuesOf($key) ?? [] as $word) {
            $text = $key[0] === '{' ? $word : GrammarWords::literal($word);
            $text === null || $texts[] = $text;
        }

        return $texts;
    }

    /** Whether the script assigns the variable anywhere, or sets it in some other way. */
    public function assigns(string $name): bool
    {
        return isset($this->assigned[$name]) || isset($this->tampered[$name]) || isset($this->tampered['*']);
    }

    /** Whether a statement of this text is a stage of a pipeline with a stage after it. */
    public function pipes(string $text): bool
    {
        return isset($this->piped[$text]);
    }

    /**
     * The statements whose output a statement of this text reads through a pipe.
     *
     * @return list<string>
     */
    public function feeders(string $text): array
    {
        return $this->feeders[$text] ?? [];
    }

    /** How many assignments `NAME=…` the script has of the variable. */
    public function assignments(string $name): int
    {
        return $this->assigned[$name] ?? 0;
    }

    /**
     * The values the script gives the variable, as they are written, when every way it sets the variable is an assignment that is a word of its own (round 22:
     * `URL=https://…; curl "$URL"` is then read with its value, where a variable the script sets was any path); `null` when the variable is set in another way
     * (`read`, `for`, `x+=…`, an arithmetic), or by more assignments than are kept.
     *
     * @return list<string>|null
     */
    public function valuesOf(string $name): ?array
    {
        $values = $this->values[$name] ?? [];

        return isset($this->tampered[$name]) || isset($this->tampered['*']) || $values === [] || count($values) !== ($this->assigned[$name] ?? 0) ? null : $values;
    }

    /**
     * The variables the CI file sets to one value that the script never sets itself, with the text of that value (round 23): a value of a variable of the
     * script may hold one (`URL=https://host/${CACHE_FILE}` under `variables: CACHE_FILE: …`), and is read with it.
     *
     * @return array<string, string>
     */
    public function constants(): array
    {
        if ($this->constants === null) {
            $this->constants = [];
            foreach ($this->given as $name => $words) {
                $text = count($words) === 1 && $this->assigned[$name] === 1 && !isset($this->tampered[$name]) && !isset($this->tampered['*']) ? GrammarWords::literal($words[0]) : null;
                $text === null || $this->constants[$name] = $text;
            }
        }

        return $this->constants;
    }

    /** Whether the script sets the variable in a way other than an assignment (`read`, `unset`, `for`, `(( ))`, `${x:=…}`). */
    public function tampers(string $name): bool
    {
        return isset($this->tampered[$name]);
    }

    /**
     * The distinct texts of the statements of the script. A text that is a number (`1`, the statement of `C` then `1`) is an integer as a key of a PHP array: it
     * is given back as the string it was (round 22: the integer reached a `string` parameter, and the `TypeError` dropped the whole CI file).
     *
     * @return list<string>
     */
    public function segments(): array
    {
        return array_map(strval(...), array_keys($this->segments));
    }

    /** Keep the value of every assignment of a statement that is a word of its own ({@see self::valuesOf()}). */
    private function keepValues(string $text): void
    {
        foreach (ShellLexer::tokens($text) as $token) {
            if (preg_match('~^([A-Za-z_]\w*)=(.*)$~s', $token['text'], $m) === 1 && count($this->values[$m[1]] ?? []) <= self::MAX_VALUES) {
                $this->values[$m[1]][] = $m[2];
            }
        }
    }

    private function read(string $text): void
    {
        $this->segments[$text] = true;
        preg_match_all(self::ASSIGN_RE, $text, $found);
        foreach ($found[1] as $name) {
            $this->assigned[$name] = ($this->assigned[$name] ?? 0) + 1;
        }
        $found[1] === [] || $this->keepValues($text);
        if (preg_match(self::SETTERS_RE, $text) === 1 || preg_match('~^[A-Za-z_]\w*\s+in\s~', $text) === 1 || preg_match(self::ARITHMETIC_RE, $text) === 1) {
            preg_match_all('~[A-Za-z_]\w*~', $text, $words);
            foreach ($words[0] as $word) {
                $this->tampered[$word] = true;
            }
        }
    }
}
