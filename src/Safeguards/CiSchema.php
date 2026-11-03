<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

use Symfony\Component\Yaml\Tag\TaggedValue;

/**
 * The shapes a CI accepts for the values of its file (no upstream file; round 25). A CI refuses a whole file whose key is not one of its position, or whose
 * value is not of the type it takes (GitLab's `allowed_keys` and type validators, GitHub's workflow schema, Semaphore's `additionalProperties: false`):
 * no pipeline is made, and no check of the file runs. The tables of {@see CiRefusal} describe each position with a **spec**, and {@see self::check()}
 * says where a value is not what its spec allows. Every node is charged to the budget.
 *
 * A spec is one of:
 * - `any`; `str` (a string), `nestr` (a string that is not empty), `bool`, `int`, `num` (an integer or a float), `scalar` (any of those), `null`, `tag`
 *   (a YAML tag such as `!reference`), `expr` (a string with a GitHub expression `${{ … }}` in it), `@name` (the spec of that name in the table);
 * - `['enum', 'a b c']` (one of the strings), `['int', min, max]`, `['list', spec]` (a list whose items have the spec; `[]` is a list),
 *   `['map', [key => spec, …], 'req' => 'a b', 'other' => spec, 'null' => true]` (a map with only those keys, the required ones present; `other` is the
 *   spec of any other key; with `null`, a key may have no value), `['and-not-str', spec]` (the spec, but no string), `['dict', spec]` (a map of any keys), `['or', spec, …]`, `['strs', depth]` (a string or a list of such, nested at most `depth` levels).
 */
final class CiSchema
{
    /** @param array<string, mixed> $table */
    private function __construct(private readonly array $table, private readonly CiBudget $budget) {}

    /**
     * Where a value is not what its spec allows (a dotted path of keys and indexes below `$at`), or `null` when it is.
     *
     * @param array<string, mixed> $table
     */
    public static function check(mixed $value, mixed $spec, array $table, CiBudget $budget, string $at = ''): ?string
    {
        return (new self($table, $budget))->at($value, $spec, $at, 0);
    }

    private function at(mixed $value, mixed $spec, string $at, int $depth): ?string
    {
        $this->budget->node();
        if ($this->referenced($value)) {
            return null;
        }
        if (is_string($spec)) {
            return str_starts_with($spec, '@') ? $this->named($value, $spec, $at, $depth) : (self::simple($value, $spec) ? null : $at);
        }

        return is_array($spec) ? $this->compound($value, $spec, $at, $depth) : $at;
    }

    /**
     * Whether a value is a `!reference` that a table resolving them (`references`, as GitLab does) lets stand for any value: its target is read
     * elsewhere.
     */
    private function referenced(mixed $value): bool
    {
        return $value instanceof TaggedValue && $value->getTag() === 'reference' && ($this->table['references'] ?? false) === true;
    }

    /** A spec named `@name` in the table; past 32 levels of names, the value is refused. */
    private function named(mixed $value, string $spec, string $at, int $depth): ?string
    {
        return $depth > 32 ? $at : $this->at($value, $this->table[substr($spec, 1)], $at, $depth + 1);
    }

    /** @param array<array-key, mixed> $spec */
    private function compound(mixed $value, array $spec, string $at, int $depth): ?string
    {
        return match ($spec[0]) {
            'list' => $this->items($value, $spec[1], $at, $depth),
            'map', 'dict' => $this->map($value, $spec, $at, $depth),
            'or' => $this->either($value, array_values(array_slice($spec, 1)), $at, $depth),
            'and-not-str' => is_string($value) ? $at : $this->at($value, $spec[1], $at, $depth + 1),
            'strs' => $this->strings($value, (int) $spec[1], $at),
            default => self::allowed($value, $spec) ? null : $at,
        };
    }

    /**
     * Whether a value is one of the words of an `enum`, or an integer in the range of an `int`.
     *
     * @param array<array-key, mixed> $spec
     */
    private static function allowed(mixed $value, array $spec): bool
    {
        return match ($spec[0]) {
            'enum' => is_string($value) && in_array($value, explode(' ', $spec[1]), true),
            'int' => self::between($value, $spec[1], $spec[2]),
            default => false,
        };
    }

    private static function between(mixed $value, int $least, int $most): bool
    {
        return is_int($value) && $value >= $least && $value <= $most;
    }

    /** A spec that is one word. */
    private static function simple(mixed $value, string $spec): bool
    {
        $is = ['str' => is_string(...), 'bool' => is_bool(...), 'int' => is_int(...), 'scalar' => is_scalar(...), 'null' => is_null(...)][$spec] ?? null;

        return $is !== null ? $is($value) : self::special($value, $spec);
    }

    /** A spec that is one word and no type of PHP: `any`, `nestr`, `num`, `tag`, `expr`. */
    private static function special(mixed $value, string $spec): bool
    {
        return match ($spec) {
            'any' => true,
            'nestr' => is_string($value) && $value !== '',
            'num' => is_int($value) || is_float($value),
            'tag' => $value instanceof TaggedValue,
            'expr' => is_string($value) && str_contains($value, '${{'),
            default => false,
        };
    }

    private function items(mixed $value, mixed $spec, string $at, int $depth): ?string
    {
        if (!is_array($value) || !array_is_list($value)) {
            return $at;
        }
        foreach ($value as $i => $item) {
            $wrong = $this->at($item, $spec, "{$at}[{$i}]", $depth + 1);
            if ($wrong !== null) {
                return $wrong;
            }
        }

        return null;
    }

    /** @param array<array-key, mixed> $spec */
    private function map(mixed $value, array $spec, string $at, int $depth): ?string
    {
        // (an empty map is written `{}`, which is also the empty list)
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            return $at;
        }
        $missing = array_diff(array_filter(explode(' ', (string) ($spec['req'] ?? ''))), array_map(strval(...), array_keys($value)));
        if ($missing !== []) {
            return self::path($at, reset($missing));
        }
        foreach ($value as $key => $inner) {
            $wrong = $this->entry($key, $inner, $spec, $at, $depth);
            if ($wrong !== null) {
                return $wrong;
            }
        }

        return null;
    }

    /**
     * Where one key of a map and its value are not what the spec of the map allows.
     *
     * @param array<array-key, mixed> $spec
     */
    private function entry(int|string $key, mixed $inner, array $spec, string $at, int $depth): ?string
    {
        $innerSpec = $spec[0] === 'dict' ? $spec[1] : ($spec[1][(string) $key] ?? $spec['other'] ?? null);
        if ($innerSpec === null) {
            return self::path($at, $key);
        }

        // (a key given no value at all is, for most positions, as if it were not there: `'null' => true`)
        return $inner === null && ($spec['null'] ?? false) ? null : $this->at($inner, $innerSpec, self::path($at, $key), $depth + 1);
    }

    /** @param list<mixed> $specs */
    private function either(mixed $value, array $specs, string $at, int $depth): ?string
    {
        $first = null;
        foreach ($specs as $spec) {
            $wrong = $this->at($value, $spec, $at, $depth + 1);
            if ($wrong === null) {
                return null;
            }
            $first ??= $wrong;
        }

        return $first ?? $at;
    }

    /** A string, a tag, or a list of such, nested at most `$levels` deep. */
    private function strings(mixed $value, int $levels, string $at): ?string
    {
        $this->budget->node();
        if (is_string($value) || $value instanceof TaggedValue) {
            return null;
        }
        if ($levels < 1 || !is_array($value) || !array_is_list($value)) {
            return $at;
        }
        foreach ($value as $i => $item) {
            $wrong = $this->strings($item, $levels - 1, "{$at}[{$i}]");
            if ($wrong !== null) {
                return $wrong;
            }
        }

        return null;
    }

    /** A key appended to a path (only its plain characters: the path goes into a note of the report). */
    public static function path(string $at, int|string $key): string
    {
        $key = (string) preg_replace('~[^\w.@/-]~', '?', substr((string) $key, 0, 40));

        return $at === '' ? $key : "{$at}.{$key}";
    }
}
