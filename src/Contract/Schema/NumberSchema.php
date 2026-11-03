<?php

declare(strict_types=1);

namespace Trellis\Contract\Schema;

/**
 * `z.number()`: accepts PHP `int` and finite `float`; rejects NaN and ±INF
 * (zod 4 numbers are always finite — `.finite()` is a no-op kept for porting
 * fidelity) and every non-number, including numeric strings.
 *
 * `.int()` accepts integral floats (`2.0`, JS has one number type) and
 * normalizes them to `int`, so parsed integer fields compare strictly.
 */
final class NumberSchema extends Schema
{
    private const MAX_SAFE_INTEGER = 9007199254740991;

    protected function parseValue(Payload $payload): Payload
    {
        $value = $payload->value;
        if (is_int($value) || (is_float($value) && is_finite($value))) {
            return $payload;
        }
        self::addIssue($payload, ['code' => 'invalid_type', 'expected' => 'number', 'input' => $value]);

        return $payload;
    }

    /** `.finite()` — zod 4 numbers are already finite; kept for porting fidelity. */
    public function finite(): self
    {
        return $this;
    }

    /** `.int()`: a safe integer. */
    public function int(): self
    {
        return $this->withCheck(new Check(static function (Payload $payload): void {
            $value = $payload->value;
            $integral = is_int($value) || (is_float($value) && floor($value) === $value);
            if (!$integral) {
                self::addIssue($payload, [
                    'code' => 'invalid_type',
                    'expected' => 'int',
                    'format' => 'safeint',
                    'input' => $value,
                    'continue' => false,
                ]);

                return;
            }
            if (abs($value) > self::MAX_SAFE_INTEGER) {
                self::addIssue($payload, $value > 0
                    ? ['code' => 'too_big', 'maximum' => self::MAX_SAFE_INTEGER, 'origin' => 'int', 'inclusive' => true,
                        'input' => $value, 'continue' => true]
                    : ['code' => 'too_small', 'minimum' => -self::MAX_SAFE_INTEGER, 'origin' => 'int', 'inclusive' => true,
                        'input' => $value, 'continue' => true]);

                return;
            }
            $payload->value = (int) $value;
        }));
    }

    /** `.min(n)` / `.gte(n)`. */
    public function min(int|float $minimum, ?string $message = null): self
    {
        return $this->gte($minimum, $message);
    }

    public function gte(int|float $minimum, ?string $message = null): self
    {
        return $this->bound('too_small', $minimum, true, $message);
    }

    public function gt(int|float $minimum, ?string $message = null): self
    {
        return $this->bound('too_small', $minimum, false, $message);
    }

    /** `.max(n)` / `.lte(n)`. */
    public function max(int|float $maximum, ?string $message = null): self
    {
        return $this->lte($maximum, $message);
    }

    public function lte(int|float $maximum, ?string $message = null): self
    {
        return $this->bound('too_big', $maximum, true, $message);
    }

    public function lt(int|float $maximum, ?string $message = null): self
    {
        return $this->bound('too_big', $maximum, false, $message);
    }

    /** `.positive()` = `.gt(0)`. */
    public function positive(?string $message = null): self
    {
        return $this->gt(0, $message);
    }

    /** `.nonnegative()` = `.gte(0)`. */
    public function nonnegative(?string $message = null): self
    {
        return $this->gte(0, $message);
    }

    private function bound(string $code, int|float $limit, bool $inclusive, ?string $message): self
    {
        return $this->withCheck(new Check(static function (Payload $payload) use ($code, $limit, $inclusive, $message): void {
            $value = $payload->value;
            $ok = $code === 'too_small'
                ? ($inclusive ? $value >= $limit : $value > $limit)
                : ($inclusive ? $value <= $limit : $value < $limit);
            if ($ok) {
                return;
            }
            $issue = [
                'code' => $code,
                'origin' => 'number',
                $code === 'too_small' ? 'minimum' : 'maximum' => $limit,
                'inclusive' => $inclusive,
                'input' => $value,
                'continue' => true,
            ];
            if ($message !== null) {
                $issue['message'] = $message;
            }
            self::addIssue($payload, $issue);
        }));
    }
}
