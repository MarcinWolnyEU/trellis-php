<?php

declare(strict_types=1);

namespace Trellis\Analysis;

use Trellis\Contract\Coverage;
use Trellis\Contract\Version;
use Trellis\Syntax\SyntaxInventory;

/**
 * Port of src/analysis/provenance.ts — provenance assembly for native
 * analyzer runs (SPEC §16.2, trellis-cb51).
 *
 * The wrappers in {@see Native} use these helpers to wrap trellis-php's
 * existing analyzers in the step-2 typed interfaces: the **analysis
 * identity** (what the analysis consumed — the measured source selection with
 * content fingerprints, the pinned shared parser, the trellis-owned options)
 * and the **observed coverage** (what it actually analyzed — asserted from its
 * own evidence, never inferred).
 *
 * Documented state mapping (the §16.2 provider states, kept strictly separate
 * from the native §3.3 metric states): a native analyzer is a pure pass over
 * the one shared syntax inventory, so it always processes exactly its
 * selection — `complete`, with observed coverage asserting that selection.
 * When any selected file produced parse diagnostics, the run is `incomplete`
 * with those diagnostics recorded as its coverage gap; every other native
 * degradation (unresolved references, duplication budget exhaustion) stays
 * where the native contract already carries it — the metric states inside the
 * same result, which the wrapper never alters.
 *
 * Fingerprints are computed from the shared parse's own text — no re-read, no
 * extra parse (§13 one shared parse). ASTs and internal caches never enter the
 * identity, coverage, or evidence (AC2).
 *
 * Parser identity (PHP): the engine is `trellis.php-parser` and the version is
 * the installed nikic/php-parser version ({@see \Trellis\Syntax\Parse::parserVersion()}),
 * because the contract's version field is a plain SemVer (upstream records
 * `ts.version` there). The PHP grammar the shared parser targets (the host
 * `major.minor`, conventions §6.2) is recorded in the analysis options as
 * {@see self::PHP_VERSION_OPTION}, so a parse under a different grammar is a
 * different analysis identity, as a different `ts.version` is upstream.
 */
final class Provenance
{
    /** The source sets the scored analyzers measure (SPEC §3.1 — separately). */
    public const MEASURED_SOURCE_SETS = ['production', 'test'];

    /** Every source set the shared inventory classifies files into. */
    public const ALL_SOURCE_SETS = Coverage::SOURCE_SETS;

    /** The shared-parse engine identity every native analysis records (§16.2). */
    public const SHARED_PARSE_ENGINE = 'trellis.php-parser';

    /** Analysis option recording the PHP grammar (`major.minor`) the shared parse targeted. */
    public const PHP_VERSION_OPTION = 'php-version';

    /**
     * The native provider identity of one analyzer: kind `native`, the
     * trellis-php analyzer version pinned as both tool and adapter version, and
     * the exact mode/option set supplied.
     *
     * @param array<string, string|int|float|bool> $options
     * @return array{kind: string, id: string, toolVersion: string, adapterVersion: string, mode: string, options: array<string, string|int|float|bool>}
     */
    public static function nativeAnalyzerIdentity(string $id, string $mode, array $options = []): array
    {
        return [
            'kind' => 'native',
            'id' => $id,
            'toolVersion' => Version::ANALYZER_VERSION,
            'adapterVersion' => Version::ANALYZER_VERSION,
            'mode' => $mode,
            'options' => $options,
        ];
    }

    /**
     * The sha-256 content fingerprint of one file's exact text (the evidence
     * unit, §16.2). PHP hashes the file's exact bytes as read by the shared
     * parse.
     */
    public static function contentFingerprint(string $text): string
    {
        return hash('sha256', $text);
    }

    /**
     * Build one analyzer's measured scope over `$sourceSets`: the selection
     * (the sets' files with content fingerprints, sorted) and the coverage a
     * native pass over that selection observes. Files come from the shared
     * inventory in its sorted order; diagnostics of the selected files are the
     * run's coverage gap (the documented state mapping above).
     *
     * @param list<string> $sourceSets
     */
    public static function nativeScope(SyntaxInventory $inventory, array $sourceSets): NativeScope
    {
        $sets = array_flip($sourceSets);
        $files = array_values(array_filter(
            $inventory->files,
            static fn($file): bool => isset($sets[$file->sourceSet]),
        ));
        $diagnostics = [];
        $bySourceSet = [];
        $diagnosticFiles = [];
        $selected = [];
        foreach ($files as $file) {
            foreach ($file->diagnostics as $diagnostic) {
                $diagnostics[] = ['path' => $file->path, 'message' => $diagnostic['message']];
            }
            $bySourceSet[$file->sourceSet] = ($bySourceSet[$file->sourceSet] ?? 0) + 1;
            if ($file->diagnostics !== []) {
                $diagnosticFiles[$file->path] = true;
            }
            $selected[] = ['path' => $file->path, 'fingerprint' => self::contentFingerprint($file->sourceFile->text)];
        }
        usort($selected, static fn(array $a, array $b): int => strcmp($a['path'], $b['path']) < 0 ? -1 : 1);
        $sortedSets = array_values($sourceSets);
        usort($sortedSets, strcmp(...));
        $selection = ['sourceSets' => $sortedSets, 'files' => $selected];

        $observedCoverage = [
            'analyzedFiles' => array_map(static fn(array $file): string => $file['path'], $selected),
            'bySourceSet' => $bySourceSet,
            'diagnostics' => $diagnostics,
            'unsupported' => [],
        ];
        $outcome = $diagnostics === []
            ? ['state' => 'complete', 'observedCoverage' => $observedCoverage]
            : [
                'state' => 'incomplete',
                'reason' => count($diagnosticFiles)
                    . ' selected file(s) produced parse diagnostics; metric values are partial',
                'observedCoverage' => $observedCoverage,
            ];

        return new NativeScope($selection, $outcome);
    }

    /**
     * The analysis identity of a native run: selection, shared parser, options.
     * `$parserVersion` is the shared parse's nikic/php-parser version
     * ({@see SyntaxInventory::$parserVersion}); `$phpVersion` (the grammar the
     * parse targeted, {@see SyntaxInventory::$phpVersion}) is appended to the
     * trellis-owned options as {@see self::PHP_VERSION_OPTION} (insertion order
     * is kept, as upstream; measurement identity canonicalizes key order).
     *
     * @param array<string, string|int|float|bool> $options
     * @return array{selection: array{sourceSets: list<string>, files: list<array{path: string, fingerprint: string}>}, parser: array{engine: string, version: string}, options: array<string, string|int|float|bool>}
     */
    public static function nativeAnalysisIdentity(
        NativeScope $scope,
        string $parserVersion,
        string $phpVersion,
        array $options = [],
    ): array {
        return [
            'selection' => $scope->selection,
            'parser' => ['engine' => self::SHARED_PARSE_ENGINE, 'version' => self::semver($parserVersion)],
            'options' => [...$options, self::PHP_VERSION_OPTION => $phpVersion],
        ];
    }

    /**
     * The parser version as a contract SemVer: the installed version as-is when
     * it is one, else `0.0.0-unknown` (Composer metadata absent) — an honest
     * marker instead of a report the contract would reject.
     */
    private static function semver(string $version): string
    {
        return preg_match('/^\d+\.\d+\.\d+(?:-[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?$/D', $version) === 1
            ? $version
            : '0.0.0-unknown';
    }
}
