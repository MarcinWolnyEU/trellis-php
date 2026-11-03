<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

use Closure;

/**
 * Travis CI walker (no upstream file). Reads the phases whose failure fails
 * the build — `before_install`, `install`, `before_script`, `script` (a
 * string or a list; booleans and `skip` are ignored) — at the top level and
 * in each `jobs.include[]` / `matrix.include[]` entry. The `after_success`,
 * `after_failure`, `after_script`, `before_deploy`, `after_deploy` and
 * `before_cache` phases do not fail the build: their commands are collected
 * as non-gating. Travis runs each item with `eval "${cmd}"; result=$?` and no `set -e`:
 * of a multi-line item only the last command decides ({@see CiCommands::NO_ERREXIT}) unless the item passes the status on
 * ({@see ExitStatus}) or sets `-e` itself, and a pipeline exits with its last command ({@see CiCommands::NO_PIPEFAIL}).
 * The variables of `env:` (`global`, the entries of a matrix, an entry's own) are the file's, not the environment's ({@see CiEnvironment}): a test
 * of one in a script is no guard. `import:` is recorded as an external, never followed, and (round 24) costs the credit of the file, because the
 * imported configuration is merged into this one.
 *
 * Round 24 reads the jobs the way Travis builds them (docs: "Build Matrix", "Build Stages", "Conditional Builds, Stages and Jobs"; where the docs are
 * silent, the sources travis-yml and travis-conditions):
 *
 * - **which jobs there are.** The root makes a job for every combination of its expansion keys ({@see self::EXPANSION}, and the entries of `env.jobs`).
 *   With `jobs.include`, the root makes jobs of its own only when it expands to more than one; else the included jobs are the build, and each takes
 *   from the root the phases it does not set itself ("the explicit jobs completely define your build"). An included job takes the first value of each
 *   expansion key it does not set.
 * - **which of them run.** The `if:` of the build, of the stage and of the job are evaluated together, in every world the environment can make
 *   ({@see CiConditions::some()}), with the variables of `env.global` (the last assignment of a name wins) and, for the build and the stage, of the
 *   entries of `env.jobs`; for a job, of its own `env:`. The stage of a job that names none is the stage of the job before it, and `test` for the first
 *   and for the jobs of the root. `branches:` (of the file, or of an included job) that let no branch through, and `jobs.exclude` entries that match every
 *   job of the root, leave nothing.
 * - **which of them may fail.** A `jobs.allow_failures` entry allows every job that has the value of each key of the entry, whatever the keys are
 *   (`php:`, `env:`, `name:`, `stage:`, …; numbers compare as numbers): `php: ['8.3']` with `allow_failures: [{php: '8.3'}]` allows the only job there is.
 *   A key the job shows no value for (an `if:`, `dist:`, …) matches as well, which only takes credit away; `name:` and `env:` do not, since a job without
 *   them has none ({@see self::NO_DEFAULT}). An included job with an `allow_failure:` of its own other than `false` may fail too.
 * - **what the conditions know** (from the fuzz of round 24). `os`, `language` (default `ruby`) and `dist`, when the file gives one value, are constants
 *   of the conditions; a default that is not settled (`dist`, round 25) is not read ({@see self::facts()}); a variable an `if:` reads is no guard of the scripts ({@see self::conditionNames()});
 *   the items of all phases run in one bash script, so an item with `exit`, `exit 0` or `exit $X` ends the job before the items after it
 *   ({@see self::EXIT_RE}); the root phases an included job takes are read with the names of its `env:`.
 *
 * A condition in a form that is not evaluated, a `conditions:` version other than `v1`, and more jobs than are read cost the credit of what depends on them.
 *
 * @phpstan-import-type Walked from CiCollector
 */
final class TravisWalker
{
    private const PHASES = ['before_install', 'install', 'before_script', 'script'];
    private const NON_GATING_PHASES = ['after_success', 'after_failure', 'after_script', 'before_deploy', 'after_deploy', 'before_cache'];
    /** The keys of the root whose list of values makes one job for each value (travis-yml, the matrix expansion keys); `env` is read apart. */
    private const EXPANSION = 'php node_js python rvm ruby jdk go perl perl6 scala elixir otp_release rust dart d ghc haxe julia lein mono dotnet r smalltalk nix crystal hhvm gemfile compiler os arch osx_image xcode_sdk xcode_scheme';
    /** The keys of an `allow_failures` or `exclude` entry that a job without a value for them does not match (any other key has a default the file does not show). */
    private const NO_DEFAULT = ['name' => 1, 'env' => 1];
    /** The most jobs of the root that are read. */
    private const MAX_CELLS = 64;
    private const UNREAD = 'an if: of the build, the stage or the job is in a form that is not evaluated';
    private const NEVER = 'the if: of the build, the stage and the job cannot hold together in any build, with the variables the file sets';
    private const IMPORTED = 'import: merges a configuration that is not read into this one';

    /** @var array<string, mixed> the `if:` of each stage of `stages:`, by its name in lower case */
    private array $stages = [];
    /** An `exit` that may leave with 0: alone, with `0`, or with a value that is not written out. */
    /** The values of `os`, `dist` and `language` Travis knows (travis-yml `schema/def/os.rb`, `dist.rb`, `language.rb` and `lang/*.rb`), not their aliases. */
    private const OSES = 'linux osx windows freebsd linux-ppc64le';
    private const DISTS = 'trusty precise xenial bionic focal jammy noble server-2016 rhel8';
    private const LANGUAGES = 'android c clojure cpp crystal csharp d dart elixir elm erlang generic go groovy hack haskell haxe java julia matlab nix node_js perl perl6 php python r ruby objective-c rust scala shell smalltalk';
    private const EXIT_RE = '~(?:^|[\s;&|({])exit(?:\s+(?:0(?!\d)|[^\d\s;&|)])|\s*(?:$|[;&|)}]))~m';
    /** @var array<string, string> the variables of `env:` as the `if:` of the build and of a stage read them */
    private array $fixed;
    /** @var list<array<array-key, mixed>> the entries of `allow_failures` */
    private array $allowed;
    /** @var array<string, string> the variables of `env.global` as the `if:` of an included job reads them */
    private array $global;
    /** @var array<array-key, mixed> the expansion keys of the root and their values */
    private array $expansion;
    /** @var array<array-key, array{0: float|null, 1: int|null}> each text of an entry or a job as {@see self::same()} compares it, worked out once (round 29) */
    private array $compared = [];
    /** @var array<array-key, int> the number of each text {@see self::compared()} made, given once (round 30), so two texts are compared as two numbers */
    private array $texts = [];

    /** @param array<array-key, mixed> $data */
    private function __construct(private readonly array $data, private readonly CiCollector $out)
    {
        $this->fixed = CiEnvironment::travisFixed($data['env'] ?? null, true) + $this->facts($data);
        $this->allowed = self::entries($data, 'allow_failures');
        // (round 28: read once, not again for each included job: the jobs by the keys of the root were a product)
        $this->global = CiEnvironment::travisFixed($data['env'] ?? null, false);
        $this->expansion = array_intersect_key($data, array_flip(explode(' ', self::EXPANSION)));
        foreach (CiWalk::list($data['stages'] ?? null) as $stage) {
            $name = is_string($stage) ? $stage : (CiWalk::map($stage)['name'] ?? null);
            is_string($name) && $this->stages[strtolower($name)] = CiWalk::map($stage)['if'] ?? null;
        }
    }

    /**
     * @param array<array-key, mixed> $data
     * @return Walked
     */
    public static function walk(array $data, CiBudget $budget): array
    {
        $out = new CiCollector($budget, CiCommands::NO_PIPEFAIL | CiCommands::NO_ERREXIT);
        $walker = new self($data, $out);
        // (round 24, from the fuzz: a variable an `if:` reads is no guard of the scripts on an environment the condition leaves free)
        $variables = CiEnvironment::ofTravis($data['env'] ?? null) + self::conditionNames($data, $out->budget);
        $off = self::fileReason($data);
        $included = self::entries($data, 'include');
        $cells = $walker->rootCells();
        // (the root makes jobs of its own when no job is included, and when it expands to more than one)
        $own = $included === [] || $cells === null || count($cells) > 1;
        $joined = [];
        $taken = $walker->included($included, $off, $variables, $joined);
        // (round 24: a root phase that an included job takes runs with the env: of that job, after the root's: a test of one of its variables is no guard)
        self::phases($data, $out, $off ?? ($own ? $walker->rootReason($cells) : null), $own ? $variables : $joined + $variables, $own ? null : $taken);
        if (isset($data['import'])) {
            $out->external('import:');
        }

        return $out->result();
    }

    /**
     * Read the included jobs, each in the stage it names or the stage of the job before it (`test` for the first); and say, for each phase, whether an
     * included job that runs by itself and gates takes it from the root (it sets none of its own).
     *
     * @param list<array<array-key, mixed>> $entries
     * @param array<string, list<string>|null> $variables the variables the root sets for the commands
     * @param array<string, list<string>|null> $joined the variables the jobs that take a phase from the root set
     * @return array<string, bool>
     */
    private function included(array $entries, ?string $off, array $variables, array &$joined): array
    {
        $taken = array_fill_keys(self::PHASES, false);
        $stage = 'test';
        foreach ($entries as $entry) {
            $this->out->budget->node();
            $stage = is_string($entry['stage'] ?? null) ? $entry['stage'] : $stage;
            $why = $off ?? $this->jobReason(['stage' => $stage] + $entry);
            $own = CiEnvironment::ofTravis($entry['env'] ?? null);
            // (round 28: the variables of the root are read again for each included job: charged to the work meter)
            CiRegex::work(count($variables));
            self::phases($entry, $this->out, $why, $own + $variables);
            $joined += array_diff(self::PHASES, array_keys($entry)) === [] ? [] : $own;
            foreach (self::PHASES as $phase) {
                $taken[$phase] = $taken[$phase] || ($why === null && !array_key_exists($phase, $entry));
            }
        }

        return $taken;
    }

    /**
     * Why nothing of the file is credited: an `import:`, a `conditions:` version whose syntax is not the one that is read, or `branches:` that let no
     * branch through.
     *
     * @param array<array-key, mixed> $data
     */
    private static function fileReason(array $data): ?string
    {
        if (isset($data['import'])) {
            return self::IMPORTED;
        }
        if (isset($data['conditions']) && $data['conditions'] !== 'v1') {
            return 'conditions: names a version of the condition syntax that is not read';
        }

        return self::branchReason($data);
    }

    /**
     * Why the `branches:` of the file, or of an included job, let no branch through (docs, "Safelisting or Blocklisting Branches": "If you use both a
     * safelist and a blocklist, the safelist takes precedence"), or name one in a form that is not read; `null` when some branch passes.
     *
     * @param array<array-key, mixed> $node
     */
    private static function branchReason(array $node): ?string
    {
        if (!array_key_exists('branches', $node)) {
            return null;
        }
        $branches = CiWalk::map($node['branches']);
        $filter = $branches === [] ? ['only' => $node['branches']] : $branches;
        $some = isset($filter['only']) ? CiPatterns::someName($filter['only'], [], false) : CiPatterns::someName(null, $filter['except'] ?? [], false);

        return $some === true ? null : 'branches: lets no branch through, or names one in a form that is not read';
    }

    /**
     * The entries of `jobs.<key>` and of `matrix.<key>` (`include`, `exclude`, `allow_failures`), each a map.
     *
     * @param array<array-key, mixed> $data
     * @return list<array<array-key, mixed>>
     */
    private static function entries(array $data, string $key): array
    {
        $found = [];
        foreach (['jobs', 'matrix'] as $section) {
            foreach (CiWalk::list(CiWalk::map($data[$section] ?? null)[$key] ?? null) as $entry) {
                $found[] = CiWalk::map($entry);
            }
        }

        return $found;
    }

    /**
     * The jobs the root makes: one map of key and value for every combination of its expansion keys and of the entries of `env.jobs`; `null` when there
     * are more than are read.
     *
     * @return list<array<string, mixed>>|null
     */
    private function rootCells(): ?array
    {
        $cells = [['stage' => 'test']];
        foreach ($this->axes() as $key => $values) {
            $values = is_array($values) && array_is_list($values) ? $values : [$values];
            // (round 27: the jobs are counted before they are built, each value charged as before; 60 versions by 6,000 entries of `env.jobs` were a fatal)
            $this->out->budget->node(count($values));
            if (count($cells) * count($values) > self::MAX_CELLS) {
                return null;
            }
            $next = [];
            foreach ($values as $value) {
                foreach ($cells as $cell) {
                    $next[] = $cell + [(string) $key => $value];
                }
            }
            $cells = $next === [] ? $cells : $next;
        }

        return $cells;
    }

    /**
     * The keys of the root that make one job for each of their values: the expansion keys, and `env` with the entries of `env.jobs` (or the whole
     * value, when it has no parts).
     *
     * @return array<array-key, mixed>
     */
    private function axes(): array
    {
        $env = $this->data['env'] ?? null;
        $map = CiWalk::map($env);
        $jobs = $map === [] ? $env : ($map['jobs'] ?? $map['matrix'] ?? null);

        return $this->expansion + ($jobs === null ? [] : ['env' => $jobs]);
    }

    /**
     * Why no job of the root runs by itself and gates: the `if:` of the build and of the stage `test` never hold together, or every job of the root is
     * excluded or allowed to fail; `null` when one does.
     *
     * @param list<array<string, mixed>>|null $cells
     */
    private function rootReason(?array $cells): ?string
    {
        $why = $this->never(null, $this->fixed, 'test');
        if ($why !== null || $cells === null) {
            return $why ?? 'the root makes more jobs than are read';
        }
        $excluded = self::entries($this->data, 'exclude');
        foreach ($cells as $cell) {
            if ($this->matching($cell, $excluded) === null && $this->matching($cell, $this->allowed) === null) {
                return null;
            }
        }

        return 'every job of the root is excluded (jobs.exclude) or allowed to fail (jobs.allow_failures)';
    }

    /**
     * Why an included job does not run by itself and gate: its `if:`, with those of the build and of its stage, or an `allow_failures` entry that matches
     * it. The job has the values of the root it does not set (the first of each expansion key).
     *
     * @param array<array-key, mixed> $entry the entry, with the stage it is in
     */
    private function jobReason(array $entry): ?string
    {
        $fixed = CiEnvironment::travisFixed($entry['env'] ?? null, true) + $this->facts($this->rootValues($entry)) + $this->global;
        $why = self::branchReason($entry) ?? $this->never($entry['if'] ?? null, $fixed, (string) $entry['stage']);
        if ($why !== null) {
            return $why;
        }
        // (round 24: the schema of an included job has `allow_failure:` of its own, beside the entries of `jobs.allow_failures`)
        $allowed = CiWalk::isFalse($entry['allow_failure'] ?? false) ? $this->matching($this->rootValues($entry), $this->allowed) : 'allow_failure';

        return $allowed === null ? null : 'jobs.allow_failures allows the job to fail (' . $allowed . ')';
    }

    /**
     * The attributes of a build or a job that the file fixes, as the conditions read them (round 24): `os`, `language` and `dist`, each when it is one
     * value (a list of several makes several jobs: the attribute is then what the run decides). Round 25 (travis-yml `schema/def/os.rb`, `language.rb`,
     * `dist.rb`): a value is read as Travis normalizes it (lower case, `macos` is `osx`, `swift` is `objective-c`), and one Travis does not know is not
     * read. A default is a fact only where it is settled: `language` is `ruby`; `os` is `linux`, but `osx` for `objective-c` and not settled beside an
     * `osx_image:` or an unknown language; `dist` has no default that holds at every date, so a condition that reads a `dist` the file does not give is
     * not read ({@see CiConditions::OPAQUE}).
     *
     * @param array<array-key, mixed> $node
     * @return array<string, string>
     */
    private function facts(array $node): array
    {
        $facts = [];
        foreach (['language', 'os', 'dist'] as $key) {
            $facts['@' . $key] = $this->fact($key, $node, $facts['@language'] ?? null);
        }

        return array_filter($facts, static fn(?string $value): bool => $value !== null);
    }

    /**
     * One attribute of a job: as it is written (a list of one is its value), the default where it is not, `null` for a list of several (the job
     * expands), {@see CiConditions::OPAQUE} for anything else.
     *
     * @param array<array-key, mixed> $node
     */
    private function fact(string $key, array $node, ?string $language): ?string
    {
        $value = $node[$key] ?? $this->data[$key] ?? null;
        $value = is_array($value) && count($value) === 1 ? reset($value) : $value;
        // (round 29: the bytes of a string of the file read for each item of a list, CiRegex::bytes())
        CiRegex::bytesOf($value);
        if (is_string($value)) {
            return self::normalFact($key, strtolower(trim($value)));
        }
        if ($value === null) {
            return $this->defaultFact($key, $node, $language);
        }

        return $key !== 'language' && is_array($value) && count($value) > 1 ? null : CiConditions::OPAQUE;
    }

    /**
     * The value Travis gives an attribute the file does not set, where it is settled; else {@see CiConditions::OPAQUE}.
     *
     * @param array<array-key, mixed> $node
     */
    private function defaultFact(string $key, array $node, ?string $language): string
    {
        $mac = isset($node['osx_image']) || isset($this->data['osx_image']);

        return match ($key) {
            'language' => 'ruby',
            'os' => $language === CiConditions::OPAQUE || $language === 'objective-c' || $mac ? CiConditions::OPAQUE : 'linux',
            default => CiConditions::OPAQUE,
        };
    }

    /** A value of `os`, `language` or `dist` as Travis normalizes it; {@see CiConditions::OPAQUE} for one it does not know. */
    private static function normalFact(string $key, string $value): string
    {
        $known = $key === 'dist' ? self::DISTS : ($key === 'os' ? self::OSES : self::LANGUAGES);

        // (an alias Travis normalizes, `macos` for `osx`, is not read either: round 24 read it as it is written, and credit does not go up)
        return in_array($value, explode(' ', $known), true) ? $value : CiConditions::OPAQUE;
    }

    /**
     * The variables the `if:` of the build, of a stage or of an included job reads (`env(NAME)`), as names whose value the scripts cannot be read with.
     *
     * @param array<array-key, mixed> $data
     * @return array<string, null>
     */
    private static function conditionNames(array $data, CiBudget $budget): array
    {
        $ifs = [$data['if'] ?? null];
        foreach ([...CiWalk::list($data['stages'] ?? null), ...self::entries($data, 'include')] as $node) {
            $ifs[] = CiWalk::map($node)['if'] ?? null;
        }
        $ifs = array_filter($ifs, is_string(...));
        // (round 29: the bytes are charged before they are joined: 2,000 entries with an alias of 100 KB as their if: were a fatal at 128M)
        $budget->bytes(array_sum(array_map(strlen(...), $ifs)) + count($ifs));
        preg_match_all('~\benv\(\s*([A-Za-z_]\w*)\s*\)~i', implode("\n", $ifs), $found);

        return array_fill_keys($found[1], null);
    }

    /**
     * An included job with the values of the root it does not set: the first of each expansion key.
     *
     * @param array<array-key, mixed> $entry
     * @return array<array-key, mixed>
     */
    private function rootValues(array $entry): array
    {
        foreach ($this->expansion as $key => $values) {
            $entry += [$key => is_array($values) ? ($values[0] ?? null) : $values];
        }

        return $entry;
    }

    /**
     * Why the `if:` of the build, of a stage and of a job never hold together, or `null` when they can.
     *
     * @param array<string, string> $fixed the variables of `env:` as the job reads them
     */
    private function never(mixed $if, array $fixed, string $stage): ?string
    {
        CiRegex::bytes(strlen($stage));
        $conditions = [[$this->data['if'] ?? null, $this->fixed], [$this->stages[strtolower($stage)] ?? null, $this->fixed], [$if, $fixed]];
        $can = CiConditions::some(true, $conditions, static fn(Closure $holds): bool => $holds(0) && $holds(1) && $holds(2));

        return $can === null ? self::UNREAD : ($can ? null : self::NEVER);
    }

    /**
     * The first entry (of `allow_failures`, of `exclude`) that matches a job, as its keys; `null` when none does. An entry matches when the job has the
     * value of every key of the entry.
     *
     * @param array<array-key, mixed> $job
     * @param list<array<array-key, mixed>> $entries
     */
    private function matching(array $job, array $entries): ?string
    {
        foreach ($entries as $entry) {
            // (round 28: every job is read against the entries, each charged to the work meter before: 3,200 included jobs by 3,200 entries took 14.8 s)
            CiRegex::work(max(1, count($entry)));
            foreach ($entry as $key => $value) {
                if (!$this->same($value, $job[$key] ?? null, isset(self::NO_DEFAULT[$key]))) {
                    continue 2;
                }
            }

            return implode(', ', array_map(strval(...), array_keys($entry)));
        }

        return null;
    }

    /**
     * Whether a value of an entry is the value of a job: two scalars that are the same text or the same number, two `env:` settings of the same pairs; a
     * value the job does not show (`$strict`: a key without a default) or that cannot be compared counts as the same, which only takes credit away.
     */
    private function same(mixed $wanted, mixed $has, bool $strict): bool
    {
        if ($has === null) {
            return !$strict;
        }
        [$a, $b] = [$this->compared($wanted), $this->compared($has)];
        if ($a[0] !== null && $b[0] !== null) {
            return $a[0] === $b[0];
        }

        return $a[1] === null || $b[1] === null || $a[1] === $b[1];
    }

    /**
     * A value as {@see self::same()} compares it: its number when it is numeric, and its text with each run of white space made one space; `null` for a
     * value that is no scalar. Round 29 (F5 of the review of round 28): a text is worked out once, its bytes charged to the work meter: one alias of 100 KB
     * in 256 included jobs and 256 `allow_failures` entries was read 2 x 256 x 256 times (8 s). Round 30: each text is given a number once, and two texts
     * are compared by their numbers; two strings of the same length that differ only at the end were still scanned for each pair (512 x 512: 3.1 s).
     *
     * @return array{0: float|null, 1: int|null}
     */
    private function compared(mixed $value): array
    {
        if (!is_string($value)) {
            return [is_numeric($value) ? (float) $value : null, is_scalar($value) ? $this->number(is_bool($value) ? ($value ? 'true' : 'false') : (string) $value) : null];
        }
        if (!isset($this->compared[$value])) {
            CiRegex::bytes(strlen($value));
            $text = trim((string) preg_replace('~\s+~', ' ', $value));
            $this->compared[$value] = [is_numeric($value) ? (float) $value : null, $this->number($text)];
        }

        return $this->compared[$value];
    }

    /** The number of a text, the same for the same text ({@see self::compared()}). */
    private function number(string $text): int
    {
        return $this->texts[$text] ??= count($this->texts);
    }

    /**
     * @param array<array-key, mixed> $node
     * @param array<string, list<string>|null> $variables the variables the file sets for the commands of the node
     * @param array<string, bool>|null $taken for the root of a build that is made of its included jobs: whether an included job that gates takes the phase
     */
    private static function phases(array $node, CiCollector $out, ?string $why, array $variables, ?array $taken = null): void
    {
        $shell = [CiEnvironment::modes($variables), $out->names($variables)];
        $ended = null;
        foreach (self::PHASES as $phase) {
            $unused = ($taken[$phase] ?? true) ? null : 'no job of jobs.include that runs by itself and gates takes this phase from the root';
            $ended = self::collect($node[$phase] ?? null, $why ?? $unused ?? $ended, $out, $shell) ?? $ended;
        }
        foreach (self::NON_GATING_PHASES as $phase) {
            self::collect($node[$phase] ?? null, "the {$phase} phase does not fail the build", $out, $shell);
        }
    }

    /**
     * Collect the items of a phase; give why the items after them do not gate, when one of them may end the build script with 0 (round 24: the items of
     * all phases run in one bash script, and `exit`, `exit 0` or `exit $X` in one ends the job before the next).
     *
     * @param array{0: int, 1: list<string>} $shell the modes and the names the variables of the file give a command
     */
    private static function collect(mixed $value, ?string $why, CiCollector $out, array $shell): ?string
    {
        $ended = null;
        foreach (CiWalk::strings($value, $out->budget) as $command) {
            if ($command !== 'skip') {
                $out->command($command, $why ?? $ended, null, true, $shell[0], $shell[1]);
                $ended ??= preg_match(self::EXIT_RE, $command) === 1 ? 'an item before it may end the build script (exit)' : null;
            }
        }

        return $ended;
    }
}
