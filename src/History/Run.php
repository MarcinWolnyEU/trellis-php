<?php

declare(strict_types=1);

namespace Trellis\History;

use Trellis\Store\Store;
use Trellis\Store\StoreError;

/**
 * Port of src/history/run.ts — the history service (SPEC §13.1): the
 * store-lifecycle-wrapped dashboard entrypoint the CLI and SDK both fold.
 * {@see Dashboard::buildHistory()} is the pure projection over an open store;
 * {@see self::buildReport()} adds the open/close wiring. The SDK's `report()`
 * is a direct call to it.
 *
 * `ReportRunOptions` = `HistoryOptions` (`{repo?, since?}`) plus `db?`: the
 * SQLite history path; defaults to `$TRELLIS_DB` or
 * `~/.trellis-php/trellis.db` ({@see Store::resolveDbPath()}).
 */
final class Run
{
    /**
     * Open the central store and project the run-history dashboard for the
     * queried scope (SPEC §11). `repo` narrows to one target; `since` floors
     * the run window.
     *
     * @param array{db?: string, repo?: string, since?: string} $opts
     * @return array<string, mixed> a `HistoryReport`
     * @throws StoreError when ext-pdo_sqlite is unavailable
     */
    public static function buildReport(array $opts = []): array
    {
        $store = Store::openStore($opts['db'] ?? null);
        try {
            $query = [];
            if (($opts['repo'] ?? '') !== '') {
                $query['repo'] = $opts['repo'];
            }
            if (($opts['since'] ?? '') !== '') {
                $query['since'] = $opts['since'];
            }

            return Dashboard::buildHistory($store, $query);
        } finally {
            $store->close();
        }
    }
}
