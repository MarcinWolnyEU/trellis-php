<?php

declare(strict_types=1);

namespace Trellis\Contract\Schema;

use InvalidArgumentException;

/**
 * `z.string()` with the checks the contracts use: `min`, `max`, `regex`
 * (JS regex sources, see {@see JsRegex}) and the ISO-datetime format
 * (`z.iso.datetime()`). Lengths count UTF-16 code units, like JS
 * `String.prototype.length`.
 */
final class StringSchema extends Schema
{
    /** zod 4.4.3 `regexes.datetime({ offset: false, local: false, precision: null })`. */
    private const DATETIME_SOURCE = '^(?:(?:\d\d[2468][048]|\d\d[13579][26]|\d\d0[48]|[02468][048]00|[13579][26]00)-02-29'
        . '|\d{4}-(?:(?:0[13578]|1[02])-(?:0[1-9]|[12]\d|3[01])|(?:0[469]|11)-(?:0[1-9]|[12]\d|30)|(?:02)-(?:0[1-9]|1\d|2[0-8])))'
        . 'T(?:(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d(?:\.\d+)?)?(?:Z))$';

    protected function parseValue(Payload $payload): Payload
    {
        if (!is_string($payload->value)) {
            self::addIssue($payload, ['code' => 'invalid_type', 'expected' => 'string', 'input' => $payload->value]);
        }

        return $payload;
    }

    /** `.min(n)`: at least `$minimum` characters. */
    public function min(int $minimum, ?string $message = null): self
    {
        return $this->withCheck(LengthChecks::min($minimum, $message));
    }

    /** `.max(n)`: at most `$maximum` characters. */
    public function max(int $maximum, ?string $message = null): self
    {
        return $this->withCheck(LengthChecks::max($maximum, $message));
    }

    /**
     * `.regex(/source/, message)`: the value must match the JS regex source.
     *
     * @throws InvalidArgumentException when PCRE cannot compile the source
     */
    public function regex(string $source, ?string $message = null): self
    {
        $pattern = JsRegex::compile($source);
        if ($pattern === null) {
            throw new InvalidArgumentException("invalid regex source: {$source}");
        }
        $display = JsRegex::display($source);

        return $this->withCheck(new Check(static function (Payload $payload) use ($pattern, $display, $message): void {
            if (JsRegex::test($pattern, (string) $payload->value)) {
                return;
            }
            $issue = [
                'code' => 'invalid_format',
                'format' => 'regex',
                'origin' => 'string',
                'pattern' => $display,
                'input' => $payload->value,
                'continue' => true,
            ];
            if ($message !== null) {
                $issue['message'] = $message;
            }
            self::addIssue($payload, $issue);
        }));
    }

    /** `z.iso.datetime()` format: `YYYY-MM-DDTHH:MM[:SS[.fff…]]Z`. */
    public function datetime(?string $message = null): self
    {
        $pattern = (string) JsRegex::compile(self::DATETIME_SOURCE);

        return $this->withCheck(new Check(static function (Payload $payload) use ($pattern, $message): void {
            if (JsRegex::test($pattern, (string) $payload->value)) {
                return;
            }
            $issue = [
                'code' => 'invalid_format',
                'format' => 'datetime',
                'origin' => 'string',
                'input' => $payload->value,
                'continue' => true,
            ];
            if ($message !== null) {
                $issue['message'] = $message;
            }
            self::addIssue($payload, $issue);
        }));
    }
}
