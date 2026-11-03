<?php

declare(strict_types=1);

/*
 * Port of src/store/store.test.ts — DB path resolution and the migration
 * runner — plus the trellis-php additions of conventions §6.8: the
 * `~/.trellis-php` default (HOME, else USERPROFILE) and the actionable
 * operational error when ext-pdo_sqlite is missing.
 */

use Trellis\Store\Migrate;
use Trellis\Store\Store;
use Trellis\Store\StoreError;
use Trellis\Tests\Support\TempDir;

/** Restore (or clear) an environment variable captured before a test. */
function storeTestRestoreEnv(string $name, string|false $saved): void
{
    putenv($saved === false ? $name : "{$name}={$saved}");
}

/** @return list<string> */
function storeTestTables(PDO $db): array
{
    return $db->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
}

function storeTestUserVersion(PDO $db): int
{
    return (int) $db->query('PRAGMA user_version')->fetchColumn();
}

describe('resolveDbPath', function () {
    beforeEach(function () {
        $this->saved = ['TRELLIS_DB' => getenv('TRELLIS_DB'), 'HOME' => getenv('HOME'), 'USERPROFILE' => getenv('USERPROFILE')];
    });

    afterEach(function () {
        foreach ($this->saved as $name => $value) {
            storeTestRestoreEnv($name, $value);
        }
    });

    test('an explicit argument wins over env and default', function () {
        putenv('TRELLIS_DB=/from/env.db');
        expect(Store::resolveDbPath('/explicit.db'))->toBe('/explicit.db');
    });

    test('falls back to TRELLIS_DB when no argument is given', function () {
        putenv('TRELLIS_DB=/from/env.db');
        expect(Store::resolveDbPath())->toBe('/from/env.db');
    });

    test('trims TRELLIS_DB and ignores a blank value', function () {
        putenv('TRELLIS_DB=  /from/env.db  ');
        expect(Store::resolveDbPath())->toBe('/from/env.db');
        putenv('TRELLIS_DB=   ');
        expect(Store::resolveDbPath())->toEndWith('.trellis-php/trellis.db');
    });

    test('an explicit empty path selects the default, not the env override', function () {
        putenv('TRELLIS_DB=/from/env.db');
        expect(Store::resolveDbPath(''))->toEndWith('.trellis-php/trellis.db');
    });

    test('defaults to a central ~/.trellis-php path, never inside a repo', function () {
        putenv('TRELLIS_DB');
        expect(Store::resolveDbPath())->toContain('.trellis-php/trellis.db');
    });

    test('resolves the home directory from HOME, else USERPROFILE', function () {
        putenv('TRELLIS_DB');
        putenv('HOME=/home/someone');
        expect(Store::resolveDbPath())->toBe('/home/someone/.trellis-php/trellis.db');
        putenv('HOME');
        putenv('USERPROFILE=C:\\Users\\someone');
        expect(Store::resolveDbPath())->toBe('C:/Users/someone/.trellis-php/trellis.db');
        putenv('USERPROFILE');
        expect(fn() => Store::resolveDbPath())->toThrow(StoreError::class, 'neither HOME nor USERPROFILE');
    });

    test('passes the in-memory sentinel through untouched', function () {
        expect(Store::resolveDbPath(':memory:'))->toBe(':memory:');
    });
});

describe('openStore', function () {
    test('fails with an actionable operational error without the pdo_sqlite driver', function () {
        expect(fn() => Store::assertSqliteAvailable(['mysql']))
            ->toThrow(StoreError::class, 'ext-pdo_sqlite');
        try {
            Store::assertSqliteAvailable([]);
        } catch (StoreError $error) {
            expect($error->getMessage())->toContain('extension=pdo_sqlite')
                ->and($error->getMessage())->toContain('--history');
        }
        Store::assertSqliteAvailable(['sqlite']); // no throw
        expect(true)->toBeTrue();
    });

    test('creates parent directories and migrates on open', function () {
        $dir = TempDir::create('trellis-store-open-');
        try {
            $store = Store::openStore("{$dir}/nested/deeper/trellis.db");
            expect($store->auditRepos())->toBe([]);
            $store->close();
            expect(is_file("{$dir}/nested/deeper/trellis.db"))->toBeTrue();
        } finally {
            TempDir::remove($dir);
        }
    });

    test('a closed store refuses further use', function () {
        $store = Store::openStore(':memory:');
        $store->close();
        expect(fn() => $store->auditRepos())->toThrow(LogicException::class, 'closed');
    });
});

describe('migrate', function () {
    test('preserves unrelated records while adding audit history', function () {
        $db = new PDO('sqlite::memory:');
        $db->exec("CREATE TABLE notes (value TEXT); INSERT INTO notes VALUES ('keep'); PRAGMA user_version = 1;");
        Migrate::migrate($db);
        expect($db->query('SELECT value FROM notes')->fetchAll(PDO::FETCH_ASSOC))->toBe([['value' => 'keep']]);
        expect($db->query('SELECT COUNT(*) AS count FROM audit_runs')->fetch(PDO::FETCH_ASSOC))->toBe(['count' => 0]);
    });

    test('is idempotent: a second migrate on the same DB is a no-op', function () {
        $db = new PDO('sqlite::memory:');
        Migrate::migrate($db);
        $after = storeTestUserVersion($db);
        expect($after)->toBeGreaterThan(0);
        // Re-running must not throw (tables already exist) and must leave the version intact.
        Migrate::migrate($db);
        expect(storeTestUserVersion($db))->toBe($after);
    });

    test('creates exactly the SPEC §6.4 tables, including the append-only history', function () {
        $db = new PDO('sqlite::memory:');
        Migrate::migrate($db);
        expect(storeTestTables($db))->toBe(['audit_runs']);
        expect(storeTestUserVersion($db))->toBe(3);
    });
});
