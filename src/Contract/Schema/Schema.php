<?php

declare(strict_types=1);

namespace Trellis\Contract\Schema;

use Closure;
use stdClass;

/**
 * Base of the in-house zod-like validator (peer of zod 4's `$ZodType`; the
 * contracts' `z.*` schemas map 1:1 onto the subclasses built by {@see Z}).
 *
 * Semantics follow zod 4.4.3 where they are observable:
 *
 * - `parse()` returns the **normalized** value — object/record output is
 *   rebuilt (object keys in schema-shape order, absent optionals omitted,
 *   defaults filled) — or throws {@see SchemaError}; `safeParse()` returns a
 *   {@see SafeParseResult} instead of throwing.
 * - Checks (`min`, `regex`, `refine`, `superRefine`, …) run after the type
 *   parse. A type failure (and every structural issue) aborts the remaining
 *   checks of the enclosing schemas; check failures do not, so an object's
 *   `superRefine` still runs when a field only failed e.g. a length check —
 *   exactly zod's `continue` rule.
 * - Schemas are immutable: every fluent method returns a modified clone, so
 *   shared schema instances can be cached safely.
 *
 * `dump()` prepares a (valid) value for `json_encode`: object and record
 * values become `stdClass` when empty (or list-shaped), so an empty map prints
 * `{}` — PHP cannot tell `[]` from `{}` otherwise. Key order is preserved.
 */
abstract class Schema
{
    /** @var list<Check> */
    protected array $checks = [];

    /** Type-level parse (zod's `_zod.parse`); may return another payload. */
    abstract protected function parseValue(Payload $payload): Payload;

    /**
     * Run the type parse then the checks (zod's `_zod.run`).
     *
     * @internal composite schemas call this on their children
     */
    public function run(Payload $payload): Payload
    {
        $result = $this->parseValue($payload);
        if ($this->checks === []) {
            return $result;
        }

        return self::runChecks($result, $this->checks);
    }

    /**
     * Validate and normalize `$value`, throwing on any issue.
     *
     * @throws SchemaError
     */
    public function parse(mixed $value): mixed
    {
        $result = $this->safeParse($value);
        if ($result->error !== null) {
            throw $result->error;
        }

        return $result->data;
    }

    /** Validate and normalize `$value` without throwing. */
    public function safeParse(mixed $value): SafeParseResult
    {
        $payload = $this->run(new Payload($value));
        if ($payload->issues === []) {
            return SafeParseResult::ok($payload->value);
        }

        return SafeParseResult::fail(new SchemaError(array_values(array_map(Issues::finalize(...), $payload->issues))));
    }

    /** Whether `$value` validates (convenience over `safeParse()->success`). */
    public function accepts(mixed $value): bool
    {
        return $this->safeParse($value)->success;
    }

    /**
     * Prepare a value of this schema's shape for `json_encode`: empty (or
     * list-shaped) object/record values become `stdClass` so they print as
     * `{}`. Values are not validated; key order is preserved.
     */
    public function dump(mixed $value): mixed
    {
        return $value;
    }

    public function optional(): OptionalSchema
    {
        return new OptionalSchema($this);
    }

    public function nullable(): NullableSchema
    {
        return new NullableSchema($this);
    }

    /** `.default(value)`: an absent value becomes `$value` (not re-validated, as in zod). */
    public function default(mixed $value): DefaultSchema
    {
        return new DefaultSchema($this, $value, false);
    }

    /** `.prefault(value)`: an absent value is replaced by `$value` and then parsed. */
    public function prefault(mixed $value): DefaultSchema
    {
        return new DefaultSchema($this, $value, true);
    }

    /**
     * `.refine(fn, params)`: a `custom` issue when `$fn($value)` is falsy.
     *
     * `$params` is the message, or `['message' => ?string, 'path' => ?list,
     * 'abort' => ?bool]`.
     *
     * @param Closure(mixed): bool $fn
     * @param string|array{message?: string, path?: list<string|int>, abort?: bool}|null $params
     */
    public function refine(Closure $fn, string|array|null $params = null): static
    {
        $params = is_string($params) ? ['message' => $params] : ($params ?? []);
        $message = $params['message'] ?? null;
        $path = $params['path'] ?? [];
        $abort = $params['abort'] ?? false;

        return $this->withCheck(new Check(static function (Payload $payload) use ($fn, $message, $path, $abort): void {
            if ($fn($payload->value)) {
                return;
            }
            $issue = ['code' => 'custom', 'path' => $path, 'continue' => !$abort];
            if ($message !== null) {
                $issue['message'] = $message;
            }
            $payload->issues[] = $issue;
        }));
    }

    /**
     * `.superRefine((value, ctx) => …)`: arbitrary cross-field rules adding
     * located custom issues through {@see RefinementContext::addIssue()}.
     *
     * @param Closure(mixed, RefinementContext): void $fn
     */
    public function superRefine(Closure $fn): static
    {
        return $this->withCheck(new Check(static function (Payload $payload) use ($fn): void {
            $fn($payload->value, new RefinementContext($payload));
        }));
    }

    /** zod's `optin === "optional"`: an absent key is acceptable input. */
    public function isOptionalIn(): bool
    {
        return false;
    }

    /** zod's `optout === "optional"`: the output may be absent. */
    public function isOptionalOut(): bool
    {
        return false;
    }

    protected function withCheck(Check $check): static
    {
        $clone = clone $this;
        $clone->checks[] = $check;

        return $clone;
    }

    /**
     * zod's `runChecks`: skip checks once an aborting issue exists, except
     * `when`-guarded checks, which only an explicit abort stops.
     *
     * @param list<Check> $checks
     */
    protected static function runChecks(Payload $payload, array $checks): Payload
    {
        $isAborted = self::aborted($payload);
        foreach ($checks as $check) {
            if ($check->when !== null) {
                if (self::explicitlyAborted($payload) || !($check->when)($payload)) {
                    continue;
                }
            } elseif ($isAborted) {
                continue;
            }
            $before = count($payload->issues);
            ($check->check)($payload);
            if (count($payload->issues) === $before) {
                continue;
            }
            if (!$isAborted) {
                $isAborted = self::aborted($payload, $before);
            }
        }

        return $payload;
    }

    /** zod's `util.aborted`: any issue (from `$start`) without `continue: true`. */
    protected static function aborted(Payload $payload, int $start = 0): bool
    {
        $count = count($payload->issues);
        for ($i = $start; $i < $count; $i++) {
            if (($payload->issues[$i]['continue'] ?? null) !== true) {
                return true;
            }
        }

        return false;
    }

    /** zod's `util.explicitlyAborted`: any issue (from `$start`) with `continue: false`. */
    protected static function explicitlyAborted(Payload $payload, int $start = 0): bool
    {
        $count = count($payload->issues);
        for ($i = $start; $i < $count; $i++) {
            if (($payload->issues[$i]['continue'] ?? null) === false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Prepend `$segment` to every issue path (zod's `util.prefixIssues`).
     *
     * @param list<array<string, mixed>> $issues
     * @return list<array<string, mixed>>
     */
    protected static function prefixIssues(string|int $segment, array $issues): array
    {
        foreach ($issues as $index => $issue) {
            $path = $issue['path'] ?? [];
            array_unshift($path, $segment);
            $issues[$index]['path'] = $path;
        }

        return $issues;
    }

    /**
     * Append an issue (path relative to this schema).
     *
     * @param array<string, mixed> $issue
     */
    protected static function addIssue(Payload $payload, array $issue): void
    {
        $issue['path'] ??= [];
        $payload->issues[] = $issue;
    }

    /** A JSON object value as PHP sees it: a map array (or empty array) or `stdClass`. */
    protected static function isObjectLike(mixed $value): bool
    {
        return $value instanceof stdClass || (is_array($value) && ($value === [] || !array_is_list($value)));
    }

    /** @return array<array-key, mixed> */
    protected static function objectEntries(mixed $value): array
    {
        return $value instanceof stdClass ? get_object_vars($value) : (array) $value;
    }

    /** Numbers compare by value (JS has one number type); everything else strictly. */
    protected static function sameValue(mixed $a, mixed $b): bool
    {
        if ((is_int($a) || is_float($a)) && (is_int($b) || is_float($b))) {
            return $a == $b;
        }

        return $a === $b;
    }

    /**
     * An object/record dump value: `stdClass` when it would otherwise encode
     * as a JSON array (empty or list-shaped keys).
     *
     * @param array<array-key, mixed> $map
     * @return array<array-key, mixed>|stdClass
     */
    protected static function jsonObject(array $map): array|stdClass
    {
        return $map === [] || array_is_list($map) ? (object) $map : $map;
    }
}
