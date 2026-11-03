<?php

declare(strict_types=1);

namespace Trellis\Store;

use LogicException;
use PDO;
use Trellis\Support\Path;

/**
 * Port of src/store/store.ts — the central SQLite audit history, opened only
 * on explicit request.
 *
 * A {@see Store} is upstream's `Store` (the typed {@see AuditStore}
 * operations plus `close()`): it owns the PDO SQLite handle and delegates the
 * history operations to the {@see AuditStore} built over it. Callers must
 * {@see self::close()} when done.
 *
 * Location (conventions §6.8): an explicit path wins, then the `TRELLIS_DB`
 * environment variable (upstream's name), else the default
 * `~/.trellis-php/trellis.db` (`HOME`, else `USERPROFILE`). The in-memory
 * sentinel `:memory:` passes through untouched. Central by construction —
 * the default never lands in an audited repo.
 *
 * `ext-pdo_sqlite` is required only here: opening a store without it is an
 * operational {@see StoreError} with an actionable message, so a run without
 * `--history` never needs the extension.
 */
final class Store
{
    /** The environment variable overriding the default database path (upstream's name). */
    public const DB_ENV = 'TRELLIS_DB';

    /** The default database location below the home directory. */
    public const DEFAULT_DIR = '.trellis-php';

    public const DEFAULT_FILE = 'trellis.db';

    private const IN_MEMORY = ':memory:';

    private ?PDO $db;

    private ?AuditStore $audit;

    private function __construct(PDO $db)
    {
        $this->db = $db;
        $this->audit = AuditStore::auditStore($this->db);
    }

    /**
     * Resolve the DB path: an explicit argument wins, then `TRELLIS_DB`
     * (trimmed), else the default `~/.trellis-php/trellis.db`. An explicit
     * empty string selects the default (upstream `explicit ?? env` then a
     * truthiness check). The in-memory sentinel passes through untouched.
     *
     * @throws StoreError when the default is needed and no home directory is known
     */
    public static function resolveDbPath(?string $explicit = null): string
    {
        $env = getenv(self::DB_ENV);
        $pick = $explicit ?? ($env === false ? null : trim($env));
        if ($pick !== null && $pick !== '') {
            return $pick;
        }

        return Path::join(self::homeDir(), self::DEFAULT_DIR, self::DEFAULT_FILE);
    }

    /** The home directory: `HOME`, else `USERPROFILE` (conventions §6.8). */
    private static function homeDir(): string
    {
        foreach (['HOME', 'USERPROFILE'] as $name) {
            $value = getenv($name);
            if ($value !== false && trim($value) !== '') {
                return Path::toPosix($value);
            }
        }

        throw new StoreError(
            'cannot locate the default history database: neither HOME nor USERPROFILE is set — '
                . 'set one of them, or point ' . self::DB_ENV . ' (or --db) at the database file',
        );
    }

    /**
     * Fail with an actionable operational error unless PDO's SQLite driver is
     * available. `$availableDrivers` defaults to the runtime's
     * `PDO::getAvailableDrivers()` (injectable for tests).
     *
     * @param list<string>|null $availableDrivers
     * @throws StoreError
     */
    public static function assertSqliteAvailable(?array $availableDrivers = null): void
    {
        $drivers = $availableDrivers ?? (class_exists(PDO::class) ? PDO::getAvailableDrivers() : []);
        if (in_array('sqlite', $drivers, true)) {
            return;
        }

        throw new StoreError(
            'run history needs the PHP pdo_sqlite extension (ext-pdo_sqlite), which is not enabled in this PHP runtime: '
                . 'enable "extension=pdo_sqlite" (and "extension=pdo") in the php.ini that `php --ini` reports, '
                . 'or run without --history',
        );
    }

    /**
     * Open the central store at `$dbPath` (resolved via
     * {@see self::resolveDbPath()}), creating parent directories and running
     * pending migrations. Callers must {@see self::close()} when done.
     *
     * @throws StoreError when ext-pdo_sqlite is missing or the location cannot be resolved/created
     */
    public static function openStore(?string $dbPath = null): self
    {
        self::assertSqliteAvailable();
        $path = self::resolveDbPath($dbPath);
        if ($path !== self::IN_MEMORY) {
            $dir = Path::dirname($path);
            if (!is_dir($dir)) {
                set_error_handler(static fn(): bool => true);
                try {
                    $created = mkdir($dir, 0700, true); // the history holds full reports: owner-only
                } finally {
                    restore_error_handler();
                }
                if (!$created && !is_dir($dir)) {
                    throw new StoreError("cannot create the history database directory {$dir}");
                }
            }
        }

        $db = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('PRAGMA foreign_keys = ON;');
        Migrate::migrate($db);

        return new self($db);
    }

    /** Release the database handle; the store is unusable afterwards. */
    public function close(): void
    {
        $this->audit = null;
        $this->db = null;
    }

    private function audit(): AuditStore
    {
        return $this->audit ?? throw new LogicException('the history store is closed');
    }

    /**
     * @param array<string, mixed> $report
     * @see AuditStore::insertAuditRun()
     */
    public function insertAuditRun(array $report): int
    {
        return $this->audit()->insertAuditRun($report);
    }

    /**
     * @return array<string, mixed>|null
     * @see AuditStore::latestAuditRun()
     */
    public function latestAuditRun(string $identity): ?array
    {
        return $this->audit()->latestAuditRun($identity);
    }

    /**
     * @return list<array<string, mixed>>
     * @see AuditStore::auditRuns()
     */
    public function auditRuns(string $identity, ?string $since = null): array
    {
        return $this->audit()->auditRuns($identity, $since);
    }

    /**
     * @param array<string, mixed> $reference
     * @return list<array<string, mixed>>
     * @see AuditStore::compatibleAuditRuns()
     */
    public function compatibleAuditRuns(string $identity, array $reference, ?string $since = null): array
    {
        return $this->audit()->compatibleAuditRuns($identity, $reference, $since);
    }

    /**
     * @param array<string, mixed> $reference
     * @return array<string, mixed>|null
     * @see AuditStore::latestCompatibleRun()
     */
    public function latestCompatibleRun(string $identity, array $reference): ?array
    {
        return $this->audit()->latestCompatibleRun($identity, $reference);
    }

    /**
     * @param array<string, mixed> $reference
     * @return list<array{auditedAt: string, index: int|float, partial: bool, completeness: string}>
     * @see AuditStore::sloppinessTrend()
     */
    public function sloppinessTrend(string $identity, array $reference, ?string $since = null): array
    {
        return $this->audit()->sloppinessTrend($identity, $reference, $since);
    }

    /**
     * @return list<string>
     * @see AuditStore::auditRepos()
     */
    public function auditRepos(): array
    {
        return $this->audit()->auditRepos();
    }
}
