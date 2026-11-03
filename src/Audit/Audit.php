<?php

declare(strict_types=1);

namespace Trellis\Audit;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use LogicException;
use Trellis\Analysis\Native;
use Trellis\Analysis\NativeAnalysisRun;
use Trellis\Analysis\Result;
use Trellis\Config\Load;
use Trellis\Discovery\Inventory as SourceDiscovery;
use Trellis\Discovery\SourceInventory;
use Trellis\Scoring\Sloppiness;
use Trellis\Support\Untrusted;
use Trellis\Syntax\Inventory as SyntaxBuilder;
use Trellis\Syntax\SyntaxInventory;

/**
 * Port of src/audit/audit.ts — the deterministic audit core (SPEC §4,
 * trellis-ef85): one core call that audits a PHP workspace end to end and
 * assembles the §6.4 report:
 *
 *   configure → discover → parse (one shared inventory) → measure (the native
 *   capability registry's measured selection) → safeguards → score (pure,
 *   provisional formula) → assemble report
 *
 * The measure phase consumes the registered native analyzers
 * ({@see Native}) instead of calling the four analyzers inline: the registry
 * owns selection and execution order, {@see self::measureAnalyses()} runs each
 * selected analyzer through its registered wrapper over the one shared parse,
 * and assembly folds whatever the selected execution list produced — no
 * analyzer is hardcoded into the pipeline. The assembled report carries the
 * per-analysis evidence area (§6.6): provenance, status, observed coverage and
 * the declared scoring role per measured analysis, with overall evidence
 * completeness independent from score completeness (§16.2).
 *
 * Invariants (SPEC §8):
 *
 * - **No model, no network, no credentials** — local parsing and arithmetic
 *   only; there is nothing to connect. An explicitly requested optional
 *   provider resolves, in trellis-php phase 1, to located `unsupported`
 *   evidence ({@see Providers}) — nothing is staged or launched.
 * - **No project commands** — the target's scripts are never executed and its
 *   executable configuration is never included.
 * - **No database, zero footprint** — the run writes nothing; persistence and
 *   policy evaluation ({@see Run}) live outside the measurement pass and
 *   consume the returned report.
 * - **No Git required** — dirty worktrees and non-Git directories are
 *   analyzed exactly as they exist on disk.
 *
 * Determinism (SPEC §3.5): same files + same configuration + same
 * analyzer/scoring versions (+ the same parser and PHP grammar) ⇒ equal
 * measurement payload ({@see \Trellis\Contract\Report::measurementPayload()}).
 * The only nondeterministic fields are run metadata (`run.auditedAt`,
 * `run.durationMs`), which are excluded from the payload; `now` exists so
 * callers can pin the timestamp.
 *
 * Partial analysis is honest (SPEC §3.3): parse failures, unresolved
 * references, and resource-budget exhaustion degrade the affected metrics to
 * `incomplete` with reasons — the report's completeness rollup and the
 * `partial` headline flag follow mechanically, and every other analyzer's
 * findings remain fully usable.
 *
 * Options (`AuditCoreOptions`): `config?` (a parsed audit configuration; when
 * absent `trellis.yaml` is loaded from the root), `duplicationBudget?`
 * (`{maxTokens, maxMatchWork}` — a resource knob, never a scoring input),
 * `onProgress?` (`callable(array $event): void`, see {@see Progress}), `now?`
 * (`DateTimeInterface` for `run.auditedAt`). Upstream's `signal` has no peer:
 * PHP runs synchronously and phase 1 launches no provider process to cancel.
 *
 * @phpstan-import-type MeasuredAnalysis from Native
 * @phpstan-import-type MeasuredAnalysisEvidence from Assemble
 */
final class Audit
{
    /**
     * The measured analyzers the audit executes: every analyzer in the native
     * capability registry that declares metrics, in the registry's execution
     * order (prerequisites first). The non-scoring safeguard inspection
     * declares no metrics, so it is never selected here — it runs in its own
     * phase. The selection is derived from registry declarations, never
     * hardcoded: a newly registered measured analyzer joins the execution list
     * (and fails fast in {@see self::measureAnalyses()} until its run is wired).
     *
     * @return list<array{identity: array<string, mixed>, capabilities: list<string>, metrics: list<string>, requires: list<string>}>
     */
    public static function selectedMeasuredAnalyzers(): array
    {
        return array_values(array_filter(
            Native::nativeRegistry()->ordered(),
            static fn(array $analyzer): bool => $analyzer['metrics'] !== [],
        ));
    }

    /**
     * Run every selected measured native analyzer over the shared passes (one
     * discovery, one shared parse — this takes them as inputs and never
     * re-derives them) and return the registered runs in execution order, each
     * carrying the analyzer's unchanged product plus its typed contract
     * result. The graph-dependent cycle analyzer consumes the exact graph run
     * the dependency-graph analyzer produced in the same pass. Emits one
     * `analyzer` event per selected analyzer with `index`/`total` derived from
     * the execution list. Pure over the passes: no I/O, no clock.
     *
     * @param array{duplicationBudget?: array{maxTokens: int, maxMatchWork: int}, onProgress?: callable(array<string, mixed>): void} $options
     * @return list<NativeAnalysisRun<MeasuredAnalysis>>
     */
    public static function measureAnalyses(SourceInventory $source, SyntaxInventory $syntax, array $options = []): array
    {
        $onProgress = $options['onProgress'] ?? null;
        $execution = self::selectedMeasuredAnalyzers();
        $runs = [];
        $graphRun = null;
        foreach ($execution as $index => $analyzer) {
            $id = $analyzer['identity']['id'];
            if ($onProgress !== null) {
                $onProgress([
                    'type' => 'analyzer',
                    'id' => Progress::analyzerProgressId($id),
                    'index' => $index,
                    'total' => count($execution),
                ]);
            }
            switch ($id) {
                case 'trellis.complexity':
                    $runs[] = Native::runComplexityAnalysis($syntax);
                    break;
                case 'trellis.duplication':
                    $runs[] = Native::runDuplicationAnalysis(
                        $syntax,
                        isset($options['duplicationBudget']) ? ['budget' => $options['duplicationBudget']] : [],
                    );
                    break;
                case 'trellis.dependency-graph':
                    $graphRun = Native::runDependencyGraphAnalysis($source, $syntax);
                    $runs[] = $graphRun;
                    break;
                case 'trellis.import-cycles':
                    if ($graphRun === null) {
                        throw new LogicException(
                            'analyzer "trellis.import-cycles" executed before its prerequisite '
                                . '"trellis.dependency-graph" produced a graph',
                        );
                    }
                    $runs[] = Native::runImportCycleAnalysis($graphRun);
                    break;
                default:
                    throw new LogicException("measured analyzer \"{$id}\" has no wired native run");
            }
        }

        return $runs;
    }

    /**
     * Fold the registered runs into the report's evidence contributions: each
     * run's product (the native evidence) plus its contract result (internal
     * products stripped), the scoring role derived from the registry (the
     * analyzers the scoring catalog requires — owners of catalog metric ids
     * plus transitive prerequisites — are the scored inputs; every other
     * measured analyzer is advisory), and the registry-declared metric
     * ownership. Pure over the runs and the registry; throws deterministically
     * when a measured run names no registered analyzer.
     *
     * @param list<NativeAnalysisRun<MeasuredAnalysis>> $runs
     * @return list<MeasuredAnalysisEvidence>
     */
    public static function measuredAnalysisEvidence(array $runs): array
    {
        $scored = array_flip(Native::nativeScoringRequiredIds());
        $registry = Native::nativeRegistry();

        return array_map(static function (NativeAnalysisRun $run) use ($scored, $registry): array {
            $id = $run->result['provider']['id'];
            $analyzer = $registry->get($id);
            if ($analyzer === null) {
                throw new LogicException("measured analysis \"{$id}\" is not registered in the native registry");
            }

            $product = $run->product;
            // Findings and metrics quote the audited source (include specifiers, symbol names, parser messages): valid
            // UTF-8 and bounded before they reach the report, so `json_encode` never refuses it (trellis-php hardening).
            foreach (['findings', 'metrics'] as $key) {
                if (isset($product[$key])) {
                    $product[$key] = Untrusted::textDeep($product[$key]);
                }
            }

            return [
                ...$product,
                'result' => Result::toContractResult($run->result),
                'scoring' => isset($scored[$id]) ? 'scored' : 'advisory',
                'metricIds' => $analyzer['metrics'],
            ];
        }, $runs);
    }

    /**
     * Audit the workspace at `$root` and return its §6.4 report (see the class
     * docblock for the invariants). Throws only on operational errors — an
     * unreadable root or an invalid `trellis.yaml` (`ConfigError`); source-level
     * problems are reported as `incomplete` metrics, never thrown.
     *
     * @param array{config?: array<string, mixed>, duplicationBudget?: array{maxTokens: int, maxMatchWork: int}, onProgress?: callable(array<string, mixed>): void, now?: DateTimeInterface} $options
     * @return array<string, mixed>
     */
    public static function auditWorkspace(string $root, array $options = []): array
    {
        $onProgress = $options['onProgress'] ?? null;
        $emit = static function (array $event) use ($onProgress): void {
            if ($onProgress !== null) {
                $onProgress($event);
            }
        };
        $startedAt = hrtime(true);

        $emit(['type' => 'phase', 'phase' => 'configure']);
        $config = $options['config'] ?? Load::loadAuditConfig($root);

        $emit(['type' => 'phase', 'phase' => 'discover']);
        $source = SourceDiscovery::discoverSourceInventory($root, ['source' => $config['source'] ?? []]);
        $emit([
            'type' => 'source-discovered',
            'files' => count($source->files),
            'packages' => count($source->packages),
            'excluded' => count($source->excluded),
            'unsupported' => $source->unsupported['files'],
        ]);

        $emit(['type' => 'phase', 'phase' => 'parse']);
        $syntax = SyntaxBuilder::buildSyntaxInventory($source);
        $emit([
            'type' => 'syntax-built',
            'files' => count($syntax->files),
            'functions' => $syntax->functionCount,
            'diagnostics' => count($syntax->diagnostics),
        ]);

        $emit(['type' => 'phase', 'phase' => 'measure']);
        $measureOptions = [];
        if (isset($options['duplicationBudget'])) {
            $measureOptions['duplicationBudget'] = $options['duplicationBudget'];
        }
        if ($onProgress !== null) {
            $measureOptions['onProgress'] = $onProgress;
        }
        $runs = self::measureAnalyses($source, $syntax, $measureOptions);
        // The registered runs fold into the report's evidence contributions —
        // product, provenance, scoring role, metric ownership — before assembly.
        $analyses = self::measuredAnalysisEvidence($runs);
        unset($runs);
        $metrics = Assemble::collectMetrics($analyses);
        $findingCount = 0;
        foreach ($analyses as $analysis) {
            $findingCount += count($analysis['findings']);
        }
        $emit(['type' => 'measured', 'metrics' => count($metrics), 'findings' => $findingCount]);

        // The optional provider analyses (§16.4): only an explicitly requested
        // provider yields an entry; the default plan is empty and this call is
        // a no-op, keeping the native report byte-identical.
        $providers = Providers::runProviderAnalyses($root, $source, $config);

        $emit(['type' => 'phase', 'phase' => 'safeguards']);
        $safeguards = Native::runSafeguardInspection($source->root)->product;
        $emit([
            'type' => 'safeguards-inspected',
            'results' => count($safeguards['results']),
            'findings' => count($safeguards['findings']),
        ]);

        $emit(['type' => 'phase', 'phase' => 'score']);
        $scoring = Sloppiness::scoreSloppiness($metrics);
        $emit(['type' => 'scored', 'index' => $scoring['index'], 'partial' => $scoring['partial']]);

        $emit(['type' => 'phase', 'phase' => 'assemble']);
        $measurements = [
            'source' => $source,
            'syntax' => $syntax,
            'analyses' => $analyses,
            'safeguards' => $safeguards,
        ];
        if ($providers !== []) {
            $measurements['providers'] = $providers;
        }

        return Assemble::assembleReport($measurements, $scoring, [
            'auditedAt' => self::isoTimestamp($options['now'] ?? new DateTimeImmutable()),
            'durationMs' => intdiv(hrtime(true) - $startedAt, 1_000_000),
        ]);
    }

    /**
     * `Date.prototype.toISOString()`: UTC, millisecond precision, `Z` suffix.
     */
    private static function isoTimestamp(DateTimeInterface $now): string
    {
        return DateTimeImmutable::createFromInterface($now)
            ->setTimezone(new DateTimeZone('UTC'))
            ->format('Y-m-d\TH:i:s.v\Z');
    }
}
