<?php

declare(strict_types=1);

namespace Trellis\Contract\Schema;

/**
 * zod's `$ZodCheckMinLength` / `$ZodCheckMaxLength` for strings and arrays.
 *
 * Length checks are `when`-guarded: they run whenever the value has a length
 * (a string or a list), even after a non-explicit abort — zod's behaviour.
 *
 * @internal
 */
final class LengthChecks
{
    public static function min(int $minimum, ?string $message): Check
    {
        return new Check(
            static function (Payload $payload) use ($minimum, $message): void {
                if (self::length($payload->value) >= $minimum) {
                    return;
                }
                $issue = [
                    'code' => 'too_small',
                    'origin' => self::origin($payload->value),
                    'minimum' => $minimum,
                    'inclusive' => true,
                    'input' => $payload->value,
                    'continue' => true,
                    'path' => [],
                ];
                if ($message !== null) {
                    $issue['message'] = $message;
                }
                $payload->issues[] = $issue;
            },
            self::hasLength(...),
        );
    }

    public static function max(int $maximum, ?string $message): Check
    {
        return new Check(
            static function (Payload $payload) use ($maximum, $message): void {
                if (self::length($payload->value) <= $maximum) {
                    return;
                }
                $issue = [
                    'code' => 'too_big',
                    'origin' => self::origin($payload->value),
                    'maximum' => $maximum,
                    'inclusive' => true,
                    'input' => $payload->value,
                    'continue' => true,
                    'path' => [],
                ];
                if ($message !== null) {
                    $issue['message'] = $message;
                }
                $payload->issues[] = $issue;
            },
            self::hasLength(...),
        );
    }

    /** JS `String.prototype.length` (UTF-16 code units) or the list length. */
    public static function length(mixed $value): int
    {
        if (is_string($value)) {
            if (preg_match('/[\x80-\xff]/', $value) !== 1) {
                return strlen($value);
            }
            $utf16 = mb_convert_encoding($value, 'UTF-16LE', 'UTF-8');

            return intdiv(strlen($utf16), 2);
        }

        return is_array($value) ? count($value) : 0;
    }

    private static function hasLength(Payload $payload): bool
    {
        $value = $payload->value;

        return is_string($value) || (is_array($value) && array_is_list($value));
    }

    private static function origin(mixed $value): string
    {
        return is_string($value) ? 'string' : (is_array($value) ? 'array' : 'unknown');
    }
}
