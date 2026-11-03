<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

use Closure;

/**
 * The atoms of a GitHub `if:` that {@see GreenCondition::gates()} reads (no upstream file; round 22): what one comparison can be on one green run of the workflow,
 * as a pair of bits (1: it can be true, 2: it can be false; 0: nothing is shown, and neither the atom nor its negation gates). The run is a **world**: one
 * trigger of the workflow, one cell of the matrix of the job, the `env:` in force and the runner, as far as the workflow says them. The list is exact, and an atom
 * in any other form is 0:
 *
 * - **what the world says** is evaluated the way the expression syntax compares (strings without case, anything else as numbers): `github.event_name`,
 *   `runner.os`, `matrix.<key>` and `env.<NAME>`, compared (`==`, `!=`, an order of two numbers) with a literal, given to `startsWith`, `endsWith` or `contains`
 *   with a string, or alone. `matrix.php == '9.9'` with no such cell is false in every world, and so is `env.SKIP != '1'` under `SKIP: '1'`;
 * - **what the policy of the repository decides** can be either: a branch, a repository, an actor (`github.ref`, `github.ref_name`, `github.base_ref`,
 *   `github.head_ref`, `github.ref_type`, `github.repository`, `github.repository_owner`, `github.actor`) against a string that is not empty; a field of the event,
 *   an input, a variable (`github.event.<path>`, `inputs.<name>`, `vars.<NAME>`) against any literal, alone, or against another context (`github.event.pull_request.
 *   head.repo.full_name == github.repository`); for a job, an output of a job it needs (`needs.<id>.outputs.<name>`); and the contexts of the first kind when the
 *   workflow does not say their value (a matrix that is an expression, an `env` that a step may set at run time, a runner that is a label of the repository);
 * - **a status** (`job.status`, `steps.<id>.outcome`, `needs.<id>.result`) against one of its words: on a green run what ran succeeded.
 *
 * A policy context is read **once** in an expression: a second atom on it can be neither (`github.ref == 'a' && github.ref == 'b'` cannot be true, and the pairs
 * of two atoms combine only when the atoms do not depend on each other). Not listed, so 0: a comparison of a context with itself (`github.ref != github.ref`), a
 * call on literals (`contains('abc', 'zz')`), an order on a context that has none (`github.run_number < 0`), `steps.x.outputs.y`, `secrets.X`, `fromJSON(…)`,
 * `hashFiles(…)`, a literal alone.
 *
 * Round 23 adds what the workflow says in a form round 22 did not read, and an atom that reads it is **also** asked the way round 22 asked (the two readings
 * are combined bit by bit, so an atom can only lose a bit to it): an `env:` value that is an expression, evaluated in the world ({@see GreenValues}); the
 * runner of a `runs-on` that is a list of labels or one `${{ matrix.<key> }}`; a string of the matrix that is a number in a form of the runner's parser other
 * than plain digits (`'1e3'`, `'+1'`, `'0x10'`, `'.5'`: a comparison that the two readings decide differently can be neither). For a `continue-on-error`
 * ({@see self::unless()}) a literal alone is what it is, and the `continue-on-error` of a job may read the matrix.
 *
 * @phpstan-type World array{event?: string|null, os?: string|null, late?: string|null, matrix?: array<array-key, mixed>|null, env?: array<string, string>, exprs?: array<string, string>, job?: bool, open?: list<string>|null}
 */
final class GreenAtoms
{
    private const KNOWN = 'github\.event_name|runner\.os|matrix(?:\.[A-Za-z_][\w-]*)+|env\.[A-Za-z_]\w*';
    private const POLICY = 'github\.(?:ref|ref_name|ref_type|base_ref|head_ref|repository|repository_owner|actor|event(?:\.(?:[A-Za-z_][\w-]*|\*))+)|inputs\.[A-Za-z_][\w-]*|vars\.[A-Za-z_]\w*|needs\.[\w-]+\.outputs\.[\w-]+';
    /** The contexts that may be empty or hold anything: they may stand alone as a test, and be compared with any literal, in any order. */
    private const FREE_RE = '~^(?:github\.(?:base_ref|head_ref|event\..*)|inputs\..*|vars\..*|needs\..*|matrix\..*|env\..*)$~';
    private const LITERAL = '\x27(?:[^\x27]|\x27\x27)*\x27|-?\d+(?:\.\d+)?|true|false|null';
    /** The status of a job, a step or a needed job, tested against one of the words it has (`job.status == 'failure'`, `steps.x.outcome != 'success'`). */
    private const STATUS_RE = '~^(?:job\.status|steps\.[\w-]+\.(?:outcome|conclusion)|needs\.[\w-]+\.result)\s*(==|!=)\s*\x27(success|failure|cancelled|skipped)\x27$~';

    /** @var array<string, true> the policy contexts read so far */
    private array $seen = [];
    /** The expression read is a `continue-on-error`, not an `if:`. */
    private bool $unless = false;

    /** @param World $world what the workflow says of the run */
    public function __construct(private readonly array $world) {}

    /** Read what follows as a `continue-on-error` (or, with `false`, as an `if:` again); the contexts read so far stay read. */
    public function unless(bool $unless): void
    {
        $this->unless = $unless;
    }

    /**
     * The value of an atom that has one in the world, in a list of one: a literal, a context the world says, a comparison or a call that is true or false in
     * it; `null` when it is not known ({@see GreenValues}).
     *
     * @return array{0: mixed}|null
     */
    public function value(string $atom): ?array
    {
        if (preg_match('~^(?:' . self::LITERAL . ')$~i', $atom) === 1) {
            return [self::literal($atom)];
        }
        if (preg_match('~^(?:' . self::KNOWN . ')$~i', $atom) === 1) {
            return $this->known(strtolower($atom)) ?? $this->late(strtolower($atom));
        }
        // (round 24: an input outside a run of workflow_dispatch or workflow_call is empty)
        $input = preg_match('~^inputs\.[A-Za-z_][\w-]*$~i', $atom) === 1 ? $this->known(strtolower($atom)) : null;

        return $input ?? [1 => [true], 2 => [false]][$this->can($atom)] ?? null;
    }

    /** What the atom can be on a green run of the world: bit 1 true, bit 2 false. */
    public function can(string $atom): int
    {
        return $this->canForm(self::form($atom));
    }

    /**
     * What of an atom does not depend on the world, read once (round 28: {@see GreenCondition} parses an `if:` once and reads its tree in each world): the
     * bits of a literal in a `continue-on-error` (`null` for no literal), and the form {@see self::canForm()} reads in the world: a status and its bits; two
     * contexts the event decides (`null` when the event decides neither, or they are one); one context with its test, in lower case, and whether the policy
     * can decide the test (`null` when the atom is in no form that is read).
     *
     * @return array{0: int|null, 1: 'status'|'two'|'one', 2: mixed}
     */
    public static function form(string $atom): array
    {
        $literal = preg_match('~^(?:' . self::LITERAL . ')$~i', $atom) === 1 ? (in_array(self::literal($atom), [null, false, '', 0.0], true) ? 2 : 1) : null;
        if (preg_match(self::STATUS_RE, $atom, $m) === 1) {
            // on a green run nothing failed, was cancelled or was skipped for a failure; a step that did not run has no `success` either, so `!= 'success'` shows nothing
            return [$literal, 'status', [['==' => 2, '!=' => 1], ['==' => 1, '!=' => 0]][(int) ($m[2] === 'success')][$m[1]]];
        }
        $context = '(' . self::KNOWN . '|' . self::POLICY . ')';
        if (preg_match('~^' . $context . '\s*(?:==|!=)\s*' . $context . '$~i', $atom, $m) === 1) {
            // (only a field of the event against another context, which the event decides)
            $event = preg_match('~^github\.event\.~i', $m[1]) + preg_match('~^github\.event\.~i', $m[2]);

            return [$literal, 'two', $event > 0 && strtolower($m[1]) !== strtolower($m[2]) ? [$m[1], $m[2]] : null];
        }
        $parsed = self::parse($atom);

        return [$literal, 'one', $parsed === null ? null : [$parsed[0], strtolower($parsed[0]), $parsed[1], self::policy(strtolower($parsed[0]), $parsed[2], $parsed[3])]];
    }

    /**
     * What an atom in its form ({@see self::form()}) can be on a green run of the world: bit 1 true, bit 2 false.
     *
     * @param array{0: int|null, 1: 'status'|'two'|'one', 2: mixed} $form
     */
    public function canForm(array $form): int
    {
        if ($this->unless && $form[0] !== null) {
            return $form[0];
        }
        $read = $form[2];

        return match (true) {
            $form[1] === 'status' => (int) $read,
            // (two contexts, each read for the first time)
            $form[1] === 'two' => is_array($read) && $this->first((string) $read[0]) && $this->first((string) $read[1]) ? 3 : 0,
            default => is_array($read) ? $this->oneContext($read[0], $read[1], $read[2], $read[3]) : 0,
        };
    }

    /**
     * One context tested: evaluated on the value the world gives it, or the policy's when the world does not say.
     *
     * @param Closure(mixed): (bool|null) $test
     * @param bool $policy whether the policy of the repository can decide the test ({@see self::policy()})
     */
    private function oneContext(string $name, string $lower, Closure $test, bool $policy): int
    {
        $known = $this->known($lower);
        if ($known === null) {
            $policy = $this->first($name) && $policy ? 3 : 0;
            $late = $policy === 0 ? null : $this->late($lower);
            // (round 24: an `env:` value the workflow sets in a form that is not evaluated is not the policy's: nothing is shown of it)
            $policy = $late === null && $this->unread($lower) ? 0 : $policy;

            return $late === null ? $policy : $policy & self::bits($test($late[0]));
        }

        return self::bits($test($known[0]));
    }

    private static function bits(?bool $result): int
    {
        return $result === null ? 0 : ($result ? 1 : 2);
    }

    /**
     * What round 23 knows of a context that round 22 left to the policy, in a list of one: the text of an `env:` value that is an expression, the runner of a
     * `runs-on` that is a list or a cell of the matrix; `null` when the workflow does not say.
     *
     * @return array{0: mixed}|null
     */
    private function late(string $context): ?array
    {
        if ($context === 'runner.os') {
            return isset($this->world['late']) ? [$this->world['late']] : null;
        }
        $raw = str_starts_with($context, 'env.') && !($this->world['job'] ?? false) ? self::member($this->world['exprs'] ?? [], substr($context, 4)) : null;
        // (the value is evaluated in the same run, where no `env` is read: an `env:` cannot be shown to see the one it stands next to)
        $text = is_string($raw) ? GreenValues::text($raw, (new self(['env' => [], 'exprs' => [], 'open' => null] + $this->world))->value(...)) : null;

        return $text === null ? null : [$text];
    }

    /**
     * Whether `env.NAME` has a value the workflow sets that is neither evaluated ({@see self::late()}) nor one context that the policy decides, alone or
     * in a text (`${{ github.ref }}`, `refs/${{ vars.X }}`, `${{ secrets.TOKEN }}`): a call or an operator in a form {@see GreenValues} does not read
     * (`toJSON(1)`, `format('{0}', 'yes')`). Round 23 took such a value for one the policy decides, so an `if:` over it could be true and a
     * `continue-on-error` over it could be false.
     */
    private function unread(string $context): bool
    {
        $raw = str_starts_with($context, 'env.') ? self::member($this->world['exprs'] ?? [], substr($context, 4)) : null;
        $text = '(?:[^$]|\$(?!\{\{))*';
        $policy = '(?:' . self::POLICY . '|secrets\.[\w-]+|github\.(?:sha|run_id|run_number|run_attempt|workflow|job|server_url|workspace|token))';

        if (!is_string($raw)) {
            return false;
        }
        CiRegex::copies(strlen($raw));

        return preg_match('~^' . $text . '\$\{\{\s*' . $policy . '\s*\}\}' . $text . '$~i', $raw) !== 1;
    }

    /**
     * Whether the policy context may be read here, and is read for the first time in the expression. The matrix, the env and the runner cannot be read in the `if:`
     * of a job; the outputs of a needed job are read there only.
     */
    private function first(string $context): bool
    {
        $key = strtolower($context);
        $job = $this->world['job'] ?? false;
        $allowed = str_starts_with($key, 'needs.') ? $job : (!$job || preg_match($this->unless ? '~^(?:env|runner)\.~' : '~^(?:matrix|env|runner)\.~', $key) !== 1);
        if (!$allowed || isset($this->seen[$key])) {
            return false;
        }

        return $this->seen[$key] = true;
    }

    /**
     * The value the world gives a context, in a list of one (a key the cell of the matrix does not have is `null`), or `null` when the world does not say and the
     * context is the policy's.
     *
     * @return array{0: mixed}|null
     */
    private function known(string $context): ?array
    {
        $world = $this->world + ['event' => null, 'os' => null];
        [$kind, $path] = explode('.', $context, 2);
        if ($kind === 'matrix' && $this->readsMatrix()) {
            $node = $this->world['matrix'] ?? null;
            foreach (explode('.', $path) as $key) {
                $node = is_array($node) ? self::member($node, $key) : null;
            }
            // (round 29: the test that reads a value lowers or scans it, for each atom in each world: its bytes are charged to the work meter)
            CiRegex::bytesOf($node);

            return [$node];
        }
        $value = match (true) {
            $context === 'github.event_name' => $world['event'],
            $context === 'runner.os' => $world['os'],
            $kind === 'env' => $this->variable($path),
            default => $this->input($kind),
        };
        CiRegex::bytesOf($value);

        return $value === null ? null : [$value];
    }

    /**
     * The value of a context of the kind `inputs` (round 24; `null` for any other kind): empty in a run of an event that is not `workflow_dispatch` ("The inputs context ... is only available in a reusable
     * workflow or in a workflow triggered by workflow_dispatch"; the event of a call is the caller's, which the world does not say); else `null`, the policy's.
     */
    private function input(string $kind): ?string
    {
        $event = $this->world['event'] ?? null;

        return $kind === 'inputs' && is_string($event) && $event !== 'workflow_dispatch' ? '' : null;
    }

    /** Whether the world says the cell of the matrix, and the expression may read it: the `if:` of a job may not, its `continue-on-error` may. */
    private function readsMatrix(): bool
    {
        return isset($this->world['matrix']) && (!($this->world['job'] ?? false) || $this->unless);
    }

    /**
     * The value of `env.NAME`: what an `env:` writes out; the empty string for a name that no `env:` sets when nothing can set it at run time; `null` (the
     * policy's) for a name whose value is an expression or that a script may set, and in the `if:` of a job, which cannot read `env`.
     */
    private function variable(string $name): ?string
    {
        $world = $this->world + ['env' => [], 'job' => false, 'open' => null];
        if ($world['job']) {
            return null;
        }
        $value = self::member($world['env'], $name);
        if (is_string($value)) {
            return $value;
        }

        CiRegex::copies(count($world['open'] ?? []));

        return $world['open'] === null || in_array($name, $world['open'], true) ? null : '';
    }

    /**
     * The member of a map by its name, without case.
     *
     * @param array<array-key, mixed> $map
     */
    private static function member(array $map, string $key): mixed
    {
        // (round 28: a map of the world is looked through in each world, for each atom that reads it)
        CiRegex::copies(count($map));
        foreach ($map as $name => $value) {
            if (strtolower((string) $name) === $key) {
                return $value;
            }
        }

        return null;
    }

    /**
     * Whether a policy context is tested in a way that it can pass and can fail: a branch, a repository or a runner against a string that is not empty, with `==`
     * or `!=`; a context that may hold anything ({@see self::FREE_RE}) against any literal.
     */
    private static function policy(string $context, mixed $literal, bool $order): bool
    {
        if (preg_match(self::FREE_RE, $context) === 1) {
            return true;
        }
        $values = ['github.ref_type' => ['branch', 'tag'], 'runner.os' => ['linux', 'windows', 'macos']][$context] ?? null;

        return !$order && is_string($literal) && $literal !== '' && ($values === null || in_array(strtolower($literal), $values, true));
    }

    /**
     * An atom in one of its forms: the context, the test of one value of it (`null` when the values do not compare), the literal it is tested against (`false` for
     * a context alone) and whether the test is an order.
     *
     * @return array{0: string, 1: Closure(mixed): (bool|null), 2: mixed, 3: bool}|null
     */
    private static function parse(string $atom): ?array
    {
        $context = '(' . self::KNOWN . '|' . self::POLICY . ')';
        $operator = '(==|!=|<=|>=|<|>)';
        if (preg_match('~^' . $context . '$~i', $atom, $m) === 1) {
            return [$m[1], static fn(mixed $v): bool => $v !== null && $v !== false && $v !== '' && $v !== 0 && $v !== 0.0, false, false];
        }
        if (preg_match('~^' . $context . '\s*' . $operator . '\s*(' . self::LITERAL . ')$~i', $atom, $m) === 1) {
            return [$m[1], self::comparison($m[2], self::literal($m[3]), false), self::literal($m[3]), strlen(trim($m[2], '=!')) > 0];
        }
        if (preg_match('~^(' . self::LITERAL . ')\s*' . $operator . '\s*' . $context . '$~i', $atom, $m) === 1) {
            return [$m[3], self::comparison($m[2], self::literal($m[1]), true), self::literal($m[1]), strlen(trim($m[2], '=!')) > 0];
        }
        if (preg_match('~^(contains|startsWith|endsWith)\(\s*' . $context . '\s*,\s*(\x27(?:[^\x27]|\x27\x27)+\x27)\s*\)$~i', $atom, $m) === 1) {
            $needle = strtolower((string) self::literal($m[3]));
            $function = strtolower($m[1]);

            return [$m[2], static fn(mixed $v): ?bool => is_array($v) ? null : match ($function) {
                'contains' => str_contains(self::text($v), $needle),
                'startswith' => str_starts_with(self::text($v), $needle),
                default => str_ends_with(self::text($v), $needle),
            }, $needle, false];
        }

        return null;
    }

    /**
     * The test `value operator literal` (or `literal operator value` when `$flipped`); an order compares two numbers, and says nothing of anything else.
     *
     * @return Closure(mixed): (bool|null)
     */
    private static function comparison(string $operator, mixed $literal, bool $flipped): Closure
    {
        return static function (mixed $value) use ($operator, $literal, $flipped): ?bool {
            if (is_array($value)) {
                return null;
            }
            if ($operator === '==' || $operator === '!=') {
                $equal = self::equal($value, $literal);

                return $equal === null ? null : $equal === ($operator === '==');
            }

            return $flipped ? self::ordered($operator, $literal, $value) : self::ordered($operator, $value, $literal);
        };
    }

    /** An order of two values of the expression syntax: of two numbers; `null` when one of them is a string or no number. */
    private static function ordered(string $operator, mixed $left, mixed $right): ?bool
    {
        [$a, $b] = [self::number($left), self::number($right)];
        if ($a === null || $b === null || is_string($left) || is_string($right)) {
            return null;
        }

        return match ($operator) {
            '<' => $a < $b,
            '<=' => $a <= $b,
            '>' => $a > $b,
            default => $a >= $b,
        };
    }

    /** The value of a literal of the expression syntax. */
    private static function literal(string $text): mixed
    {
        return match (true) {
            $text[0] === "'" => str_replace("''", "'", substr($text, 1, -1)),
            strtolower($text) === 'true', strtolower($text) === 'false' => strtolower($text) === 'true',
            strtolower($text) === 'null' => null,
            default => (float) $text,
        };
    }

    /** A value as the functions of the expression syntax read it: a string, in lower case (they ignore case). */
    private static function text(mixed $value): string
    {
        return strtolower(is_bool($value) ? ($value ? 'true' : 'false') : (is_scalar($value) ? (string) $value : ''));
    }

    /**
     * `==` of the expression syntax: two strings without case; any other pair as numbers (`null` and `''` are 0, `true` is 1, a string that is no number equals
     * nothing). `null` (neither) when a string is a number only in a form round 22 did not read and the two readings differ.
     */
    private static function equal(mixed $a, mixed $b): ?bool
    {
        if (is_string($a) && is_string($b)) {
            return strtolower($a) === strtolower($b);
        }
        [$x, $y] = [self::number($a), self::number($b)];
        $plain = $x !== null && $y !== null && $x === $y;
        [$x, $y] = [self::number($a, true), self::number($b, true)];

        return $plain === ($x !== null && $y !== null && $x === $y) ? $plain : null;
    }

    /**
     * A value as a number. A string is one in the forms the runner's parser reads: digits with a fraction (round 22), and with `$every`, a sign, an exponent, a
     * fraction with no digit on one side, `0x` and `0o` digits, and `Infinity`.
     */
    private static function number(mixed $value, bool $every = false): ?float
    {
        return match (true) {
            $value === null => 0.0,
            is_bool($value) => $value ? 1.0 : 0.0,
            is_int($value), is_float($value) => (float) $value,
            is_string($value) => trim($value) === '' ? 0.0 : (preg_match('~^-?\d+(?:\.\d+)?$~', trim($value)) === 1 ? (float) $value : ($every ? self::otherNumber(trim($value)) : null)),
            default => null,
        };
    }

    /** A string that is a number in a form other than plain digits (`+1`, `1e3`, `.5`, `5.`, `0x10`, `0o17`, `-Infinity`), or `null`. */
    private static function otherNumber(string $text): ?float
    {
        return match (true) {
            preg_match('~^[+-]?(?:\d+\.?\d*|\.\d+)(?:[eE][+-]?\d+)?$~', $text) === 1 => (float) $text,
            preg_match('~^0x[0-9a-fA-F]+$~', $text) === 1 => (float) hexdec(substr($text, 2)),
            preg_match('~^0o[0-7]+$~', $text) === 1 => (float) octdec(substr($text, 2)),
            preg_match('~^[+-]?Infinity$~', $text) === 1 => $text[0] === '-' ? -INF : INF,
            default => null,
        };
    }
}
