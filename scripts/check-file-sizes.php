<?php

declare(strict_types=1);

namespace Trellis\Scripts;

use RuntimeException;

require_once __DIR__ . '/lib/ScriptSupport.php';

/**
 * Port of scripts/check-file-sizes.ts — the per-file line-count guard (L5
 * toolkit ratchet).
 *
 * Walks every PHP file under the configured scan roots (default: `src/`,
 * `scripts/` and `tests/` — upstream's tests were co-located under `src/`;
 * `Fixtures/` and `__golden__/` inputs are skipped) and enforces a budget
 * recorded in `scripts/file-size-budgets.json`:
 *
 *   - Files NOT listed in `budgets` must be ≤ `threshold` lines.
 *   - Files listed in `budgets` must be ≤ their listed budget. The listed
 *     budget is a frozen ceiling (the file's line count at the time it was
 *     grandfathered in) — the ratchet only goes down.
 *
 * To shrink a budget, refactor the file then lower the number (or remove the
 * entry once the file is below `threshold`). To grow past the ceiling:
 * refactor first; do NOT raise the number — that would defeat the guard. This
 * script never auto-edits its own budget; loosening requires an explicit
 * commit by a human.
 *
 * CLI:
 *   php scripts/check-file-sizes.php                     # scan defaults
 *   php scripts/check-file-sizes.php --budget P.json --root src --root scripts
 *
 * @phpstan-type BudgetsFile array{threshold: int, budgets: array<string, int>}
 * @phpstan-type ScanOptions array{repoRoot?: string, budgetsPath?: string, scanRoots?: list<string>, excludePathPrefixes?: list<string>}
 * @phpstan-type Failure array{path: string, lines: int, budget: int, reason: string}
 * @phpstan-type ScanResult array{failures: list<Failure>, staleBudgetEntries: list<string>}
 */
final class CheckFileSizes
{
    public const DEFAULT_REPO_ROOT = __DIR__ . '/..';
    public const DEFAULT_BUDGETS_PATH = __DIR__ . '/file-size-budgets.json';
    public const DEFAULT_SCAN_ROOTS = ['src', 'scripts', 'tests'];
    public const EXCLUDED_SEGMENTS = ['vendor', 'node_modules', '__golden__', 'Fixtures'];

    /**
     * @return BudgetsFile
     * @throws RuntimeException on a malformed budget
     */
    public static function loadBudgets(string $path): array
    {
        $raw = ScriptSupport::readJson($path);
        $threshold = $raw['threshold'] ?? null;
        $budgets = $raw['budgets'] ?? null;
        if (!self::isPositiveInt($threshold)) {
            throw new RuntimeException("{$path}: \"threshold\" must be a positive number");
        }
        if (!ScriptSupport::isJsonObject($budgets)) {
            throw new RuntimeException("{$path}: \"budgets\" must be an object");
        }
        $normalized = [];
        foreach ($budgets as $file => $value) {
            if (!self::isPositiveInt($value)) {
                throw new RuntimeException("{$path}: budgets[\"{$file}\"] must be a positive number");
            }
            $normalized[(string) $file] = $value;
        }

        return ['threshold' => $threshold, 'budgets' => $normalized];
    }

    /** @phpstan-assert-if-true positive-int $value */
    private static function isPositiveInt(mixed $value): bool
    {
        return is_int($value) && $value > 0;
    }

    /** Logical line count: newline count, plus one for a final unterminated line. */
    public static function countLines(string $filePath): int
    {
        $bytes = ScriptSupport::readIfExists($filePath) ?? '';
        if ($bytes === '') {
            return 0;
        }

        return substr_count($bytes, "\n") + (str_ends_with($bytes, "\n") ? 0 : 1);
    }

    /**
     * @param ScanOptions $options
     * @return ScanResult
     */
    public static function scan(array $options = []): array
    {
        $repoRoot = $options['repoRoot'] ?? self::DEFAULT_REPO_ROOT;
        ['threshold' => $threshold, 'budgets' => $budgets] = self::loadBudgets($options['budgetsPath'] ?? self::DEFAULT_BUDGETS_PATH);
        $failures = [];
        $seen = [];

        $files = ScriptSupport::phpFiles(
            $repoRoot,
            $options['scanRoots'] ?? self::DEFAULT_SCAN_ROOTS,
            self::EXCLUDED_SEGMENTS,
            $options['excludePathPrefixes'] ?? [],
        );
        foreach ($files as $rel => $abs) {
            $seen[$rel] = true;
            $failure = self::sizeFailure($rel, self::countLines($abs), $budgets[$rel] ?? null, $threshold);
            if ($failure !== null) {
                $failures[] = $failure;
            }
        }

        $stale = array_values(array_filter(array_map(strval(...), array_keys($budgets)), static fn(string $p): bool => !isset($seen[$p])));

        return ['failures' => $failures, 'staleBudgetEntries' => $stale];
    }

    /**
     * The failure of a file over its frozen budget (when listed) or over the
     * default threshold (when not), or null.
     *
     * @return Failure|null
     */
    private static function sizeFailure(string $rel, int $lines, ?int $explicit, int $threshold): ?array
    {
        if ($explicit !== null && $lines > $explicit) {
            return ['path' => $rel, 'lines' => $lines, 'budget' => $explicit,
                'reason' => "exceeds frozen budget ({$lines} > {$explicit}); refactor instead of raising the budget"];
        }
        if ($explicit === null && $lines > $threshold) {
            return ['path' => $rel, 'lines' => $lines, 'budget' => $threshold,
                'reason' => "exceeds default threshold ({$lines} > {$threshold}); split the file or add a justified entry to the budget JSON"];
        }

        return null;
    }

    /** @param list<string> $argv */
    public static function main(array $argv): int
    {
        /** @var ScanOptions $options */
        $options = ScriptSupport::scanOptions($argv, 'budgetsPath');
        ['failures' => $failures, 'staleBudgetEntries' => $stale] = self::scan($options);

        return ScriptSupport::ratchetVerdict(
            ['file-size budget has entries for files that no longer exist:', $stale, 'Remove these entries to keep the budget honest.'],
            [
                'File-size guard failed:',
                array_map(static fn(array $f): string => "{$f['path']}: {$f['reason']}", $failures),
                'Tip: the ratchet only goes down. Refactor large files into smaller modules rather than raising their budget.',
            ],
            'File-size guard ok.',
        );
    }
}

if (ScriptSupport::isMain(__FILE__)) {
    exit(CheckFileSizes::main(ScriptSupport::argv()));
}
