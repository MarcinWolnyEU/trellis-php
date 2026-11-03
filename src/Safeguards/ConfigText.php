<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

use JsonException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;
use Throwable;
use Trellis\Support\Containment;
use Trellis\Support\Path;

/**
 * Text and JSON reading helpers for safeguard inspection (no upstream file;
 * the peer of the `readFile(..., "utf8")` / `JSON.parse` calls spread over
 * src/safeguards/context.ts, agent-hooks.ts and budgets.ts).
 *
 * Reading is total: an absent, unreadable or non-regular file is `null`,
 * never an exception. A file that is not valid UTF-8 is refused by
 * {@see self::read()}, as every parser of such a file refuses it; only a
 * consumer that decodes like Node's utf8 decoder ({@see self::readLossy()})
 * gets the text with the invalid bytes replaced by U+FFFD.
 */
final class ConfigText
{
    /**
     * Collection aliases a YAML document may use (Symfony's default is 128; real GitLab files use more). The
     * limit is raised through the public `Yaml::parse` argument, never by patching the parser; the CI walkers'
     * work budget bounds what an alias tree can cost.
     */
    public const MAX_YAML_ALIASES = 5000;
    /**
     * The nesting level of Symfony's parser default (128), passed as a literal. `Yaml::parse` takes the nesting level and
     * the alias limit from symfony/yaml 7.4.12, but only from 7.4.18 does the lexer of flow collections check the level:
     * on 7.4.12 to 7.4.17 a text of unclosed brackets (`a: [x', [[[…`, 70 KB) is fatal at a 128 MB memory limit. 7.4.18 is
     * the floor of the 7.x branch in composer.json, and 8.1.6 the floor of the 8.x branch: symfony/yaml 8.0 never got the check
     * (8.0.0 to 8.0.11 do not even take the two arguments).
     */
    public const MAX_YAML_NESTING = 128;

    /** The clause for a file that resolves (through a symlink) outside the root. */
    public const OUTSIDE = 'resolves outside the repository';
    /** The clause for a symlink that resolves to no file (it can not be told apart from one whose target outside was deleted). */
    public const DANGLING = 'is a link that resolves to no file';

    /** The largest file {@see self::read()} reads (1 MiB); a larger one is `null`, and {@see self::tooLarge()} tells it from an absent one. */
    public const MAX_CONFIG_BYTES = 1_048_576;

    /** The `depth` given to `json_decode`: a text nested 127 levels is decoded, 128 is not (the real configs nest under 10 levels). */
    public const MAX_JSON_DEPTH = 128;

    /** The YAML bytes one inspection parses (the real corpus peaks at 969 KB for a repository). */
    public const MAX_PARSED_BYTES_TOTAL = 6_291_456;

    private static float $seconds = 0.0;
    private static int $parsedBytes = 0;
    /** JSON insignificant whitespace (RFC 8259). */
    private const JSON_WS = " \t\n\r";

    /**
     * Read `$rel` below `$root` as UTF-8; `null` when absent, unreadable, not valid UTF-8 or over {@see self::MAX_CONFIG_BYTES}
     * (checked on the size, before reading). A file that is not valid UTF-8 is never read as if it were: the tools that consume these
     * files (JSON and YAML parsers, PHPStan's NEON reader, libxml, the CI services' YAML readers) refuse it, so reading it with the
     * bad bytes replaced would describe a configuration that never loads. {@see self::refusal()} names that reason; a consumer that
     * decodes like Node ({@see self::readLossy()}) is the exception.
     */
    public static function read(string $root, string $rel): ?string
    {
        $text = self::readExact($root, $rel);

        return $text !== null && mb_check_encoding($text, 'UTF-8') ? $text : null;
    }

    /**
     * {@see self::read()} for a file whose consumer decodes like Node's `utf8` decoder (invalid bytes become U+FFFD and the file is
     * read: `package.json`, `.claude/settings.json`, a Jenkinsfile): the text with those bytes replaced.
     */
    public static function readLossy(string $root, string $rel): ?string
    {
        $text = self::readExact($root, $rel);

        return $text === null ? null : self::scrubbed($text);
    }

    /**
     * {@see self::read()} without any check of the encoding: the bytes of the file as they are, for a reader that decides itself
     * (a `composer.json` that is not UTF-8 does not load, which is its own `parseError`, not an absent file).
     */
    public static function readExact(string $root, string $rel): ?string
    {
        if ($rel === '' || str_contains($rel, "\0")) {
            return null;
        }
        $abs = Path::join($root, $rel);
        if (!is_file($abs) || !is_readable($abs) || self::placeRefusal($root, $rel) !== null) {
            return null;
        }
        $text = @file_get_contents($abs);

        return $text === false ? null : $text;
    }

    /**
     * Why an existing file must not be read, as a clause for a note, or `null`: it resolves (through a symlink) to a
     * place outside the root — no read ever leaves the repository — or it is over {@see self::MAX_CONFIG_BYTES}, or it is
     * not valid UTF-8 (which {@see self::read()} refuses). The message names neither the target nor any text of the file.
     */
    public static function refusal(string $root, string $rel): ?string
    {
        $place = self::placeRefusal($root, $rel);
        if ($place !== null) {
            return $place;
        }
        $text = self::readExact($root, $rel);

        return $text !== null && !mb_check_encoding($text, 'UTF-8') ? 'is not valid UTF-8; not read' : null;
    }

    /** {@see self::refusal()} without the encoding: a dangling link, a file that resolves outside the root, or one that is too large. */
    private static function placeRefusal(string $root, string $rel): ?string
    {
        if ($rel === '' || str_contains($rel, "\0")) {
            return null;
        }
        $abs = Path::join($root, $rel);
        if (is_link($abs) && !file_exists($abs)) {
            return self::DANGLING . '; not read';
        }
        if (!is_file($abs)) {
            return null;
        }
        if (!self::inside($root, $abs)) {
            return self::OUTSIDE . '; not read';
        }

        return self::tooLarge($root, $rel) ? 'is larger than ' . self::MAX_CONFIG_BYTES . ' bytes; not read' : null;
    }

    /** Whether `$abs`, with every symlink resolved, is `$root` or below it (an unresolvable path is not; {@see Containment}). */
    public static function inside(string $root, string $abs): bool
    {
        return Containment::inside($root, $abs);
    }

    /** True when `$rel` is a regular file over {@see self::MAX_CONFIG_BYTES}: present, but never read. */
    public static function tooLarge(string $root, string $rel): bool
    {
        if ($rel === '' || str_contains($rel, "\0")) {
            return false;
        }
        $abs = Path::join($root, $rel);

        return is_file($abs) && (int) @filesize($abs) > self::MAX_CONFIG_BYTES;
    }

    /**
     * `JSON.parse` peer. `object` is true when the document is a JSON object
     * (`{…}`), which PHP's associative decoding cannot tell from a list.
     *
     * @return array{ok: true, value: mixed, object: bool}|array{ok: false, error: string}
     */
    public static function parseJson(string $text): array
    {
        $refusal = JsonCost::charge($text);
        if ($refusal !== null) {
            return ['ok' => false, 'error' => $refusal];
        }
        try {
            $value = json_decode($text, true, self::MAX_JSON_DEPTH, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }

        return ['ok' => true, 'value' => $value, 'object' => str_starts_with(ltrim($text, self::JSON_WS), '{')];
    }

    /**
     * `null` when `$text` is a YAML mapping (or sequence — any collection,
     * like upstream's `typeof value === "object"`), else the reason. Custom
     * tags (`!php/const`, Symfony DI tags in GrumPHP configs, GitLab's
     * `!reference`) parse as tagged values; PHP objects are never
     * deserialized, and nothing in the document is evaluated.
     */
    public static function yamlMapError(string $text): ?string
    {
        $parsed = self::parseYaml($text);
        if (!$parsed['ok']) {
            return $parsed['error'];
        }

        return is_array($parsed['value']) ? null : 'document is not a mapping';
    }

    /**
     * `Yaml::parse` with custom tags (`PARSE_CUSTOM_TAGS`; PHP objects are never deserialized), as a total result: the
     * parsed value, or a fixed message that never carries text of the file (`invalid YAML at line N`: Symfony's own
     * message quotes the offending line, which may hold a secret).
     *
     * @return array{ok: true, value: mixed}|array{ok: false, error: string}
     */
    public static function parseYaml(string $text): array
    {
        $refusal = self::chargeYaml($text);
        if ($refusal !== null) {
            return ['ok' => false, 'error' => $refusal];
        }
        try {
            return ['ok' => true, 'value' => Yaml::parse($text, Yaml::PARSE_CUSTOM_TAGS, self::MAX_YAML_NESTING, self::MAX_YAML_ALIASES)];
        } catch (ParseException $e) {
            $message = $e->getMessage();

            return ['ok' => false, 'error' => match (true) {
                str_starts_with($message, 'Maximum number of collection aliases') => 'too many YAML aliases (the limit is ' . self::MAX_YAML_ALIASES . ')',
                // symfony/yaml 7.4.24 and 8.1.12 also cap the nodes the aliases expand to, at the alias limit per byte of the text
                str_starts_with($message, 'Maximum number of nodes expanded by collection aliases') => 'YAML aliases expand to too many nodes (the limit is ' . self::MAX_YAML_ALIASES . ' per byte of the file)',
                $e->getParsedLine() > 0 => "invalid YAML at line {$e->getParsedLine()}",
                default => 'invalid YAML',
            }];
        } catch (Throwable) {
            return ['ok' => false, 'error' => 'invalid YAML'];
        }
    }

    /**
     * The parse of a text is priced before it starts ({@see YamlCost}): a file whose estimated time or memory is over the
     * limit of a file, or that would take the inspection past its aggregate budgets, is refused with a fixed message; the
     * caller reports `unknown`, never a false answer.
     */
    private static function chargeYaml(string $text): ?string
    {
        $profile = YamlCost::profile($text);
        $refusal = YamlCost::refusal($profile);
        if ($refusal !== null) {
            return $refusal;
        }
        $price = YamlCost::price($profile);
        if (self::$seconds + $price['seconds'] > YamlCost::MAX_SECONDS_TOTAL || self::$parsedBytes + $profile['bytes'] > self::MAX_PARSED_BYTES_TOTAL) {
            return YamlCost::TOO_COMPLEX;
        }
        self::$seconds += $price['seconds'];
        self::$parsedBytes += $profile['bytes'];

        return null;
    }
    /**
     * Spend the YAML budget of the inspection, so every later parse is refused as too complex (round 29: once the work meter of the CI files is spent,
     * {@see Context::loadSafeguardContext()}; the files the meter stopped, and the files after them, did not spend the budget round 27 spent on them).
     */
    public static function spendBudget(): void
    {
        self::$parsedBytes = self::MAX_PARSED_BYTES_TOTAL + 1;
    }

    /** Start an inspection with an unspent YAML budget. */
    public static function resetBudget(): void
    {
        self::$seconds = 0.0;
        self::$parsedBytes = 0;
        JsonCost::reset();
    }

    /**
     * Split into physical lines (`text.split("\n")`), dropping a trailing
     * `\r` per line so CRLF files read like LF files.
     *
     * @return list<string>
     */
    public static function lines(string $text): array
    {
        return array_map(
            static fn(string $line): string => str_ends_with($line, "\r") ? substr($line, 0, -1) : $line,
            explode("\n", $text),
        );
    }

    /** `$text` with each invalid UTF-8 sequence replaced by U+FFFD, as Node's utf8 decoder does. */
    public static function scrubbed(string $text): string
    {
        if (mb_check_encoding($text, 'UTF-8')) {
            return $text;
        }
        $previous = mb_substitute_character();
        mb_substitute_character(0xFFFD);
        try {
            return mb_scrub($text, 'UTF-8');
        } finally {
            mb_substitute_character($previous);
        }
    }
}
