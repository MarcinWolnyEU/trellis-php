<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

use Closure;

/**
 * What the conditions of a GitLab or a Travis file can be, over **the worlds the environment can make** (no upstream file; round 23, by worlds since round
 * 24). Round 23 read a condition atom by atom, each as "it can be true" and "it can be false", and combined the pairs: `type = push AND type = cron` and
 * `$A != null` beside `$A == null` could each be true, so the whole could, and a variable every pipeline sets (`$CI`) could be anything. A condition is
 * now evaluated the way the CI evaluates it, once in every world:
 *
 * - a variable the file sets where the condition is read, and a constant every pipeline of the CI has ({@see self::GITLAB_CONSTANTS}), has that value;
 * - a variable with a documented set of values has one of them ({@see self::DOMAINS}: `$CI_PIPELINE_SOURCE`, the `type`, `os` and `fork` of a Travis build);
 * - every other variable (a project or trigger variable, the branch, the tag) takes each text it is compared with in any of the conditions, a text
 *   written out of each pattern it is matched with ({@see CiPatterns::samples()}), the empty text, no value at all, and one text that stands nowhere.
 *
 * {@see self::some()} asks one question of several conditions together (the rules of a job with the rules of `workflow:`; the `if:` of a Travis build, of
 * its stage and of its job): is there a world in which the caller's decision holds. A condition that is not one of the forms that are read
 * ({@see CiConditionParser}), a variable whose value the file sets in a way that is not written out ({@see self::OPAQUE}), and more worlds than
 * {@see self::MAX_WORLDS} give `null`: nothing is known, and what depends on it is not credited.
 *
 * @phpstan-import-type Node from CiConditionParser
 */
final class CiConditions
{
    public const CAN_BE_TRUE = 1;
    public const CAN_BE_FALSE = 2;
    public const EITHER = 3;
    /** The condition is not evaluated: it is not known to be true in any world, nor false in any. */
    public const UNREAD = 0;
    /** The value of a variable the file sets to something that is not written out (a `!reference`, a list): a condition that reads it is not evaluated. */
    public const OPAQUE = "\0opaque";
    /**
     * What every GitLab pipeline has when its rules are evaluated (docs, predefined variables: `CI` and `GITLAB_CI` are "`true` when available", and
     * available before the pipeline is made). `CI_SERVER` is `yes` in a job and, by the same table, not available before the pipeline: whether a rule
     * reads it as `yes` or as nothing is not settled, so a condition that reads it is not evaluated.
     */
    public const GITLAB_CONSTANTS = ['CI' => 'true', 'GITLAB_CI' => 'true', 'CI_SERVER' => self::OPAQUE] + self::JOB_ONLY;
    /**
     * Round 24: variables of a job, not of the pipeline ("Defined for: Job" in the docs): whether a rule sees them, and with which value (the name of a
     * job with `parallel:` holds its instance), is not settled, so a condition that reads one is not evaluated.
     */
    private const JOB_ONLY = ['CI_JOB_NAME' => self::OPAQUE, 'CI_JOB_NAME_SLUG' => self::OPAQUE, 'CI_JOB_STAGE' => self::OPAQUE, 'CI_JOB_ID' => self::OPAQUE,
        'CI_JOB_STATUS' => self::OPAQUE, 'CI_NODE_INDEX' => self::OPAQUE, 'CI_NODE_TOTAL' => self::OPAQUE];
    /** The predefined variables of GitLab that hold a name: set to one, or not set at all, never empty (round 24). */
    private const NAMES = ['CI_COMMIT_BRANCH' => 1, 'CI_COMMIT_TAG' => 1, 'CI_COMMIT_REF_NAME' => 1, 'CI_DEFAULT_BRANCH' => 1, 'CI_PIPELINE_SOURCE' => 1,
        'CI_MERGE_REQUEST_SOURCE_BRANCH_NAME' => 1, 'CI_MERGE_REQUEST_TARGET_BRANCH_NAME' => 1, 'CI_MERGE_REQUEST_IID' => 1, 'CI_PROJECT_NAME' => 1, 'CI_PROJECT_PATH' => 1];
    /** The most worlds one question is asked in. */
    public const MAX_WORLDS = 4096;
    /** The keywords of a Semaphore condition that are read ({@see SemaphoreWhen}), as variables: at most one of them is set in a run. */
    public const SEMAPHORE_KEYWORDS = ['semaphore.branch', 'semaphore.tag'];
    /** The variables with a documented set of values. */
    private const DOMAINS = [
        'CI_PIPELINE_SOURCE' => ['push', 'merge_request_event', 'schedule', 'web', 'api', 'trigger', 'pipeline', 'parent_pipeline', 'external', 'external_pull_request_event', 'chat', 'webide', 'ondemand_dast_scan', 'ondemand_dast_validation', 'security_orchestration_policy'],
        '@type' => ['push', 'pull_request', 'api', 'cron'],
        '@os' => ['linux', 'osx', 'windows', 'freebsd'],
        '@fork' => ['true', 'false'],
    ];
    /** A text no condition names. */
    private const FRESH = "\x7f~";
    /** The key of "no value at all" among the values a variable takes. */
    private const UNSET = "\0unset";

    /** @var array<string, array<string|int, true>> the texts each variable is compared with, by variable */
    private array $texts = [];
    /** @var list<array{0: string, 1: string}> the pairs of variables that are compared with each other */
    private array $links = [];
    private bool $opaque = false;
    /** Whether a pattern of the world being evaluated was not run to its end ({@see CiRegex}): what the world decides is not known. */
    private static bool $unsure = false;

    /** @param array<string, string|null> $fixed */
    private function __construct(private array $fixed) {}

    /**
     * What the `if:` of a GitLab rule can be on its own.
     *
     * @param array<string, string|null> $fixed the variables that have a value where the condition is read
     */
    public static function gitlab(mixed $expression, array $fixed): int
    {
        return self::bits(false, $expression, $fixed + self::GITLAB_CONSTANTS);
    }

    /**
     * What a Travis condition can be on its own.
     *
     * @param array<string, string|null> $fixed
     */
    public static function travis(mixed $condition, array $fixed): int
    {
        return self::bits(true, $condition, $fixed);
    }

    /** @param array<string, string|null> $fixed */
    private static function bits(bool $travis, mixed $condition, array $fixed): int
    {
        $true = self::some($travis, [[$condition, $fixed]], static fn(Closure $holds): bool => $holds(0));
        $false = self::some($travis, [[$condition, $fixed]], static fn(Closure $holds): bool => !$holds(0));

        return $true === null || $false === null || $condition === null ? self::UNREAD : ($true ? self::CAN_BE_TRUE : 0) | ($false ? self::CAN_BE_FALSE : 0);
    }

    /**
     * Whether the decision holds in some world, or `null` when a condition is not evaluated.
     *
     * @param list<array{0: mixed, 1: array<string, string|null>}> $conditions each condition (`null`: none, which holds) with the variables that have a value where it is read
     * @param Closure(Closure(int, array<string, string|null>=): bool): bool $decide the decision in one world, given what says whether the condition at an index
     *        holds there (with variables that have a value on top of the others, when the decision itself sets some)
     */
    public static function some(bool $travis, array $conditions, Closure $decide): ?bool
    {
        return CiRegex::within(null, static fn(): ?bool => self::someIn($travis, $conditions, $decide));
    }

    /**
     * @param list<array{0: mixed, 1: array<string, string|null>}> $conditions
     * @param Closure(Closure(int, array<string, string|null>=): bool): bool $decide
     */
    private static function someIn(bool $travis, array $conditions, Closure $decide): ?bool
    {
        $trees = [];
        $domains = [];
        $sizes = [];
        foreach ($conditions as [$condition, $fixed]) {
            $tree = self::tree($condition, $travis);
            // (round 28: a question is asked of each job, and a condition is read for each; parsing one is bounded by its length, `CiConditionParser`)
            $nodes = $tree === null ? 0 : self::size($tree);
            CiRegex::work(1 + $nodes);
            $sizes[] = $nodes;
            $names = $tree === null ? null : (new self($fixed))->domains($tree);
            if ($names === null) {
                return null;
            }
            $trees[] = $tree;
            // (round 28: joined in place; a copy of the texts a variable had so far, for each condition, was quadratic in the conditions)
            foreach ($names as $name => $values) {
                $domains += [$name => []];
                $domains[$name] += $values;
            }
        }
        $worlds = self::worlds($domains);

        return $worlds === null ? null : self::holdsInSome($worlds, $trees, $conditions, $travis, $decide, $sizes);
    }

    /**
     * The tree of a condition, parsed once for the inspection (round 28: `CiRegex::remembered()`; a rule of GitLab's `workflow:` was parsed again for each
     * job). A condition of another syntax comes as the tree it was made into ({@see CircleciLogic}).
     *
     * @return Node|null
     */
    private static function tree(mixed $condition, bool $travis): ?array
    {
        if (is_array($condition)) {
            return $condition['tree'] ?? null;
        }

        // (round 29: a text the parser does not read, over its length, is not made the key of a memo for each question: it was copied for each job)
        return is_string($condition) && strlen($condition) <= CiConditionParser::MAX_BYTES
            ? CiRegex::remembered('c' . (int) $travis . "\0" . $condition, static fn(): ?array => CiConditionParser::parse($condition, $travis))
            : CiConditionParser::parse($condition, $travis);
    }

    /**
     * The number of nodes of a tree, and of the items of a membership (each is read in each world).
     *
     * @param array<int, mixed> $node
     */
    private static function size(array $node): int
    {
        $size = 1 + ($node[0] === 'in' && is_array($node[3] ?? null) ? count($node[3]) : 0);
        foreach (in_array($node[0], ['or', 'and', 'not'], true) ? array_slice($node, 1) : [] as $child) {
            $size += is_array($child) ? self::size($child) : 0;
        }

        return $size;
    }

    /**
     * @param list<array<string, string|null>> $worlds
     * @param list<Node|null> $trees
     * @param list<array{0: mixed, 1: array<string, string|null>}> $conditions
     * @param Closure(Closure(int, array<string, string|null>=): bool): bool $decide
     * @param list<int> $sizes the nodes of each tree
     */
    private static function holdsInSome(array $worlds, array $trees, array $conditions, bool $travis, Closure $decide, array $sizes): ?bool
    {
        // (round 25: a world in which a pattern was not run to its end decides nothing; the answer is `null` when no other world decides)
        $outer = self::$unsure;
        $unknown = false;
        // (whether a world names a variable whose values exclude each other's: else every world is possible, and none is asked)
        // (round 28: every world is charged to the work meter before it is read, a unit for it and one for each node of a tree it is asked; and so is
        // each variable a condition is read with, when it is copied: `CiRegex::copies()`)
        $first = $conditions[0][1] ?? [];
        CiRegex::copies(count($first));
        $names = array_keys(($worlds[0] ?? []) + $first);
        $restricted = preg_grep('~^(?:CI_COMMIT_|CI_MERGE_REQUEST_|CI_PIPELINE_SOURCE$|CI_DEFAULT_BRANCH$|CI_PROJECT_|pipeline\.git\.|semaphore\.)~', $names) !== [];
        try {
            foreach ($worlds as $world) {
                CiRegex::work(1);
                CiRegex::copies((int) $restricted * count($first));
                if ($restricted && !self::possible($world + $first)) {
                    continue;
                }
                self::$unsure = false;
                $decided = $decide(self::asker($trees, $sizes, $conditions, $world, $travis));
                if (self::$unsure) {
                    $unknown = true;
                } elseif ($decided) {
                    return true;
                }
            }
        } finally {
            self::$unsure = $outer;
        }

        return $unknown ? null : false;
    }

    /**
     * What says, in one world, whether the condition at an index holds (with variables that have a value on top of the others): each question charged to
     * the work meter before it is read, a unit and one for each node of its tree, and each copy of the variables it is read with (round 28).
     *
     * @param list<Node|null> $trees
     * @param list<int> $sizes
     * @param list<array{0: mixed, 1: array<string, string|null>}> $conditions
     * @param array<string, string|null> $world
     * @return Closure(int, array<string, string|null>=): bool
     */
    private static function asker(array $trees, array $sizes, array $conditions, array $world, bool $travis): Closure
    {
        // (the values the condition asked last is read with in this world, kept while the same condition is asked again: a file's variables can be many,
        // and one copy of them for every condition of a file of many conditions does not fit in memory)
        $last = null;
        $values = [];

        return static function (int $i, array $over = []) use ($trees, $sizes, $conditions, $world, $travis, &$last, &$values): bool {
            if ($last !== $i) {
                CiRegex::copies(count($conditions[$i][1]));
                [$last, $values] = [$i, $conditions[$i][1] + $world];
            }
            CiRegex::work(1 + ($sizes[$i] ?? 0));
            CiRegex::copies($over === [] ? 0 : count($values));

            return self::holds($trees[$i] ?? ['const', false], $over === [] ? $values : $over + $values, $travis);
        };
    }

    /**
     * Whether the values a world gives the predefined variables of a pipeline can be had together (round 24): GitLab's `CI_COMMIT_BRANCH` is "Not
     * available in merge request pipelines or tag pipelines", `CI_COMMIT_TAG` is "Available only in pipelines for tags", and a `CI_MERGE_REQUEST_…`
     * variable is set in merge request pipelines only; a CircleCI pipeline is for a branch or for a tag (`pipeline.git.branch`, `pipeline.git.tag`:
     * one of the two, when both are known). A variable the world does not hold is not asked about.
     *
     * @param array<string, string|null> $world
     */
    private static function possible(array $world): bool
    {
        return self::gitlabPossible($world) && self::circlePossible($world) && self::semaphorePossible($world);
    }

    /**
     * A Semaphore run is for a branch, a tag or a pull request, and the keywords of the two others are the empty text (round 25, `waiting_state.ex`:
     * `"branch" => "", "tag" => "", "pull_request" => ""`, then the one of the run is filled): at most one is set ({@see SemaphoreWhen} does not read
     * `pull_request`, so a world may have neither a branch nor a tag: a run for a pull request).
     *
     * @param array<string, string|null> $world
     */
    private static function semaphorePossible(array $world): bool
    {
        return count(array_filter(array_intersect_key($world, array_flip(self::SEMAPHORE_KEYWORDS)), self::set(...))) <= 1;
    }

    /** @param array<string, string|null> $world */
    private static function gitlabPossible(array $world): bool
    {
        // (a name GitLab gives is never empty: it is a name, or the variable is not set)
        if (array_intersect_key(array_filter($world, static fn(?string $value): bool => $value === ''), self::NAMES) !== []) {
            return false;
        }
        $request = array_filter(array_intersect_key($world, array_flip(preg_grep('~^CI_MERGE_REQUEST_~', array_keys($world)) ?: [])), self::set(...)) !== [];
        $source = $world['CI_PIPELINE_SOURCE'] ?? 'merge_request_event';
        $kinds = (int) self::set($world['CI_COMMIT_TAG'] ?? null) + (int) self::set($world['CI_COMMIT_BRANCH'] ?? null) + (int) ($request || $source === 'merge_request_event' && isset($world['CI_PIPELINE_SOURCE']));

        return $kinds < 2 && !($request && $source !== 'merge_request_event');
    }

    /**
     * A CircleCI pipeline is for a branch or for a tag: one of the two names, when both are known (a name is a text, never a boolean or a number of a
     * statement).
     *
     * @param array<string, string|null> $world
     */
    private static function circlePossible(array $world): bool
    {
        // (`pipeline.git.branch` and `pipeline.git.tag` are texts, empty for the kind of pipeline they do not name)
        foreach (array_intersect_key($world, ['pipeline.git.branch' => 1, 'pipeline.git.tag' => 1]) as $value) {
            if (!str_starts_with((string) $value, 's:')) {
                return false;
            }
        }
        if (!array_key_exists('pipeline.git.branch', $world) || !array_key_exists('pipeline.git.tag', $world)) {
            return true;
        }

        return self::set($world['pipeline.git.branch']) !== self::set($world['pipeline.git.tag']);
    }

    /** Whether a value of a world is set and not empty (`s:` is the empty text of a CircleCI statement). */
    private static function set(?string $value): bool
    {
        return $value !== null && $value !== '' && $value !== 's:';
    }

    /**
     * Every assignment of the variables the environment decides, or `null` when there are more than are read.
     *
     * @param array<string, array<string|int, true>> $domains the values each such variable takes ({@see self::domains()})
     * @return list<array<string, string|null>>|null
     */
    private static function worlds(array $domains): ?array
    {
        $worlds = [[]];
        foreach ($domains as $name => $values) {
            // (round 27: the product is counted before it is built; a file of 3,000 rules over two variables built millions of worlds first)
            if (count($worlds) * count($values) > self::MAX_WORLDS) {
                return null;
            }
            CiRegex::copies(count($worlds) * count($values));
            $next = [];
            foreach (array_keys($values) as $value) {
                foreach ($worlds as $world) {
                    $next[] = $world + [(string) $name => $value === self::UNSET ? null : (string) $value];
                }
            }
            $worlds = $next;
        }

        return $worlds;
    }

    /**
     * The variables of a tree that have no value where it is read, each with the values it takes in the worlds; `null` when the tree reads a variable
     * whose value is not written out.
     *
     * @param Node $tree
     * @return array<string, array<string|int, true>>|null (the value {@see self::UNSET} stands for "not set")
     */
    private function domains(array $tree): ?array
    {
        $this->collect($tree);
        if ($this->opaque) {
            return null;
        }
        // (two variables that are compared with each other take each other's values)
        foreach ([...$this->links, ...array_reverse($this->links)] as [$a, $b]) {
            $this->texts[$a] = $this->texts[$b] = ($this->texts[$a] ?? []) + ($this->texts[$b] ?? []);
        }
        $domains = [];
        foreach ($this->texts as $name => $texts) {
            // (a value of the pipeline of CircleCI, `<< pipeline.… >>`, is a text: empty, or one no condition names; so is a keyword of Semaphore)
            $others = match (true) {
                str_starts_with((string) $name, 'pipeline.') => ['s:' => true, 's:' . self::FRESH => true],
                str_starts_with((string) $name, 'semaphore.') => ['' => true, self::FRESH => true],
                default => ['' => true, self::UNSET => true, self::FRESH => true],
            };
            $domains[$name] = isset(self::DOMAINS[$name]) ? self::listed(self::DOMAINS[$name], $texts) : $texts + $others;
        }

        return $domains;
    }

    /**
     * The values a variable with a documented set takes: the ones it is compared with, and one of the others.
     *
     * @param list<string> $all
     * @param array<string|int, true> $compared
     * @return array<string|int, true>
     */
    private static function listed(array $all, array $compared): array
    {
        $named = array_intersect($all, array_map(strval(...), array_keys($compared)));
        $other = array_slice(array_values(array_diff($all, $named)), 0, 1);

        return array_fill_keys([...$named, ...$other], true);
    }

    /**
     * Note what a tree compares each of its variables with.
     *
     * @param array<int, mixed> $node
     */
    private function collect(array $node): void
    {
        $kind = $node[0];
        if ($kind === 'or' || $kind === 'and' || $kind === 'not') {
            foreach (array_slice($node, 1) as $child) {
                $this->collect($child);
            }
        } elseif ($kind !== 'const') {
            $operand = $kind === 'truth' ? $node[1] : $node[2];
            $others = self::others($node);
            $this->compared($operand, $others);
            foreach ($others as $other) {
                $this->compared($other, [$operand]);
            }
        }
    }

    /**
     * What a comparison, a membership or a match compares its first operand with (a pattern: with the texts written out of it).
     *
     * @param array<int, mixed> $node
     * @return list<array{0: string, 1: mixed}>
     */
    private static function others(array $node): array
    {
        return match ($node[0]) {
            'eq' => [$node[3]],
            'in' => $node[3],
            'match' => array_map(static fn(string $sample): array => ['lit', $sample], $node[4]),
            default => [],
        };
    }

    /**
     * A variable without a value here takes the texts it is compared with; one that is compared with another such variable is linked to it.
     *
     * @param array{0: string, 1: mixed} $operand
     * @param list<array{0: string, 1: mixed}> $others
     */
    private function compared(array $operand, array $others): void
    {
        $name = $this->free($operand);
        if ($name === null) {
            return;
        }
        $this->texts[$name] ??= [];
        foreach ($others as $other) {
            $linked = $this->free($other);
            if ($linked !== null) {
                $this->links[] = [$name, $linked];
            } elseif (($text = $this->text($other)) !== null) {
                $this->texts[$name][$text] = true;
            }
        }
    }

    /**
     * The name of an operand that is a variable with no value where the condition is read, or `null`.
     *
     * @param array{0: string, 1: mixed} $operand
     */
    private function free(array $operand): ?string
    {
        $name = $operand[0] === 'var' ? (string) $operand[1] : null;
        $this->opaque = $this->opaque || ($name !== null && ($this->fixed[$name] ?? null) === self::OPAQUE);

        return $name === null || array_key_exists($name, $this->fixed) ? null : $name;
    }

    /**
     * The text of an operand that is written out or has a value here; `null` for no value.
     *
     * @param array{0: string, 1: mixed} $operand
     */
    private function text(array $operand): ?string
    {
        $value = $operand[0] === 'var' ? ($this->fixed[(string) $operand[1]] ?? null) : $operand[1];

        return $value === null ? null : (string) $value;
    }

    /**
     * Whether a tree holds with these values.
     *
     * @param array<int, mixed> $node
     * @param array<string, string|null> $values
     */
    private static function holds(array $node, array $values, bool $travis): bool
    {
        return match ($node[0]) {
            'const' => (bool) $node[1],
            'or' => self::holds($node[1], $values, $travis) || self::holds($node[2], $values, $travis),
            'and' => self::holds($node[1], $values, $travis) && self::holds($node[2], $values, $travis),
            'not' => !self::holds($node[1], $values, $travis),
            'truth' => self::truthy(self::value($node[1], $values), $travis),
            'is' => $node[1] !== self::truthy(self::value($node[2], $values), false),
            default => $node[1] !== self::atom($node, self::value($node[2], $values), $values, $travis),
        };
    }

    /**
     * A comparison, a match or a membership, before it is negated.
     *
     * @param array<int, mixed> $node
     * @param array<string, string|null> $values
     */
    private static function atom(array $node, ?string $left, array $values, bool $travis): bool
    {
        if ($node[0] === 'match') {
            return self::matched($node, $left, $travis);
        }
        $others = array_map(static fn(array $operand): ?string => self::value($operand, $values), $node[0] === 'eq' ? [$node[3]] : $node[3]);

        // (GitLab: a variable that is not set equals `null`; Travis: a value that is not there equals nothing)
        return ($left !== null || !$travis) && in_array($left, $others, true);
    }

    /**
     * Whether a pattern matches a value (round 25). Travis: a value that is not there matches nothing. Semaphore (a node that says so): an empty value
     * matches nothing (`when` reducer: `value != "" and Regex.match?`). GitLab matches a variable that is not set as the empty text (`text.to_s`); round
     * 24 matched it as nothing, so a pattern that matches the empty text leaves such a world undecided (credit is not raised over round 24). A run that
     * PCRE does not finish leaves the world undecided ({@see self::$unsure}).
     *
     * @param array<int, mixed> $node
     */
    private static function matched(array $node, ?string $left, bool $travis): bool
    {
        if (($left === null && $travis) || ($left === '' && ($node[5] ?? false))) {
            return false;
        }
        $found = CiRegex::matches((string) $node[3], $left ?? '');
        if ($found === null || ($found && $left === null)) {
            self::$unsure = true;

            return false;
        }

        return $found;
    }

    /** A value alone: set and not empty (and, for Travis, not the word `false`). */
    private static function truthy(?string $value, bool $travis): bool
    {
        return $value !== null && $value !== '' && !($travis && strtolower($value) === 'false');
    }

    /**
     * The value of an operand in a world.
     *
     * @param array<int, mixed> $operand an operand: its kind (`lit`, `var`) and what it holds
     * @param array<string, string|null> $values
     */
    private static function value(array $operand, array $values): ?string
    {
        $value = ($operand[0] ?? null) === 'var' ? ($values[(string) ($operand[1] ?? '')] ?? null) : ($operand[1] ?? null);

        return $value === null ? null : (string) $value;
    }
}
