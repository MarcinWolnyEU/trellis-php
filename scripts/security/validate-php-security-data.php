<?php

declare(strict_types=1);

namespace Trellis\Scripts;

use JsonException;
use RuntimeException;
use stdClass;
use Trellis\PhpSecurity\Database;
use Trellis\PhpSecurity\Version;

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../lib/ScriptSupport.php';
require_once __DIR__ . '/lib/JsonSchema.php';
require_once __DIR__ . '/lib/JsonSchemaScope.php';

/**
 * `check:security-data` — validates the committed PHP security datasets
 * `src/PhpSecurity/data/php-cves.json` and `php-lifetimes.json` (no upstream
 * peer; wired into scripts/check-all.php as a conditional gate).
 *
 * Two layers: the JSON Schemas in scripts/security/data/ (structure, formats,
 * enums — via {@see JsonSchema}), then the cross-field rules a schema cannot
 * express: unique ids, `count`/`latestPublished` consistency, newest-first
 * ordering, per-branch bounds that belong to their branch and are satisfiable,
 * the schema's `type` enum staying equal to `Database::TYPES`, and ordered,
 * ascending lifetimes.
 *
 * Failures print as `✗ <file> <pointer>: <message>` (the signature check-all
 * extracts) and exit 1.
 *
 * CLI: php scripts/security/validate-php-security-data.php [--data DIR] [--schemas DIR]
 */
final class ValidatePhpSecurityData
{
    /**
     * Validate both datasets.
     *
     * @return list<string> violations, prefixed with the file they belong to
     */
    public static function validate(string $dataDir, string $schemaDir): array
    {
        $errors = [];
        foreach (['php-cves', 'php-lifetimes'] as $name) {
            $file = "{$name}.json";
            [$data, $problems] = self::load("{$dataDir}/{$file}", "{$schemaDir}/{$name}.schema.json");
            foreach ($problems as $problem) {
                $errors[] = "{$file} {$problem}";
            }
            if ($problems === []) {
                $semantic = $name === 'php-cves' ? self::cveRules($data) : self::lifetimeRules($data);
                foreach ($semantic as $problem) {
                    $errors[] = "{$file} {$problem}";
                }
            }
        }

        return [...$errors, ...self::vocabularyRules("{$schemaDir}/php-cves.schema.json")];
    }

    /**
     * Schema-validate one file; returns its decoded (assoc) data plus problems.
     *
     * @return array{array<string, mixed>, list<string>}
     */
    private static function load(string $dataPath, string $schemaPath): array
    {
        try {
            $text = self::read($dataPath);
            $schema = json_decode(self::read($schemaPath), false, 512, JSON_THROW_ON_ERROR);
            $instance = json_decode($text, false, 512, JSON_THROW_ON_ERROR);
            $assoc = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException|RuntimeException $error) {
            return [[], ['/: ' . $error->getMessage()]];
        }
        if (!$schema instanceof stdClass || !is_array($assoc)) {
            return [[], ['/: expected a JSON object']];
        }

        return [$assoc, JsonSchema::validate($instance, $schema)];
    }

    /**
     * @param array<string, mixed> $data
     * @return list<string>
     */
    private static function cveRules(array $data): array
    {
        /** @var list<array<string, mixed>> $entries */
        $entries = $data['entries'];
        $errors = [];
        if ($data['count'] !== count($entries)) {
            $errors[] = "/count: is {$data['count']} but there are " . count($entries) . ' entries';
        }
        if (($entries[0]['published'] ?? null) !== $data['latestPublished']) {
            $errors[] = '/latestPublished: must equal the published date of the first (newest) entry';
        }
        $seen = [];
        $previous = null;
        foreach ($entries as $index => $entry) {
            $id = (string) ($entry['cve'] ?? $entry['ghsa']);
            array_push($errors, ...self::duplicateIdRules($index, $entry, $seen));
            $order = [$entry['published'], $id];
            if (self::isOutOfOrder($previous, $order)) {
                $errors[] = "/entries/{$index}: {$id} is out of order (newest first, then by id)";
            }
            $previous = $order;
            array_push($errors, ...self::rangeRules($index, $id, $entry['affected']));
        }

        return $errors;
    }

    /**
     * An entry's CVE and GHSA ids must not repeat an id seen earlier.
     *
     * @param array<string, mixed> $entry
     * @param array<array-key, true> $seen ids met so far (this entry's are added)
     * @return list<string>
     */
    private static function duplicateIdRules(int|string $index, array $entry, array &$seen): array
    {
        $errors = [];
        foreach (['cve', 'ghsa'] as $key) {
            if (!isset($entry[$key])) {
                continue;
            }
            if (isset($seen[$entry[$key]])) {
                $errors[] = "/entries/{$index}: duplicate {$key} {$entry[$key]}";
            }
            $seen[$entry[$key]] = true;
        }

        return $errors;
    }

    /**
     * Entries run newest first, then by id: `$order` (published, id) must not
     * be newer than the entry before it, nor tie with it on a smaller id.
     *
     * @param array{mixed, string}|null $previous
     * @param array{mixed, string} $order
     */
    private static function isOutOfOrder(?array $previous, array $order): bool
    {
        return $previous !== null && ($previous[0] < $order[0] || ($previous[0] === $order[0] && strcmp($previous[1], $order[1]) > 0));
    }

    /**
     * @param array<string, list<array<string, string>>> $affected
     * @return list<string>
     */
    private static function rangeRules(int|string $index, string $id, array $affected): array
    {
        $errors = [];
        foreach ($affected as $minor => $ranges) {
            foreach ($ranges as $position => $range) {
                array_push($errors, ...self::oneRangeRules("/entries/{$index}/affected/{$minor}/{$position}", (string) $minor, $id, $range));
            }
        }

        return $errors;
    }

    /**
     * One range's bounds must belong to its branch, be satisfiable, and not
     * combine `=` with another operator.
     *
     * @param array<string, string> $range
     * @return list<string>
     */
    private static function oneRangeRules(string $where, string $minor, string $id, array $range): array
    {
        $errors = [];
        foreach ($range as $operator => $version) {
            if (Version::minor($version) !== $minor) {
                $errors[] = "{$where}: {$operator} {$version} ({$id}) is outside branch {$minor}";
            }
        }
        $empty = self::emptyRangeBounds($range);
        if ($empty !== null) {
            $errors[] = "{$where}: lower bound {$empty[0]} is not below upper bound {$empty[1]} ({$id}) — the range matches nothing";
        }
        if (isset($range['=']) && count($range) > 1) {
            $errors[] = "{$where}: `=` cannot be combined with other operators ({$id})";
        }

        return $errors;
    }

    /**
     * The lower and upper bound of a range that matches nothing (the lower
     * bound is not below the upper one), or null. `>= v, <= v` matches `v`.
     *
     * @param array<string, string> $range
     * @return array{string, string}|null
     */
    private static function emptyRangeBounds(array $range): ?array
    {
        $lower = $range['>='] ?? $range['>'] ?? null;
        $upper = $range['<='] ?? $range['<'] ?? null;
        if ($lower === null || $upper === null || Version::compare($lower, $upper) < 0) {
            return null;
        }

        return isset($range['>='], $range['<=']) && $lower === $upper ? null : [$lower, $upper];
    }

    /**
     * @param array<string, mixed> $data
     * @return list<string>
     */
    private static function lifetimeRules(array $data): array
    {
        /** @var array<string, array<string, string>> $versions */
        $versions = $data['versions'];
        $errors = [];
        $branches = array_keys($versions);
        $sorted = $branches;
        usort($sorted, static fn(string $a, string $b): int => Version::compare($a, $b));
        if ($branches !== $sorted) {
            $errors[] = '/versions: branches must be sorted ascending by version';
        }
        foreach ($versions as $branch => $life) {
            if ($life['initialRelease'] >= $life['activeSupport']) {
                $errors[] = "/versions/{$branch}: activeSupport must come after initialRelease";
            }
            if ($life['activeSupport'] > $life['eol']) {
                $errors[] = "/versions/{$branch}: eol must not come before activeSupport";
            }
        }

        return $errors;
    }

    /**
     * The schema's `type` enum is a copy of the code's vocabulary: keep them equal.
     *
     * @return list<string>
     */
    private static function vocabularyRules(string $schemaPath): array
    {
        try {
            $schema = json_decode(self::read($schemaPath), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException|RuntimeException) {
            return []; // already reported by load()
        }
        $enum = $schema['$defs']['entry']['properties']['type']['enum'] ?? [];

        return $enum === Database::TYPES
            ? []
            : ['php-cves.schema.json /$defs/entry/properties/type/enum: must equal Trellis\PhpSecurity\Database::TYPES (' . implode(', ', Database::TYPES) . ')'];
    }

    private static function read(string $path): string
    {
        $text = is_file($path) ? file_get_contents($path) : false;
        if ($text === false) {
            throw new RuntimeException("cannot read {$path}");
        }

        return $text;
    }

    /** @param list<string> $argv */
    public static function main(array $argv): int
    {
        $args = ScriptSupport::parseArgs($argv, ['--data' => 'value', '--schemas' => 'value']);
        $root = dirname(__DIR__, 2);
        $errors = self::validate(
            ScriptSupport::value($args, '--data') ?? "{$root}/src/PhpSecurity/data",
            ScriptSupport::value($args, '--schemas') ?? "{$root}/scripts/security/data",
        );
        if ($errors === []) {
            fwrite(STDOUT, "✓ PHP security data: php-cves.json and php-lifetimes.json match their schemas and cross-field rules.\n");

            return 0;
        }
        foreach ($errors as $error) {
            fwrite(STDERR, "✗ {$error}\n");
        }
        fwrite(STDERR, sprintf("\n%d violation(s). Fix the data (or re-run `composer data:php`), or the schema in scripts/security/data/.\n", count($errors)));

        return 1;
    }
}

if (ScriptSupport::isMain(__FILE__)) {
    exit(ValidatePhpSecurityData::main(ScriptSupport::argv()));
}
