<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * Helpers the CI walkers share (no upstream file). A walker reads the parsed
 * YAML of one provider and returns the command strings, `uses:` values,
 * externals and followed files it finds; it never evaluates anything: a
 * literal `true`/`false` is the only value ever interpreted, and expressions
 * (`${{ }}`, `<< parameters.x >>`) stay text.
 *
 * A walker returns what its {@see CiCollector} collected.
 */
final class CiWalk
{
    /** The deepest nesting `json_encode()` writes by default. */
    private const JSON_DEPTH = 512;

    /**
     * The strings of a tree that `json_encode($tree)` writes (the keys of a map and the strings), each once, in the order it writes them first (round
     * 29): what a search of the encoding finds, without the encoding, which wrote every alias of a scalar out in full (3,000 aliases of 100 KB under
     * `jobs:` were a fatal at 128M). A string an alias repeats is the same string, whose hash PHP keeps, so a pass is the nodes of the tree, each charged
     * to the budget of the file, or (`$budget` null, a pass for each job) to the work meter as a copy (an alias of a map of aliases is a tree the YAML
     * cost model does not price: eight levels of ten keys are 10^8 nodes), and
     * the bytes of its distinct strings, charged to the work meter before each is read ({@see CiRegex::bytes()}). `null` when
     * the encoding fails: a string or a key that is not UTF-8, a float that is not finite, a list or a map nested deeper than 512. With `$partial`
     * (`JSON_PARTIAL_OUTPUT_ON_ERROR`) such a string is left out and nothing fails. A tagged value is written as `{}`.
     *
     * @return list<string>|null
     */
    public static function texts(mixed $tree, ?CiBudget $budget, bool $partial = false): ?array
    {
        $found = [];

        return self::textsOf($tree, $budget, $partial, 1, $found) ? array_map(strval(...), array_keys(array_filter($found))) : null;
    }

    /** @param array<array-key, bool> $found whether each string found is UTF-8 */
    private static function textsOf(mixed $node, ?CiBudget $budget, bool $partial, int $depth, array &$found): bool
    {
        $budget === null ? CiRegex::copies(1) : $budget->node();
        if (is_string($node)) {
            return self::textOf($node, $partial, $found);
        }
        if (is_array($node) || is_object($node)) {
            return ($partial || $depth <= self::JSON_DEPTH) && self::membersOf(is_array($node) ? $node : [], is_object($node), $budget, $partial, $depth, $found);
        }

        return $partial || !is_float($node) || is_finite($node);
    }

    /**
     * The members of a list or a map (a tagged value has none: `{}`), keys of a map first ({@see self::texts()}).
     *
     * @param array<array-key, mixed> $node
     * @param array<array-key, bool> $found
     */
    private static function membersOf(array $node, bool $object, ?CiBudget $budget, bool $partial, int $depth, array &$found): bool
    {
        $list = $object || array_is_list($node);
        foreach ($node as $key => $value) {
            if (!($list || self::textOf((string) $key, $partial, $found)) || !self::textsOf($value, $budget, $partial, $depth + 1, $found)) {
                return false;
            }
        }

        return true;
    }

    /** @param array<array-key, bool> $found */
    private static function textOf(string $text, bool $partial, array &$found): bool
    {
        if (!isset($found[$text])) {
            CiRegex::bytes(strlen($text));
            $found[$text] = mb_check_encoding($text, 'UTF-8');
        }

        return $partial || $found[$text];
    }

    /**
     * Whether a string of a list holds `$needle` (each string once: {@see self::texts()}).
     *
     * @param list<string>|null $texts
     */
    public static function mentions(?array $texts, string $needle): bool
    {
        foreach ($texts ?? [] as $text) {
            if (str_contains($text, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The value as a mapping (an associative array); anything else is empty.
     *
     * @return array<array-key, mixed>
     */
    public static function map(mixed $value): array
    {
        return is_array($value) && !array_is_list($value) ? $value : [];
    }

    /**
     * The value as a list; anything else is empty.
     *
     * @return list<mixed>
     */
    public static function list(mixed $value): array
    {
        return is_array($value) && array_is_list($value) ? $value : [];
    }

    /**
     * The nodes reached from `$seeds` through `$dependents` (node => the nodes that depend on it), the seeds included: breadth-first
     * with a seen set, so a cycle ends it, and every edge followed is charged to the budget.
     *
     * @param list<string> $seeds
     * @param array<string, list<string>> $dependents
     * @return array<string, true>
     */
    public static function reach(array $seeds, array $dependents, CiBudget $budget): array
    {
        $reached = array_fill_keys($seeds, true);
        $queue = $seeds;
        for ($i = 0; $i < count($queue); $i++) {
            foreach ($dependents[$queue[$i]] ?? [] as $dependent) {
                $budget->node();
                if (!isset($reached[$dependent])) {
                    $reached[$dependent] = true;
                    $queue[] = $dependent;
                }
            }
        }

        return $reached;
    }

    /** A literal boolean `true`, the string `true` or the expression `${{ true }}`. */
    public static function isTrue(mixed $value): bool
    {
        return $value === true || (is_string($value) && preg_match('~^\s*(?:\$\{\{\s*)?true(?:\s*\}\})?\s*$~i', $value) === 1);
    }

    /** A literal boolean `false`, the string `false` or the expression `${{ false }}`. */
    public static function isFalse(mixed $value): bool
    {
        return $value === false || (is_string($value) && preg_match('~^\s*(?:\$\{\{\s*)?false(?:\s*\}\})?\s*$~i', $value) === 1);
    }

    /** A GitHub `if:` that runs a step or job only after a failure or a cancellation (`failure()`, `cancelled()`): it does not gate a green run. */
    public static function runsOnFailure(mixed $value): bool
    {
        // `!cancelled()` and `!failure()` run on a green build: they are the usual "run unless" conditions, and gate
        CiRegex::bytesOf($value);
        $positive = is_string($value) ? preg_replace('~!\s*(?:failure|cancelled)\s*\(\s*\)~', '', $value) : null;

        return $positive !== null && preg_match('~\b(?:failure|cancelled)\s*\(\s*\)~', $positive) === 1;
    }

    /**
     * A command value: a string, or a (nested) list of strings. Maps, numbers and booleans are not commands.
     *
     * @return list<string>
     */
    public static function strings(mixed $value, CiBudget $budget): array
    {
        if (is_string($value)) {
            $budget->command();
            $budget->bytes(strlen($value));

            return [$value];
        }
        $found = [];
        foreach (self::list($value) as $item) {
            $budget->node();
            array_push($found, ...self::strings($item, $budget));
        }

        return $found;
    }

    /**
     * The scalar values at the leaves of a value, as the text GitHub puts in an expression (`true`, `8.4`, `1`): the strings, the numbers and the booleans. A leaf
     * that is a map, or anything else, is a newline: no scalar, and a character that no word may have.
     *
     * @return list<string>
     */
    public static function scalars(mixed $value, CiBudget $budget): array
    {
        $budget->node();
        $found = [];
        foreach (is_array($value) && array_is_list($value) ? $value : [$value] as $item) {
            $text = match (true) {
                is_bool($item) => $item ? 'true' : 'false',
                is_scalar($item) => (string) $item,
                $item === null => '',
                default => "\n",
            };
            $budget->bytes(strlen($text));
            $found[] = $text;
        }

        return $found;
    }
}
