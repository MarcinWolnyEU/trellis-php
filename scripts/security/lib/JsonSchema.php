<?php

declare(strict_types=1);

namespace Trellis\Scripts;

use LogicException;
use stdClass;

/**
 * A small JSON Schema (draft 2020-12) validator for the committed data files
 * (no upstream peer). The repo deliberately carries no JSON Schema package
 * (offline, dependency-light gates), so this implements exactly the subset the
 * schemas in scripts/security/data/ use and **refuses any other keyword** with
 * a {@see LogicException}: a schema can never silently contain a rule that is
 * not enforced.
 *
 * Supported: type, enum, const, properties, required, additionalProperties
 * (bool | schema), patternProperties, propertyNames, minProperties,
 * dependentRequired, items, minItems, maxItems, uniqueItems, minLength,
 * maxLength, pattern, minimum, maximum, format `date`, $ref (local `#/...`),
 * allOf, anyOf, oneOf, not. Annotations ($schema, $id, $comment, $defs, title,
 * description, examples, default) are ignored.
 *
 * Instances and schemas must be decoded with `json_decode($text, false)` so an
 * empty object (`{}`) stays distinguishable from an empty array.
 *
 * Every keyword validator gets the {@see JsonSchemaScope} it runs in: the
 * schema, the instance's JSON pointer, the root schema and the error list.
 */
final class JsonSchema
{
    private const ANNOTATIONS = ['$schema', '$id', '$comment', '$defs', 'title', 'description', 'examples', 'default'];

    /** Keywords that constrain only objects; every other instance passes them (applicability is `type`'s job). */
    private const OBJECT_KEYWORDS = ['properties', 'additionalProperties', 'patternProperties', 'required', 'propertyNames', 'minProperties', 'dependentRequired'];

    /** Keywords that constrain only arrays. */
    private const ARRAY_KEYWORDS = ['items', 'minItems', 'maxItems', 'uniqueItems'];

    /** Keywords that constrain only strings. */
    private const STRING_KEYWORDS = ['minLength', 'maxLength', 'pattern', 'format'];

    /** Keywords that constrain only numbers. */
    private const NUMBER_KEYWORDS = ['minimum', 'maximum'];

    /** Keywords that apply subschemas to the same instance and combine the outcomes. */
    private const COMBINATORS = ['allOf', 'anyOf', 'oneOf', 'not'];

    /**
     * @return list<string> one `<json pointer>: <message>` per violation; empty when valid
     */
    public static function validate(mixed $data, stdClass $schema): array
    {
        $scope = JsonSchemaScope::document($schema);
        self::check($data, $scope);

        return $scope->errors();
    }

    private static function check(mixed $data, JsonSchemaScope $scope): void
    {
        foreach (get_object_vars($scope->schema) as $keyword => $rule) {
            if (in_array($keyword, self::ANNOTATIONS, true)) {
                continue;
            }
            self::apply((string) $keyword, $rule, $data, $scope);
        }
    }

    /** Enforce one keyword through its validator; an unsupported keyword is refused. */
    private static function apply(string $keyword, mixed $rule, mixed $data, JsonSchemaScope $scope): void
    {
        match (true) {
            $keyword === '$ref' => self::check($data, $scope->withSchema(self::resolve((string) $rule, $scope->root))),
            $keyword === 'type' => self::type($data, $rule, $scope),
            $keyword === 'enum' => self::enum($data, (array) $rule, $scope),
            $keyword === 'const' => self::enum($data, [$rule], $scope),
            in_array($keyword, self::OBJECT_KEYWORDS, true) => self::object($keyword, $rule, $data, $scope),
            in_array($keyword, self::ARRAY_KEYWORDS, true) => self::array($keyword, $rule, $data, $scope),
            in_array($keyword, self::STRING_KEYWORDS, true) => self::string($keyword, $rule, $data, $scope),
            in_array($keyword, self::NUMBER_KEYWORDS, true) => self::number($keyword, $rule, $data, $scope),
            in_array($keyword, self::COMBINATORS, true) => self::combine($keyword, $rule, $data, $scope),
            default => throw new LogicException("unsupported JSON Schema keyword `{$keyword}` at " . $scope->pointer()),
        };
    }

    private static function type(mixed $data, mixed $rule, JsonSchemaScope $scope): void
    {
        $types = (array) $rule;
        foreach ($types as $type) {
            if (self::isType($data, (string) $type)) {
                return;
            }
        }
        $scope->fail('must be of type ' . implode('|', $types) . ', got ' . self::typeName($data));
    }

    /** @param array<mixed> $values */
    private static function enum(mixed $data, array $values, JsonSchemaScope $scope): void
    {
        foreach ($values as $value) {
            if (self::same($data, $value)) {
                return;
            }
        }
        $scope->fail('must be one of ' . json_encode($values, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    private static function object(string $keyword, mixed $rule, mixed $data, JsonSchemaScope $scope): void
    {
        if (!$data instanceof stdClass) {
            return; // applicability is `type`'s job
        }
        $members = get_object_vars($data);
        switch ($keyword) {
            case 'required':
                self::required($rule, $members, $scope);
                break;
            case 'minProperties':
                self::minProperties($rule, $members, $scope);
                break;
            case 'dependentRequired':
                self::dependentRequired($rule, $members, $scope);
                break;
            case 'propertyNames':
                self::propertyNames($rule, $members, $scope);
                break;
            case 'properties':
                self::properties($rule, $members, $scope);
                break;
            case 'patternProperties':
                self::patternProperties($rule, $members, $scope);
                break;
            case 'additionalProperties':
                self::additionalProperties($rule, $members, $scope);
                break;
        }
    }

    /** @param array<mixed> $members */
    private static function required(mixed $rule, array $members, JsonSchemaScope $scope): void
    {
        foreach ((array) $rule as $name) {
            if (!array_key_exists((string) $name, $members)) {
                $scope->fail("missing required property `{$name}`");
            }
        }
    }

    /** @param array<mixed> $members */
    private static function minProperties(mixed $rule, array $members, JsonSchemaScope $scope): void
    {
        if (count($members) < (int) $rule) {
            $scope->fail("must have at least {$rule} properties");
        }
    }

    /** @param array<mixed> $members */
    private static function dependentRequired(mixed $rule, array $members, JsonSchemaScope $scope): void
    {
        foreach (get_object_vars($rule) as $name => $needed) {
            foreach ((array) $needed as $other) {
                if (array_key_exists((string) $name, $members) && !array_key_exists((string) $other, $members)) {
                    $scope->fail("property `{$name}` requires `{$other}`");
                }
            }
        }
    }

    /** @param array<mixed> $members */
    private static function propertyNames(mixed $rule, array $members, JsonSchemaScope $scope): void
    {
        foreach (array_keys($members) as $name) {
            self::check((string) $name, $scope->member($name, $rule));
        }
    }

    /** @param array<mixed> $members */
    private static function properties(mixed $rule, array $members, JsonSchemaScope $scope): void
    {
        foreach (get_object_vars($rule) as $name => $sub) {
            if (array_key_exists((string) $name, $members)) {
                self::check($members[$name], $scope->member($name, $sub));
            }
        }
    }

    /** @param array<mixed> $members */
    private static function patternProperties(mixed $rule, array $members, JsonSchemaScope $scope): void
    {
        foreach (get_object_vars($rule) as $pattern => $sub) {
            foreach ($members as $name => $value) {
                if (self::matches((string) $pattern, (string) $name)) {
                    self::check($value, $scope->member($name, $sub));
                }
            }
        }
    }

    /** @param array<mixed> $members */
    private static function additionalProperties(mixed $rule, array $members, JsonSchemaScope $scope): void
    {
        $known = get_object_vars($scope->schema->properties ?? new stdClass());
        $patterns = array_keys(get_object_vars($scope->schema->patternProperties ?? new stdClass()));
        foreach ($members as $name => $value) {
            $name = (string) $name;
            if (array_key_exists($name, $known) || array_filter($patterns, static fn(string $p): bool => self::matches($p, $name)) !== []) {
                continue;
            }
            if ($rule === false) {
                $scope->failMember($name, 'additional property is not allowed');
            } elseif ($rule instanceof stdClass) {
                self::check($value, $scope->member($name, $rule));
            }
        }
    }

    private static function array(string $keyword, mixed $rule, mixed $data, JsonSchemaScope $scope): void
    {
        if (!is_array($data)) {
            return;
        }
        if ($keyword === 'items') {
            foreach ($data as $index => $item) {
                self::check($item, $scope->member($index, $rule));
            }

            return;
        }
        $problem = self::arrayProblem($keyword, $rule, $data);
        if ($problem !== null) {
            $scope->fail($problem);
        }
    }

    /**
     * The violation of a `minItems` / `maxItems` / `uniqueItems` rule, or null.
     *
     * @param array<mixed> $data
     */
    private static function arrayProblem(string $keyword, mixed $rule, array $data): ?string
    {
        return match ($keyword) {
            'minItems' => count($data) < (int) $rule ? "must have at least {$rule} items" : null,
            'maxItems' => count($data) > (int) $rule ? "must have at most {$rule} items" : null,
            'uniqueItems' => $rule === true && self::hasDuplicates($data) ? 'items must be unique' : null,
            default => null,
        };
    }

    /** @param array<mixed> $data */
    private static function hasDuplicates(array $data): bool
    {
        $seen = array_map(static fn(mixed $item): string => (string) json_encode($item), $data);

        return count($seen) !== count(array_unique($seen));
    }

    private static function string(string $keyword, mixed $rule, mixed $data, JsonSchemaScope $scope): void
    {
        if (!is_string($data)) {
            return;
        }
        $problem = self::stringProblem($keyword, $rule, $data);
        if ($problem !== null) {
            $scope->fail($problem);
        }
    }

    /** The violation of a `minLength` / `maxLength` / `pattern` / `format` rule, or null. */
    private static function stringProblem(string $keyword, mixed $rule, string $data): ?string
    {
        $length = mb_strlen($data);

        return match ($keyword) {
            'minLength' => $length < (int) $rule ? "must be at least {$rule} characters" : null,
            'maxLength' => $length > (int) $rule ? "must be at most {$rule} characters" : null,
            'pattern' => self::matches((string) $rule, $data) ? null : "must match /{$rule}/",
            'format' => self::format((string) $rule, $data) ? null : "must be a valid {$rule}",
            default => null,
        };
    }

    private static function number(string $keyword, mixed $rule, mixed $data, JsonSchemaScope $scope): void
    {
        if (!self::isNumber($data)) {
            return;
        }
        if ($keyword === 'minimum' && $data < $rule) {
            $scope->fail("must be >= {$rule}");
        }
        if ($keyword === 'maximum' && $data > $rule) {
            $scope->fail("must be <= {$rule}");
        }
    }

    private static function combine(string $keyword, mixed $rule, mixed $data, JsonSchemaScope $scope): void
    {
        if ($keyword === 'not') {
            if (self::violations($data, $scope->isolated($rule)) === []) {
                $scope->fail('must not match the forbidden schema');
            }

            return;
        }
        $passes = 0;
        foreach ((array) $rule as $sub) {
            $subErrors = self::violations($data, $scope->isolated($sub));
            if ($subErrors === []) {
                $passes++;
            } elseif ($keyword === 'allOf') {
                $scope->record($subErrors);
            }
        }
        if ($keyword === 'anyOf' && $passes === 0) {
            $scope->fail('must match at least one of the alternatives');
        }
        if ($keyword === 'oneOf' && $passes !== 1) {
            $scope->fail("must match exactly one alternative (matched {$passes})");
        }
    }

    /** @return list<string> the violations found under an isolated scope */
    private static function violations(mixed $data, JsonSchemaScope $scope): array
    {
        self::check($data, $scope);

        return $scope->errors();
    }

    private static function resolve(string $ref, stdClass $root): stdClass
    {
        if (!str_starts_with($ref, '#')) {
            throw new LogicException("only local `#/...` references are supported, got `{$ref}`");
        }
        $node = $root;
        foreach (array_filter(explode('/', substr($ref, 1)), static fn(string $part): bool => $part !== '') as $part) {
            $part = str_replace(['~1', '~0'], ['/', '~'], $part);
            if (!$node instanceof stdClass || !property_exists($node, $part)) {
                throw new LogicException("unresolvable reference `{$ref}`");
            }
            $node = $node->{$part};
        }
        if (!$node instanceof stdClass) {
            throw new LogicException("reference `{$ref}` does not point at a schema");
        }

        return $node;
    }

    private static function isType(mixed $data, string $type): bool
    {
        return match ($type) {
            'object' => $data instanceof stdClass,
            'array' => is_array($data),
            'string' => is_string($data),
            'boolean' => is_bool($data),
            'null' => $data === null,
            'number' => self::isNumber($data),
            'integer' => self::isInteger($data),
            default => throw new LogicException("unsupported JSON Schema type `{$type}`"),
        };
    }

    /** @phpstan-assert-if-true int|float $data */
    private static function isNumber(mixed $data): bool
    {
        return is_int($data) || is_float($data);
    }

    /** An integer, or a float with no fractional part (`1.0` is an integer in JSON Schema). */
    private static function isInteger(mixed $data): bool
    {
        return is_int($data) || (is_float($data) && floor($data) === $data);
    }

    private static function typeName(mixed $data): string
    {
        return match (true) {
            $data instanceof stdClass => 'object',
            is_array($data) => 'array',
            is_int($data) => 'integer',
            is_float($data) => 'number',
            is_string($data) => 'string',
            is_bool($data) => 'boolean',
            default => 'null',
        };
    }

    private static function same(mixed $a, mixed $b): bool
    {
        if (self::isNumber($a) && self::isNumber($b)) {
            return $a == $b;
        }

        return json_encode($a) === json_encode($b);
    }

    private static function format(string $format, string $value): bool
    {
        if ($format !== 'date') {
            throw new LogicException("unsupported JSON Schema format `{$format}`");
        }

        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    private static function matches(string $pattern, string $value): bool
    {
        return preg_match('~' . str_replace('~', '\~', $pattern) . '~u', $value) === 1;
    }
}
