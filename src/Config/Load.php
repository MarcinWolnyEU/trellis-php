<?php

declare(strict_types=1);

namespace Trellis\Config;

use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;
use Trellis\Contract\Config;
use Trellis\Contract\Schema\Issues;
use Trellis\Support\Containment;
use Trellis\Support\Path;

/**
 * Port of src/config/load.ts — audit configuration loading (SPEC §6.5).
 *
 * Reads the optional declarative `trellis.yaml` at the repo root and validates
 * it against the §6.5 contract ({@see Config::auditConfig()}). A missing file
 * yields the documented defaults; an invalid file is an operational error
 * naming the offending keys. The file is pure data — no executable hooks, no
 * scoring-weight overrides.
 *
 * Hardening (trellis-php, docs/parity/contract.md): the workspace's own
 * `trellis.yaml` is read only when it resolves (through any symlink) inside
 * the root — a stranger's pull request must not point it at a credentials
 * file — and every config file is at most {@see self::MAX_CONFIG_BYTES},
 * parsed with explicit nesting and alias limits, and a YAML error names the
 * line only, never the text of the file.
 *
 * Returned configs are plain arrays in contract key order; empty maps
 * (`source.classify`, `providers`, `policy.budgets`) are PHP `[]` — encode
 * through `Config::auditConfig()->dump()` to print them as `{}`.
 */
final class Load
{
    /** Candidate config filenames at the repo root, in priority order. */
    public const CONFIG_FILENAMES = ['trellis.yaml', 'trellis.yml'];

    /** The largest config file read (256 KiB; a real `trellis.yaml` is a few hundred bytes). */
    public const MAX_CONFIG_BYTES = 262_144;
    /** The nesting a config document may reach (the §6.5 schema nests four levels). */
    public const MAX_YAML_NESTING = 32;
    /** The YAML aliases a config document may use (Symfony's default is 128; a config needs none). */
    public const MAX_YAML_ALIASES = 32;

    /**
     * Load and validate the audit configuration for `$root`. Returns the
     * parsed defaults when no config file exists; throws describing every
     * schema violation when the file exists but is invalid.
     *
     * @return array<string, mixed>
     * @throws ConfigError
     */
    public static function loadAuditConfig(string $root): array
    {
        foreach (self::CONFIG_FILENAMES as $name) {
            $path = Path::join($root, $name);
            if (is_file($path) && !Containment::inside($root, $path)) {
                throw new ConfigError("refusing {$name}: it resolves outside the audited workspace (not read)");
            }
            $text = self::read($path, $name);
            if ($text === null) {
                continue; // absent or unreadable → try the next candidate
            }

            return self::parseConfig($text, $name);
        }

        /** @var array<string, mixed> */
        return Config::auditConfig()->parse([]);
    }

    /**
     * Load and validate an explicit configuration file (the `--config <file>`
     * surface, SPEC §12). Unlike {@see self::loadAuditConfig()} the file must
     * exist and be readable — the operator named it, so an absent file is an
     * operational error, never the defaults.
     *
     * @return array<string, mixed>
     * @throws ConfigError
     */
    public static function loadAuditConfigFile(string $path): array
    {
        $text = self::read($path, $path);
        if ($text === null) {
            $cause = is_file($path) ? 'permission denied' : 'no such file or directory';

            throw new ConfigError("cannot read config file {$path} ({$cause})");
        }

        return self::parseConfig($text, $path);
    }

    /**
     * Validate and default an in-memory audit configuration — the `config`
     * option of the audit/compare services and the SDK, where a PHP caller
     * passes a plain (raw or already parsed) array. Re-parsing a parsed config
     * is idempotent. No upstream peer: TypeScript callers are type-checked.
     *
     * @return array<string, mixed>
     * @throws ConfigError naming `$source` and every schema violation
     */
    public static function parseAuditConfig(mixed $data, string $source = 'config option'): array
    {
        $parsed = Config::auditConfig()->safeParse($data ?? []);
        if ($parsed->error !== null) {
            throw new ConfigError("invalid {$source}: " . Issues::format($parsed->issues()), 0, $parsed->error);
        }

        /** @var array<string, mixed> */
        return $parsed->data;
    }

    /**
     * Parse + validate one config document, naming its source file in any error.
     *
     * @return array<string, mixed>
     */
    private static function parseConfig(string $text, string $name): array
    {
        try {
            $data = Yaml::parse($text, 0, self::MAX_YAML_NESTING, self::MAX_YAML_ALIASES);
        } catch (ParseException $error) {
            // The line number only: Symfony's message quotes the failing text ("near ..."), which must not reach a log.
            $line = $error->getParsedLine();
            $where = $line > 0 ? " at line {$line}" : '';

            throw new ConfigError("invalid {$name}: not a valid YAML document{$where}", 0, $error);
        }

        return self::parseAuditConfig($data, $name);
    }

    /** @throws ConfigError when the file is over {@see self::MAX_CONFIG_BYTES} */
    private static function read(string $path, string $name): ?string
    {
        if (!is_file($path) || !is_readable($path)) {
            return null;
        }
        if ((int) @filesize($path) > self::MAX_CONFIG_BYTES) {
            throw new ConfigError("refusing {$name}: it is larger than " . self::MAX_CONFIG_BYTES . ' bytes (not read)');
        }
        set_error_handler(static fn(): bool => true);
        try {
            $text = file_get_contents($path);
        } finally {
            restore_error_handler();
        }

        return $text === false ? null : $text;
    }
}
