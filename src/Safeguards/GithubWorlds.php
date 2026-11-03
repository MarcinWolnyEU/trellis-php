<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

use Generator;

/**
 * The runs a GitHub workflow can have, for the `if:` of a step or a job (no upstream file; round 22): a **world** is one event that starts the workflow, one
 * cell of the matrix of the job, the `env:` in force and the runner, as far as the workflow writes them out ({@see GreenAtoms} evaluates an `if:` in each, and
 * {@see GreenCondition::gates()} credits a step whose `if:` can be true in one). What the workflow does not write out is left unsaid, and is then the policy's:
 * an `env` whose value is an expression or that a step may set at run time (some script of the workflow writes to `$GITHUB_ENV`; when none does, a variable
 * that no `env:` sets is empty in every run), a runner that is a label of the repository, a matrix that is an expression, and the event of a workflow that is
 * called by another one.
 */
final class GithubWorlds
{
    private const MANUAL = 'the workflow runs only on workflow_dispatch';
    private const NO_CRON = 'the workflow runs only on workflow_dispatch or a schedule without a cron, which starts nothing';
    /** The most cells of a matrix that an `if:` is evaluated on; a larger matrix is not evaluated. */
    private const MAX_CELLS = 64;
    /** The most keys of a matrix that are read, its lists and the keys of its `include` entries (round 27): each cell holds them; a wider matrix is a limit of the file. */
    private const MAX_KEYS = 64;
    /** The key that marks a cell an `include` entry made of its own: a later entry is not added to it. */
    private const OWN = "\0own";

    /**
     * The events a run of the workflow can have: its triggers (`on:`), or `null` (not known) when it has none that is read but `workflow_call` (the event is
     * the caller's). Round 25 (from the fuzz): a run by hand (`workflow_dispatch`) gates nothing, as for a whole workflow
     * ({@see GithubWalker}), and a `schedule` without a `cron` entry starts nothing: neither is a world.
     *
     * @return list<string|null>
     */
    public static function events(mixed $on): array
    {
        $triggers = array_values(array_filter(is_array($on) ? (array_is_list($on) ? $on : array_keys($on)) : [$on], is_string(...)));
        $cron = array_filter(CiWalk::list(CiWalk::map($on)['schedule'] ?? null), static fn(mixed $entry): bool => is_string(CiWalk::map($entry)['cron'] ?? null));
        $triggers = array_values(array_diff($triggers, $cron === [] ? ['workflow_dispatch', 'schedule'] : ['workflow_dispatch']));
        // (round 27: each event once: a run is a world for each event and each cell, and `on: [push, push, …]` made as many of each)
        $events = array_values(array_unique(array_diff($triggers, ['workflow_call'])));

        // (round 25, from the fuzz: the world of a call, whose event is the caller's and never `workflow_call`, stands only for a workflow without a
        // trigger of its own; a run when called gates only when a workflow that gates calls it, `ReusableWorkflows`)
        return $events === [] ? [null] : $events;
    }

    /**
     * Why the filters of every trigger that is not `workflow_dispatch` keep it from starting the workflow (round 24), or `null`. What is read: a trigger
     * whose `branches-ignore` list holds `'**'` starts nothing when it has no `tags:` and either no `tags-ignore` or one whose list holds `'**'`. That is
     * one half of GitHub's rule "If you define only tags/tags-ignore or only branches/branches-ignore, the workflow won't run for events affecting the
     * undefined Git ref" (a trigger with branch filters only does not run for tags). The other half is not read: a trigger with only `tags` or
     * `tags-ignore` never runs for a branch, and a `branches-ignore: '**'` written as a string is not read as a list (open, `LOOSE_ENDS.md`, "To file
     * as GitHub issues", item 13).
     */
    public static function silenced(mixed $on): ?string
    {
        $triggers = is_array($on) && !array_is_list($on) ? array_diff_key($on, ['workflow_dispatch' => true]) : [];
        // (round 25: a `schedule` without a `cron` entry starts nothing either)
        if (self::events(['schedule' => $triggers['schedule'] ?? null]) === [null]) {
            unset($triggers['schedule']);
        }
        foreach ($triggers as $config) {
            if (!self::ignoresAll(CiWalk::map($config))) {
                return null;
            }
        }

        return $triggers === [] ? null : 'the filters of every trigger (branches-ignore: **) keep it from running the workflow';
    }

    /**
     * Whether the filters of a trigger ignore every branch (`branches-ignore: '**'`) and every tag (no `tags:`, or `tags-ignore: '**'` beside it: round
     * 25, from the fuzz).
     *
     * @param array<array-key, mixed> $config
     */
    private static function ignoresAll(array $config): bool
    {
        $tags = !isset($config['tags']) && (!isset($config['tags-ignore']) || in_array('**', CiWalk::list($config['tags-ignore']), true));

        return $tags && in_array('**', CiWalk::list($config['branches-ignore'] ?? null), true);
    }

    /**
     * The worlds of a step: one for each event and each cell. A job (`$job` is `null`) has the events only: its `if:` reads neither the matrix nor the env.
     * Round 28: {@see self::each()} makes them one at a time, as they are read.
     *
     * @param array<array-key, mixed>|null $job
     * @param array<array-key, mixed> $env
     * @param list<string|null> $events
     * @param list<array<array-key, mixed>>|null $cells
     * @return list<array{event?: string|null, os?: string|null, late?: string|null, matrix?: array<array-key, mixed>|null, env?: array<string, string>, exprs?: array<string, string>, job?: bool, open?: list<string>|null}>
     */
    public static function of(?array $job, array $env, array $events, ?array $cells, bool $closed = false): array
    {
        return iterator_to_array(self::each($job, [$env], $events, $cells, $closed), false);
    }

    /**
     * The worlds of {@see self::of()}, made one at a time as they are read (round 28: round 27 made all of them first, and 64 cells by 5,000 events were a
     * fatal at 128M); the variables of `env:`, read again for each step, are charged to the work meter ({@see CiRegex::copies()}). Round 29: the levels of
     * `env:` are joined here, when the first world is read, and charged before (F6 of the review of round 28: they were joined for each step that has an
     * `if:`, and an `if:` that does not parse reads no world, so 4,000 steps by 12,000 variables were copied and never charged).
     *
     * @param array<array-key, mixed>|null $job
     * @param list<array<array-key, mixed>> $levels the `env:` in force, the nearest level first (the step's, the job's, the workflow's)
     * @param list<string|null> $events
     * @param list<array<array-key, mixed>>|null $cells the cells of the matrix ({@see self::cells()})
     * @param bool $closed no script of the workflow writes to `$GITHUB_ENV`: a variable that no `env:` sets is empty in every run (`open` then lists the names
     *                     whose value is an expression; it is `null` when any name may be set at run time)
     * @return Generator<int, array{event?: string|null, os?: string|null, late?: string|null, matrix?: array<array-key, mixed>|null, env?: array<string, string>, exprs?: array<string, string>, job?: bool, open?: list<string>|null}>
     */
    public static function each(?array $job, array $levels, array $events, ?array $cells, bool $closed = false): Generator
    {
        $env = [];
        CiRegex::copies(array_sum(array_map(count(...), $levels)));
        foreach ($levels as $level) {
            $env += $level;
        }
        CiRegex::copies(count($env));
        $written = self::writtenOut($env);
        $unwritten = array_diff_key($env, $written);
        $open = $closed ? array_map(strtolower(...), array_map(strval(...), array_keys($unwritten))) : null;
        // (round 23: a value that is an expression is kept as it is written, and evaluated in the world when an `if:` reads it: {@see GreenValues})
        $exprs = array_change_key_case(array_filter($unwritten, is_string(...)));
        $runsOn = $job['runs-on'] ?? null;
        CiRegex::bytes(self::labelBytes($runsOn));
        $base = ['job' => $job === null, 'env' => $written, 'os' => self::runner($runsOn), 'open' => $open, 'exprs' => $exprs];
        foreach ($cells ?? [null] as $cell) {
            $late = self::lateRunner($runsOn, $cell);
            foreach ($events as $event) {
                yield $base + ['matrix' => $cell, 'event' => $event, 'late' => $late];
            }
        }
    }

    /**
     * `runner.os` of a job whose `runs-on` round 22 did not read (round 23): one `${{ matrix.<key> }}`, looked up in the cell, or a list of labels, when
     * the labels name one system (a hosted runner, or the label `linux`, `windows` or `macos` of a runner of the repository); `null` for any other.
     *
     * @param array<array-key, mixed>|null $cell
     */
    private static function lateRunner(mixed $runsOn, ?array $cell): ?string
    {
        // (round 29: read for each cell of the worlds of each step: the bytes of the labels are charged to the work meter)
        CiRegex::bytes(self::labelBytes($runsOn));
        if (is_string($runsOn) && preg_match('~^\s*\$\{\{\s*matrix\.([\w-]+)\s*\}\}\s*$~', $runsOn, $m) === 1) {
            $runsOn = $cell[$m[1]] ?? null;
            CiRegex::bytes(self::labelBytes($runsOn));
        }
        $systems = [];
        foreach (is_string($runsOn) ? [$runsOn] : CiWalk::list($runsOn) as $label) {
            $systems[self::system($label)] = true;
        }
        unset($systems['']);

        return count($systems) === 1 && !isset($systems["\0"]) ? array_key_first($systems) : null;
    }

    /** The bytes of the labels of a `runs-on`, a string or a list. */
    private static function labelBytes(mixed $runsOn): int
    {
        return array_sum(array_map(static fn(mixed $label): int => is_string($label) ? strlen($label) : 0, is_string($runsOn) ? [$runsOn] : CiWalk::list($runsOn)));
    }

    /** The system a label of `runs-on` names; `''` for a label that names none, and a NUL byte for one that is not read (an expression, no string). */
    private static function system(mixed $label): string
    {
        if (!is_string($label) || str_contains($label, '${{')) {
            return "\0";
        }

        return self::runner($label) ?? ['linux' => 'Linux', 'windows' => 'Windows', 'macos' => 'macOS'][strtolower($label)] ?? '';
    }

    /**
     * The variables of `env:` whose value is written out (a scalar that holds no expression), as the `env` context holds them: strings.
     *
     * @param array<array-key, mixed> $env
     * @return array<string, string>
     */
    private static function writtenOut(array $env): array
    {
        $values = [];
        foreach ($env as $name => $value) {
            // (round 29: the bytes of a string of the file read for each item of a list, CiRegex::bytes())
            CiRegex::bytesOf($value);
            if (is_scalar($value) && !str_contains((string) $value, '${{')) {
                $values[(string) $name] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
            }
        }

        return $values;
    }

    /** `runner.os` of a job on a hosted runner that `runs-on` names; `null` for any other label. */
    private static function runner(mixed $runsOn): ?string
    {
        $label = strtolower(is_string($runsOn) ? $runsOn : '');

        return match (true) {
            str_starts_with($label, 'ubuntu') => 'Linux',
            str_starts_with($label, 'macos') => 'macOS',
            str_starts_with($label, 'windows') => 'Windows',
            default => null,
        };
    }

    /**
     * The cells of the matrix of a job, as GitHub builds them: the product of the lists, without the combinations an `exclude` entry matches, and each `include`
     * entry added to the cells it agrees with on the keys of the lists, or as a cell of its own. `null` when the matrix is not written out (an expression
     * anywhere in it, a key that is no list) or has more cells than are read; one empty cell when the job has no matrix.
     *
     * @param array<array-key, mixed> $job
     * @return list<array<array-key, mixed>>|null
     */
    public static function cells(array $job, CiBudget $budget): ?array
    {
        $matrix = CiWalk::map($job['strategy'] ?? null)['matrix'] ?? [];
        // (round 29: the strings of the encoding, each once, not the encoding: an alias of a long value in every job was encoded again for each)
        if (!is_array($matrix) || CiWalk::mentions(CiWalk::texts($matrix, $budget), '${{')) {
            return null;
        }
        $lists = array_diff_key($matrix, ['include' => 1, 'exclude' => 1]);
        // (round 27: the keys a cell holds are counted before a cell is built: each list, and each new key of an `include` entry, made every cell wider,
        // and the copies were quadratic: 3,000 lists of one value took 2.6 s, 32 cells and 3,000 entries of a key each 9 s)
        if (self::keys($lists, CiWalk::list($matrix['include'] ?? null)) > self::MAX_KEYS) {
            throw new CiLimitError('the file describes a matrix of more than ' . self::MAX_KEYS . ' keys');
        }
        $cells = self::product($lists, $budget);

        return $cells === null ? null : self::adjusted($cells, CiWalk::list($matrix['exclude'] ?? null), CiWalk::list($matrix['include'] ?? null), $lists, $budget);
    }

    /**
     * The number of keys of the lists and of the `include` entries, counted up to one past {@see self::MAX_KEYS}.
     *
     * @param array<array-key, mixed> $lists
     * @param list<mixed> $include
     */
    private static function keys(array $lists, array $include): int
    {
        $keys = $lists;
        foreach ($include as $entry) {
            if (count($keys) > self::MAX_KEYS) {
                break;
            }
            $keys += is_array($entry) ? $entry : [];
        }

        return count($keys);
    }

    /**
     * The cells of the lists without the ones an `exclude` entry agrees with, and with the `include` entries.
     *
     * @param list<array<array-key, mixed>> $cells
     * @param list<mixed> $exclude
     * @param list<mixed> $include
     * @param array<array-key, mixed> $lists
     * @return list<array<array-key, mixed>>|null
     */
    private static function adjusted(array $cells, array $exclude, array $include, array $lists, CiBudget $budget): ?array
    {
        // (round 28: each entry is read against each cell, and charged to the work meter before)
        foreach ($exclude as $entry) {
            CiRegex::work(count($cells));
            $named = is_array($entry) ? array_intersect_key($entry, $lists) : null;
            $cells = $named === null ? $cells : array_values(array_filter($cells, static fn(array $cell): bool => !self::agrees($cell, $named)));
        }
        foreach ($include as $entry) {
            if (!is_array($entry) || count($cells) >= self::MAX_CELLS) {
                return null;
            }
            $budget->node();
            CiRegex::work(count($cells));
            $cells = self::included($cells, $entry, $lists);
        }

        return $lists === [] && count($cells) > 1 ? array_slice($cells, 1) : $cells;
    }

    /**
     * The product of the lists of a matrix.
     *
     * @param array<array-key, mixed> $lists
     * @return list<array<array-key, mixed>>|null
     */
    private static function product(array $lists, CiBudget $budget): ?array
    {
        $cells = [[]];
        foreach ($lists as $key => $values) {
            if (!is_array($values) || !array_is_list($values) || count($cells) * count($values) > self::MAX_CELLS) {
                return null;
            }
            $next = [];
            foreach ($cells as $cell) {
                foreach ($values as $value) {
                    $budget->node();
                    $next[] = $cell + [$key => $value];
                }
            }
            $cells = $next;
        }

        return $cells;
    }

    /**
     * Whether an entry of `include` or `exclude` agrees with a cell on the keys of the lists that it names (`$named`: the entry on those keys).
     *
     * @param array<array-key, mixed> $cell
     * @param array<array-key, mixed> $named
     */
    private static function agrees(array $cell, array $named): bool
    {
        return $named == array_intersect_key($cell, $named);
    }

    /**
     * The cells with an `include` entry: added to every cell of the lists it agrees with (the values of the lists stay), or a cell of its own.
     *
     * @param list<array<array-key, mixed>> $cells
     * @param array<array-key, mixed> $entry
     * @param array<array-key, mixed> $lists
     * @return list<array<array-key, mixed>>
     */
    private static function included(array $cells, array $entry, array $lists): array
    {
        $matched = false;
        $named = array_intersect_key($entry, $lists);
        foreach ($lists === [] ? [] : $cells as $i => $cell) {
            if (!isset($cell[self::OWN]) && self::agrees($cell, $named)) {
                $cells[$i] = array_intersect_key($cell, $lists) + $entry + $cell;
                $matched = true;
            }
        }
        $matched || $cells[] = $entry + [self::OWN => true];

        return $cells;
    }

    /**
     * A workflow with `workflow_call` among its triggers and no automatic trigger of its own (`workflow_dispatch` is manual):
     * it runs only when a workflow that runs calls it ({@see ReusableWorkflows}). Round 25 (from the fuzz): a `schedule` without a `cron` entry is no
     * trigger of its own ({@see self::events()}), and neither are triggers whose filters keep them from starting the workflow
     * ({@see self::silenced()}): `on: {workflow_call:, push: {branches-ignore: ['**']}}` runs only when called.
     *
     * @param array<array-key, mixed> $data
     */
    public static function runsOnlyWhenCalled(array $data): bool
    {
        $on = $data['on'] ?? $data[1] ?? null;
        if (!in_array('workflow_call', self::triggers($on) ?? [], true)) {
            return false;
        }
        $silenced = is_array($on) && !array_is_list($on) && self::silenced(array_diff_key($on, ['workflow_call' => true])) !== null;

        return $silenced || self::events($on) === [null];
    }

    /**
     * Why a workflow cannot run by itself: `on: []` (a disabled workflow) or only `workflow_dispatch` (a manual
     * run, whatever the YAML form: string, list or map); `null` for any automatic trigger (a schedule is one). The
     * `on` key may parse as the string `on` or as a boolean key (PHP: `1`). Nothing but strings is compared, so a
     * tagged or nested value is simply "not workflow_dispatch".
     *
     * @param array<array-key, mixed> $data
     */
    public static function triggerReason(array $data): ?string
    {
        $on = $data['on'] ?? $data[1] ?? null;
        $triggers = self::triggers($on);
        if ($triggers === null || $on === []) {
            return $on === [] ? 'on: [] disables the workflow' : null;
        }
        // (round 25, from the fuzz: a `schedule` without a `cron` entry starts nothing)
        $cron = array_filter(CiWalk::list(CiWalk::map($on)['schedule'] ?? null), static fn(mixed $entry): bool => is_string(CiWalk::map($entry)['cron'] ?? null));
        foreach ($triggers as $trigger) {
            if (self::automatic($trigger, $cron !== [])) {
                return self::silenced($on);
            }
        }

        return in_array('schedule', $triggers, true) ? self::NO_CRON : self::MANUAL;
    }

    /**
     * The triggers `on:` names: a string, the items of a list, the keys of a map; `null` for anything else.
     *
     * @return array<array-key, mixed>|null
     */
    private static function triggers(mixed $on): ?array
    {
        return is_string($on) ? [$on] : (is_array($on) ? (array_is_list($on) ? $on : array_keys($on)) : null);
    }

    /** Whether a trigger starts the workflow by itself: anything but `workflow_dispatch`, and `schedule` only with a cron entry. */
    private static function automatic(mixed $trigger, bool $cron): bool
    {
        return $trigger !== 'workflow_dispatch' && ($trigger !== 'schedule' || $cron);
    }
}
