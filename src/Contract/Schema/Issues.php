<?php

declare(strict_types=1);

namespace Trellis\Contract\Schema;

use ReflectionClass;
use stdClass;
use UnitEnum;

/**
 * Issue messages and rendering (no single upstream file).
 *
 * - {@see Issues::message()} reproduces zod 4.4.3's English locale
 *   (`zod/v4/locales/en.js`) for every issue code the schemas emit, so a
 *   ported message reads exactly like upstream's (`Too big: expected number to
 *   be <=100`, `Unrecognized key: "hooks"`).
 * - {@see Issues::format()} is the one shared user-facing rendering upstream
 *   repeats in `config/load.ts`, `compare/load.ts` and `cli/provider-flags.ts`:
 *   `issues.map((issue) => `${issue.path.join(".") || "<root>"}: ${issue.message}`).join("; ")`.
 */
final class Issues
{
    private const SIZABLE = [
        'string' => 'characters',
        'file' => 'bytes',
        'array' => 'items',
        'set' => 'items',
        'map' => 'entries',
    ];

    private const FORMATS = [
        'regex' => 'input',
        'datetime' => 'ISO datetime',
        'date' => 'ISO date',
        'time' => 'ISO time',
    ];

    /**
     * Codes whose zod message is a fixed phrase followed by one issue field
     * (`Invalid key in ${issue.origin}`), as `[phrase, field]`. The field
     * renders through {@see self::jsNumber()}: a number the way JS prints it,
     * anything else (an `origin`) cast to a string.
     */
    private const PHRASE_MESSAGES = [
        'not_multiple_of' => ['Invalid number: must be a multiple of ', 'divisor'],
        'invalid_key' => ['Invalid key in ', 'origin'],
        'invalid_element' => ['Invalid value in ', 'origin'],
    ];

    /**
     * Render issues the way upstream reports them to operators:
     * `path.to.key: message; <root>: message`.
     *
     * @param list<array{path: list<string|int>, message: string, ...}> $issues
     */
    public static function format(array $issues): string
    {
        return implode('; ', array_map(self::formatIssue(...), $issues));
    }

    /**
     * One issue as `path: message` (`<root>` for the empty path).
     *
     * @param array{path: list<string|int>, message: string, ...} $issue
     */
    public static function formatIssue(array $issue): string
    {
        $path = self::path($issue['path']);

        return ($path === '' ? '<root>' : $path) . ': ' . $issue['message'];
    }

    /**
     * `issue.path.join(".")`.
     *
     * @param list<string|int> $path
     */
    public static function path(array $path): string
    {
        return implode('.', array_map(static fn(string|int $segment): string => (string) $segment, $path));
    }

    /**
     * Turn a raw payload issue into the public `{path, message, code}` shape.
     *
     * @internal
     * @param array<string, mixed> $issue
     * @return array{path: list<string|int>, message: string, code: string}
     */
    public static function finalize(array $issue): array
    {
        $message = $issue['message'] ?? null;

        return [
            'path' => $issue['path'] ?? [],
            'message' => is_string($message) && $message !== '' ? $message : self::message($issue),
            'code' => (string) $issue['code'],
        ];
    }

    /**
     * zod 4.4.3 English locale message for a raw issue.
     *
     * @param array<string, mixed> $issue
     */
    public static function message(array $issue): string
    {
        $code = (string) $issue['code'];
        if (isset(self::PHRASE_MESSAGES[$code])) {
            [$phrase, $field] = self::PHRASE_MESSAGES[$code];

            return $phrase . self::jsNumber($issue[$field]);
        }

        return match ($code) {
            'invalid_type' => self::invalidTypeMessage($issue),
            'invalid_value' => self::invalidValueMessage($issue),
            'too_big' => self::tooBigMessage($issue),
            'too_small' => self::tooSmallMessage($issue),
            'invalid_format' => self::invalidFormatMessage($issue),
            'unrecognized_keys' => self::unrecognizedKeysMessage($issue),
            'invalid_union' => self::invalidUnionMessage($issue),
            default => 'Invalid input',
        };
    }

    /**
     * zod's `util.parsedType` over PHP values: JSON-shaped arrays read as
     * `array` (lists) or `object` (maps); an empty PHP array reads as `array`.
     */
    public static function parsedType(mixed $value): string
    {
        if (is_array($value)) {
            return $value === [] || array_is_list($value) ? 'array' : 'object';
        }
        if (is_object($value)) {
            return self::parsedObjectType($value);
        }

        return self::parsedScalarType($value);
    }

    /** `util.stringifyPrimitive`: strings double-quoted, everything else as JS prints it. */
    public static function stringifyPrimitive(mixed $value): string
    {
        return is_string($value) ? '"' . $value . '"' : self::templateString($value);
    }

    /** JS template-literal rendering of a primitive (`${value}`). */
    public static function templateString(mixed $value): string
    {
        return match (true) {
            is_string($value) => $value,
            $value === null => 'null',
            $value === Undefined::Value => 'undefined',
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value), is_float($value) => self::jsNumber($value),
            default => get_debug_type($value),
        };
    }

    /** `Number.prototype.toString()` for the numbers bounds and literals carry. */
    public static function jsNumber(mixed $number): string
    {
        if (is_int($number)) {
            return (string) $number;
        }
        if (!is_float($number)) {
            return (string) $number;
        }
        if (is_nan($number)) {
            return 'NaN';
        }
        if (is_infinite($number)) {
            return $number > 0 ? 'Infinity' : '-Infinity';
        }
        if (floor($number) === $number && abs($number) < 1e21) {
            return $number == 0.0 ? '0' : sprintf('%.0f', $number);
        }

        return (string) json_encode($number);
    }

    /** @param list<mixed> $values */
    private static function joinValues(array $values, string $separator): string
    {
        return implode($separator, array_map(self::stringifyPrimitive(...), $values));
    }

    /** {@see self::parsedType()} for objects: the `Undefined` sentinel, plain objects and enums, else the class name. */
    private static function parsedObjectType(object $value): string
    {
        if ($value === Undefined::Value) {
            return 'undefined';
        }
        if ($value instanceof stdClass || $value instanceof UnitEnum) {
            return 'object';
        }

        return (new ReflectionClass($value))->getShortName();
    }

    /** {@see self::parsedType()} for everything but arrays and objects. */
    private static function parsedScalarType(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            is_bool($value) => 'boolean',
            is_int($value) => 'number',
            is_float($value) => is_nan($value) ? 'nan' : 'number',
            is_string($value) => 'string',
            default => get_debug_type($value),
        };
    }

    /** @param array<string, mixed> $issue an `invalid_type` issue */
    private static function invalidTypeMessage(array $issue): string
    {
        $expected = $issue['expected'] === 'nan' ? 'NaN' : (string) $issue['expected'];
        $received = self::parsedType($issue['input'] ?? null);

        return "Invalid input: expected {$expected}, received " . ($received === 'nan' ? 'NaN' : $received);
    }

    /** @param array<string, mixed> $issue an `invalid_value` issue */
    private static function invalidValueMessage(array $issue): string
    {
        /** @var list<mixed> $values */
        $values = $issue['values'];
        if (count($values) === 1) {
            return 'Invalid input: expected ' . self::stringifyPrimitive($values[0]);
        }

        return 'Invalid option: expected one of ' . self::joinValues($values, '|');
    }

    /** @param array<string, mixed> $issue a `too_big` issue */
    private static function tooBigMessage(array $issue): string
    {
        $adj = ($issue['inclusive'] ?? false) ? '<=' : '<';
        $origin = $issue['origin'] ?? null;
        $maximum = self::jsNumber($issue['maximum']);
        if (is_string($origin) && isset(self::SIZABLE[$origin])) {
            return "Too big: expected {$origin} to have {$adj}{$maximum} " . self::SIZABLE[$origin];
        }

        return 'Too big: expected ' . ($origin ?? 'value') . " to be {$adj}{$maximum}";
    }

    /** @param array<string, mixed> $issue a `too_small` issue */
    private static function tooSmallMessage(array $issue): string
    {
        $adj = ($issue['inclusive'] ?? false) ? '>=' : '>';
        $origin = $issue['origin'] ?? null;
        $minimum = self::jsNumber($issue['minimum']);
        if (is_string($origin) && isset(self::SIZABLE[$origin])) {
            return "Too small: expected {$origin} to have {$adj}{$minimum} " . self::SIZABLE[$origin];
        }

        return 'Too small: expected ' . $origin . " to be {$adj}{$minimum}";
    }

    /** @param array<string, mixed> $issue an `invalid_format` issue */
    private static function invalidFormatMessage(array $issue): string
    {
        $format = (string) $issue['format'];
        if ($format === 'starts_with') {
            return 'Invalid string: must start with "' . $issue['prefix'] . '"';
        }
        if ($format === 'ends_with') {
            return 'Invalid string: must end with "' . $issue['suffix'] . '"';
        }
        if ($format === 'includes') {
            return 'Invalid string: must include "' . $issue['includes'] . '"';
        }
        if ($format === 'regex') {
            return 'Invalid string: must match pattern ' . $issue['pattern'];
        }

        return 'Invalid ' . (self::FORMATS[$format] ?? $format);
    }

    /** @param array<string, mixed> $issue an `unrecognized_keys` issue */
    private static function unrecognizedKeysMessage(array $issue): string
    {
        /** @var list<string> $keys */
        $keys = $issue['keys'];

        return 'Unrecognized key' . (count($keys) > 1 ? 's' : '') . ': ' . self::joinValues($keys, ', ');
    }

    /** @param array<string, mixed> $issue an `invalid_union` issue (with `options` when a discriminator matched nothing) */
    private static function invalidUnionMessage(array $issue): string
    {
        $options = $issue['options'] ?? [];
        if (is_array($options) && $options !== []) {
            $quoted = array_map(
                static fn(mixed $option): string => "'" . self::templateString($option) . "'",
                $options,
            );

            return 'Invalid discriminator value. Expected ' . implode(' | ', $quoted);
        }

        return 'Invalid input';
    }
}
