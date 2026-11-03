<?php

declare(strict_types=1);

namespace Trellis\PhpSecurity;

use RuntimeException;
use Trellis\Support\Json;

/**
 * Loader for the two bundled, committed PHP security datasets (no upstream
 * peer). Both files are regenerated offline-first by
 * `composer data:php` (scripts/security/update-php-cve-db.php and
 * scripts/security/update-php-lifetimes.php); an audit only ever reads them, so it
 * stays network-free and deterministic for a given file pair.
 *
 * @phpstan-type Range array<string, string>
 * @phpstan-type CveEntry array{ghsa?: string, cve?: string, affected: array<string, list<Range>>, severity?: int|float, severityRating?: string, name: string, commonName?: string, type?: string, classification?: string, published: string, url?: string}
 * @phpstan-type Lifetime array{initialRelease: string, activeSupport: string, eol: string}
 */
final class Database
{
    public const SCHEMA_VERSION = 1;

    /** The closed vocabulary of an entry's `type` (curated values are validated against it). */
    public const TYPES = [
        'RCE',
        'DoS',
        'Memory Leak',
        'Memory Corruption',
        'Privilege Escalation',
        'Information Disclosure',
        'SQL Injection',
        'XSS',
        'Security Bypass',
    ];

    /** Absolute path of the bundled CVE database. */
    public static function cvePath(): string
    {
        return __DIR__ . '/data/php-cves.json';
    }

    /** Absolute path of the bundled version-lifetime database. */
    public static function lifetimePath(): string
    {
        return __DIR__ . '/data/php-lifetimes.json';
    }

    /**
     * The CVE entries, newest first as stored.
     *
     * @return list<CveEntry>
     */
    public static function cves(?string $path = null): array
    {
        /** @var list<CveEntry> */
        return self::load($path ?? self::cvePath(), 'entries');
    }

    /**
     * Per-branch lifetimes keyed by `major.minor`, oldest first as stored.
     *
     * @return array<string, Lifetime>
     */
    public static function lifetimes(?string $path = null): array
    {
        /** @var array<string, Lifetime> */
        return self::load($path ?? self::lifetimePath(), 'versions');
    }

    /** @return array<mixed> */
    private static function load(string $path, string $key): array
    {
        $text = is_file($path) ? file_get_contents($path) : false;
        if ($text === false) {
            throw new RuntimeException("PHP security database not found: {$path}");
        }
        $data = Json::decode($text);
        if (!is_array($data) || ($data['schemaVersion'] ?? null) !== self::SCHEMA_VERSION || !is_array($data[$key] ?? null)) {
            throw new RuntimeException("PHP security database {$path} is not a schemaVersion " . self::SCHEMA_VERSION . " file with `{$key}`");
        }

        return $data[$key];
    }
}
