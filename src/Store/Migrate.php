<?php

declare(strict_types=1);

namespace Trellis\Store;

use PDO;
use Throwable;

/**
 * Port of src/store/migrate.ts — the migration runner (SPEC §10). Applies the
 * sequential, append-only `.sql` files under `migrations/` to a PDO SQLite
 * database, gating on `PRAGMA user_version` so {@see Store::openStore()} can
 * migrate-on-open idempotently. Each filename leads with its version
 * (`0002-audit-runs.sql` → 2); only files newer than the DB's recorded
 * `user_version` run, all inside one transaction, after which `user_version`
 * is advanced to the highest applied version. Re-opening an up-to-date DB is
 * a no-op.
 */
final class Migrate
{
    /** Absolute path to the bundled migrations directory, resolved off this file. */
    private const MIGRATIONS_DIR = __DIR__ . '/migrations';

    /**
     * Load every `migrations/*.sql`, parsing the leading integer of each
     * filename as its version.
     *
     * @return list<array{version: int, name: string, sql: string}>
     */
    private static function loadMigrations(): array
    {
        $files = array_values(array_filter(
            scandir(self::MIGRATIONS_DIR) ?: [],
            static fn(string $name): bool => str_ends_with($name, '.sql'),
        ));
        usort($files, strcmp(...));
        $migrations = [];
        foreach ($files as $name) {
            // `Number.parseInt(name, 10)`: the leading decimal integer, else NaN.
            $version = preg_match('/^\s*[+-]?\d+/', $name, $m) === 1 ? (int) $m[0] : 0;
            if ($version <= 0) {
                throw new MigrationError("migration filename must start with a positive integer: {$name}");
            }
            $sql = file_get_contents(self::MIGRATIONS_DIR . '/' . $name);
            if ($sql === false) {
                throw new MigrationError("cannot read migration: {$name}");
            }
            $migrations[] = ['version' => $version, 'name' => $name, 'sql' => $sql];
        }
        for ($i = 1; $i < count($migrations); $i++) {
            $prev = $migrations[$i - 1];
            $cur = $migrations[$i];
            if ($cur['version'] <= $prev['version']) {
                throw new MigrationError(
                    "migration versions must be strictly increasing: {$prev['name']} → {$cur['name']}",
                );
            }
        }

        return $migrations;
    }

    /** Read the DB's current schema version (`PRAGMA user_version`), `0` on a fresh DB. */
    private static function currentVersion(PDO $db): int
    {
        $statement = $db->query('PRAGMA user_version');
        $value = $statement === false ? false : $statement->fetchColumn();
        if ($statement !== false) {
            $statement->closeCursor();
        }

        return $value === false ? 0 : (int) $value;
    }

    /**
     * Apply all migrations newer than the DB's `user_version`, in order, inside
     * one transaction; advance `user_version` to the highest applied.
     * Idempotent: a no-op when the DB is already current. A failing migration
     * rolls the whole batch back and rethrows the driver error.
     */
    public static function migrate(PDO $db): void
    {
        $migrations = self::loadMigrations();
        $from = self::currentVersion($db);
        $pending = array_values(array_filter(
            $migrations,
            static fn(array $migration): bool => $migration['version'] > $from,
        ));
        if ($pending === []) {
            return;
        }

        $db->beginTransaction();
        try {
            $applied = $from;
            foreach ($pending as $migration) {
                $db->exec($migration['sql']);
                $applied = $migration['version'];
            }
            // user_version takes a literal, not a bound parameter; `$applied` is a
            // validated integer derived from filenames, so interpolation is safe.
            $db->exec("PRAGMA user_version = {$applied}");
            $db->commit();
        } catch (Throwable $error) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }

            throw $error;
        }
    }
}
