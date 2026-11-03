<?php

declare(strict_types=1);

namespace Trellis\Tests\Report\Fixtures;

use Trellis\Contract\Evidence;
use Trellis\Contract\Report;
use Trellis\Contract\States;
use Trellis\Contract\Version;
use Trellis\Scoring\Sloppiness;
use Trellis\Tests\Contract\Fixtures\ReportFixtures;

/**
 * Contract-level stand-ins for upstream's render fixtures
 * (src/report/audit-fixtures.ts and src/audit/provider-fixtures.ts).
 *
 * Upstream audits five real temp repositories (clean, sloppy, mixed-language,
 * incomplete, function-free) through the deterministic core; that core lands
 * in a later trellis-php wave. Until then these builders describe the PHP
 * analogue of each repository as the measurements the core reports for it:
 * the native metric catalog of upstream's registry (src/analysis/native.ts),
 * the score computed by the real `Trellis\Scoring\Sloppiness`, completeness
 * and evidence rolled up by the contract's own rules — and every report is
 * re-validated through `Report::auditReport()` before a test sees it, so a
 * fixture can never drift from the contract.
 *
 * The provider builders mirror upstream's provider-evidence cases with the
 * PHP port's provider ids (`jscpd`, `deptrac`, `dead-code-detector`,
 * `sonarphp`, conventions §6.7).
 */
final class RenderReports
{
    /** The fixture kinds, in upstream's `FIXTURE_KINDS` order. */
    public const FIXTURE_KINDS = ['clean', 'sloppy', 'mixed-language', 'incomplete', 'function-free'];

    /** The pinned audit timestamp — rendered fixtures are byte-deterministic. */
    public const AUDITED_AT = '2026-01-01T00:00:00.000Z';

    /** Upstream's native registry: analyzer id → mode and the metric ids it owns (sorted). */
    private const NATIVE_ANALYZERS = [
        'trellis.complexity' => ['mode' => 'shared-parse', 'metrics' => [
            'complexity.cc.max.production', 'complexity.cc.max.test',
            'complexity.cc.p50.production', 'complexity.cc.p50.test',
            'complexity.cc.p90.production', 'complexity.cc.p90.test',
            'complexity.functions.production', 'complexity.functions.test',
            'complexity.nesting.max.production', 'complexity.nesting.max.test',
            'erosion.eroded-count.production', 'erosion.eroded-count.test',
            'erosion.eroded-share.production', 'erosion.eroded-share.test',
            'erosion.mass.production', 'erosion.mass.test',
        ]],
        'trellis.dependency-graph' => ['mode' => 'shared-parse', 'metrics' => [
            'graph.edges.external', 'graph.edges.local', 'graph.edges.unresolved', 'graph.files',
        ]],
        'trellis.duplication' => ['mode' => 'shared-parse', 'metrics' => [
            'duplication.density.production', 'duplication.density.test',
            'duplication.duplicated-lines.production', 'duplication.duplicated-lines.test',
            'duplication.groups.production', 'duplication.groups.test',
        ]],
        'trellis.import-cycles' => ['mode' => 'graph', 'metrics' => [
            'import-cycle.density', 'import-cycle.groups', 'import-cycle.modules',
        ]],
    ];

    /** Metric units by id prefix (the PHP metrics package's units). */
    private const UNITS = [
        'complexity.cc.' => 'cc',
        'complexity.functions.' => 'count',
        'complexity.nesting.' => 'depth',
        'erosion.eroded-count.' => 'count',
        'erosion.eroded-share.' => 'ratio',
        'erosion.mass.' => 'mass',
        'duplication.density.' => 'ratio',
        'duplication.duplicated-lines.' => 'lines',
        'duplication.groups.' => 'count',
        'graph.' => 'count',
        'import-cycle.density' => 'ratio',
        'import-cycle.' => 'count',
    ];

    /** The safeguard ids every audit reports, in report order. */
    private const SAFEGUARD_IDS = [
        'pre-commit-hook', 'agent-hooks', 'lint-script', 'typecheck-script',
        'test-script', 'coverage-budget', 'file-size-budget', 'duplication-budget',
    ];

    /** The parse-diagnostic reason the PHP metrics package records for a degraded scope. */
    public const PARSE_REASON = '1 production file(s) produced parse diagnostics; values are partial';

    /** The jscpd clone fragment both clone files carry (13 lines). */
    private const CLONE_RANGE = ['start' => ['line' => 1], 'end' => ['line' => 13]];

    /**
     * One fixture report by kind.
     *
     * @return array<string, mixed>
     */
    public static function fixture(string $kind): array
    {
        return match ($kind) {
            'clean' => self::clean(),
            'sloppy' => self::sloppy(),
            'mixed-language' => self::mixedLanguage(),
            'incomplete' => self::incomplete(),
            'function-free' => self::functionFree(),
        };
    }

    /**
     * A small healthy workspace: two production modules and one test file
     * (index 0, complete) — upstream's `clean`.
     *
     * @return array<string, mixed>
     */
    public static function clean(): array
    {
        return self::assemble('fixture-clean', [
            'coverage' => self::cleanCoverage(),
            'metrics' => self::cleanMetrics(),
            'durationMs' => 41.25,
        ]);
    }

    /**
     * Hotspots of every ranked kind (complexity, clone groups, import cycle)
     * with a non-zero index — upstream's `sloppy` (`src/Tangled.php` CC 12,
     * whose repeated `if` blocks also form a self-overlapping clone group;
     * `src/CloneA.php`/`src/CloneB.php` sharing one fragment; `src/CycA.php`
     * ↔ `src/CycB.php`). Scored by the real formula, it reproduces
     * upstream's `54/100` with `complexity-erosion` at 26 points.
     *
     * @return array<string, mixed>
     */
    public static function sloppy(): array
    {
        $metrics = [
            ...self::zeroMetrics(5, 67, 0, 0),
            'complexity.functions.production' => [3, 'detail' => ['files' => 5, 'sloc' => 67]],
            'complexity.cc.p50.production' => 10,
            'complexity.cc.p90.production' => 12,
            'complexity.cc.max.production' => 12,
            'complexity.nesting.max.production' => 1,
            'erosion.mass.production' => 61.204,
            'erosion.eroded-count.production' => 1,
            'erosion.eroded-share.production' => 0.441526,
            'duplication.density.production' => ['value' => 0.38806, 'numerator' => 26, 'denominator' => 67],
            'duplication.duplicated-lines.production' => 26,
            'duplication.groups.production' => 1,
            'graph.files' => 5,
            'graph.edges.local' => 2,
            'import-cycle.density' => ['value' => 0.4, 'numerator' => 2, 'denominator' => 5],
            'import-cycle.groups' => 1,
            'import-cycle.modules' => 2,
        ];

        return self::assemble('fixture-sloppy', [
            'coverage' => ['production' => ['files' => 5, 'sloc' => 67], 'test' => ['files' => 0, 'sloc' => 0]],
            'metrics' => $metrics,
            'findings' => [
                [
                    'kind' => 'complexity.hotspot',
                    'path' => 'src/Tangled.php',
                    'range' => ['start' => ['line' => 3], 'end' => ['line' => 39]],
                    'summary' => 'CC 12, mass 30.602, nesting 1, SLOC 37',
                    'identity' => [
                        'version' => '1.0.0',
                        'state' => 'identified',
                        'sourceSet' => 'production',
                        'scopes' => [],
                        'function' => ['kind' => 'function-declaration', 'name' => 'tangled', 'member' => 'none'],
                    ],
                    'facts' => ['rank' => 1, 'name' => 'tangled', 'cc' => 12, 'mass' => 30.602],
                ],
                self::cloneGroup('src/CloneA.php', 'src/CloneB.php', false),
                // The tangled function's repeated `if` blocks: a clone group
                // whose members overlap within one file.
                self::cloneGroup('src/Tangled.php', 'src/Tangled.php', true),
                [
                    'kind' => 'import-cycle',
                    'path' => 'src/CycA.php',
                    'range' => ['start' => ['line' => 5], 'end' => ['line' => 5]],
                    'summary' => 'runtime import cycle over 2 module(s): src/CycA.php → src/CycB.php → src/CycA.php',
                ],
            ],
            'safeguards' => [
                'pre-commit-hook' => [
                    'evidence' => 'unknown',
                    'locations' => [['path' => '.git/hooks/pre-commit']],
                    'notes' => 'hook body is arbitrary shell | not verified',
                ],
                'lint-script' => [
                    'evidence' => 'configured',
                    'locations' => [['path' => 'composer.json', 'range' => ['start' => ['line' => 7], 'end' => ['line' => 7]]]],
                ],
                'test-script' => [
                    'evidence' => 'structurally-wired',
                    'locations' => [
                        ['path' => 'composer.json', 'range' => ['start' => ['line' => 8], 'end' => ['line' => 9]]],
                        ['path' => 'phpunit.xml'],
                    ],
                    'notes' => 'runs vendor/bin/pest',
                ],
            ],
        ]);
    }

    /**
     * The clean base plus non-PHP sources reported as `unsupported` coverage
     * (never as cleanliness, §3.3) — upstream's `mixed-language`.
     *
     * @return array<string, mixed>
     */
    public static function mixedLanguage(): array
    {
        return self::assemble('fixture-mixed-language', [
            'coverage' => [...self::cleanCoverage(), 'unsupported' => ['files' => 2, 'note' => 'non-PHP sources, not analyzed']],
            'metrics' => self::cleanMetrics(),
        ]);
    }

    /**
     * A parse failure degrading the production metrics to `incomplete` with a
     * `partial` headline (§3.4) — upstream's `incomplete` (`src/A.php` ↔
     * `src/B.php` plus a broken `src/Broken.php`).
     *
     * @return array<string, mixed>
     */
    public static function incomplete(): array
    {
        $partial = static fn (int|float|null $value): array => $value === null
            ? ['state' => 'incomplete', 'reason' => self::PARSE_REASON]
            : ['state' => 'incomplete', 'value' => $value, 'reason' => self::PARSE_REASON];
        $metrics = [
            ...self::zeroMetrics(3, 4, 0, 0),
            'complexity.functions.production' => [...$partial(0), 'detail' => ['files' => 3, 'sloc' => 4]],
            'complexity.cc.p50.production' => $partial(null),
            'complexity.cc.p90.production' => $partial(null),
            'complexity.cc.max.production' => $partial(null),
            'complexity.nesting.max.production' => $partial(0),
            'erosion.mass.production' => $partial(0),
            'erosion.eroded-count.production' => $partial(0),
            'erosion.eroded-share.production' => $partial(null),
            'duplication.density.production' => [...$partial(0), 'numerator' => 0, 'denominator' => 4],
            'duplication.duplicated-lines.production' => $partial(0),
            'duplication.groups.production' => $partial(0),
            'graph.files' => 3,
            'graph.edges.local' => 2,
            'import-cycle.density' => ['value' => 0.666667, 'numerator' => 2, 'denominator' => 3],
            'import-cycle.groups' => 1,
            'import-cycle.modules' => 2,
        ];
        $selection = [
            ['path' => 'src/A.php', 'fingerprint' => str_repeat('a', 64)],
            ['path' => 'src/B.php', 'fingerprint' => str_repeat('b', 64)],
            ['path' => 'src/Broken.php', 'fingerprint' => str_repeat('c', 64)],
        ];
        $complexity = [
            ...self::nativeAnalysis('trellis.complexity'),
            'state' => 'incomplete',
            'reason' => '1 selected file produced parse diagnostics',
            'analysis' => [
                'selection' => ['sourceSets' => ['production', 'test'], 'files' => $selection],
                'parser' => ReportFixtures::NATIVE_PARSER,
                'options' => [],
            ],
            'observedCoverage' => [
                'analyzedFiles' => ['src/A.php', 'src/B.php'],
                'diagnostics' => [['path' => 'src/Broken.php', 'message' => 'Syntax error, unexpected token ";"']],
                'unsupported' => [],
            ],
        ];

        return self::assemble('fixture-incomplete', [
            'coverage' => ['production' => ['files' => 3, 'sloc' => 4], 'test' => ['files' => 0, 'sloc' => 0]],
            'metrics' => $metrics,
            'native' => ['trellis.complexity' => $complexity],
            'findings' => [[
                'kind' => 'import-cycle',
                'path' => 'src/A.php',
                'range' => ['start' => ['line' => 5], 'end' => ['line' => 5]],
                'summary' => 'runtime import cycle over 2 module(s): src/A.php → src/B.php → src/A.php',
            ]],
        ]);
    }

    /**
     * Declaration-only source with `not-applicable` ratios and an honest zero
     * index (§5.1) — upstream's `function-free` (a PHP stub file).
     *
     * @return array<string, mixed>
     */
    public static function functionFree(): array
    {
        $metrics = self::zeroMetrics(0, 0, 0, 0);
        foreach (['duplication.density.production', 'duplication.density.test', 'import-cycle.density'] as $id) {
            $metrics[$id] = null;
        }

        return self::assemble('fixture-function-free', [
            'coverage' => [
                'production' => ['files' => 0, 'sloc' => 0],
                'test' => ['files' => 0, 'sloc' => 0],
                'declaration-only' => ['files' => 1, 'sloc' => 1],
            ],
            'metrics' => $metrics,
            'run' => ['auditedAt' => self::AUDITED_AT],
        ]);
    }

    /**
     * Upstream's `seedClonePair` workspace (`src/CloneA.php`,
     * `src/CloneB.php` carrying the same 13-line fragment) as audited
     * natively: one clone group, no erosion, no cycles. The base every
     * provider case extends.
     *
     * @return array<string, mixed>
     */
    public static function clonePair(): array
    {
        return self::assemble('fixture-clone-pair', self::clonePairSpec());
    }

    /**
     * `$report` with external `$analyses` carried in its evidence area
     * (merged into provider-id order, evidence completeness rolled up again)
     * and re-validated.
     *
     * @param array<string, mixed> $report an evidence-carrying report
     * @param list<array<string, mixed>> $analyses report analysis entries
     * @return array<string, mixed>
     */
    public static function withAnalyses(array $report, array $analyses): array
    {
        $all = [...$report['evidence']['analyses'], ...$analyses];
        usort($all, static fn (array $a, array $b): int => strcmp($a['provider']['id'], $b['provider']['id']));
        $report['evidence'] = [
            'completeness' => Evidence::rollUpEvidenceCompleteness($all, array_values($report['metrics'])),
            'analyses' => $all,
        ];

        return Report::auditReport()->parse($report);
    }

    /**
     * `$report` as a pre-provider (schema 1.0.0) artifact: no evidence area,
     * read with its original interpretation (§16.6).
     *
     * @param array<string, mixed> $report a report without hotspot identities
     * @return array<string, mixed>
     */
    public static function legacy(array $report): array
    {
        unset($report['evidence']);
        $report['schemaVersion'] = Version::PRE_PROVIDER_SCHEMA_VERSION;

        return Report::auditReport()->parse($report);
    }

    /**
     * An external provider identity.
     *
     * @param array<string, string|int|float|bool> $options
     * @return array<string, mixed>
     */
    public static function externalProvider(string $id, string $mode, array $options = [], string $tool = '5.2.1', string $adapter = '0.1.0'): array
    {
        return [
            'kind' => 'external',
            'id' => $id,
            'toolVersion' => $tool,
            'adapterVersion' => $adapter,
            'mode' => $mode,
            'options' => $options,
        ];
    }

    /**
     * A complete jscpd analysis over the clone pair: one exact pair, its
     * namespaced metric and finding (upstream's complete jscpd case).
     *
     * @return array<string, mixed>
     */
    public static function jscpdComplete(): array
    {
        return [
            ...self::jscpdBase(['src/CloneA.php', 'src/CloneB.php']),
            'state' => 'complete',
            'observedCoverage' => [
                'analyzedFiles' => ['src/CloneA.php', 'src/CloneB.php'],
                'bySourceSet' => ['production' => 2],
                'diagnostics' => [],
                'unsupported' => [],
            ],
            'metrics' => [
                ['id' => 'provider.jscpd.duplication.clone-pairs', 'state' => 'complete', 'value' => 1, 'unit' => 'count'],
                [
                    'id' => 'provider.jscpd.duplication.density',
                    'state' => 'complete',
                    'value' => 0.5,
                    'unit' => 'ratio',
                    'numerator' => 13,
                    'denominator' => 26,
                ],
            ],
            'findings' => [self::jscpdFinding('src/CloneA.php', 1, 13)],
            'cloneEvidence' => [self::exactPair('src/CloneA.php', 'src/CloneB.php')],
        ];
    }

    /**
     * A complete jscpd analysis that found nothing over one above-threshold
     * file: explicit positive zero (upstream's zero-findings case).
     *
     * @return array<string, mixed>
     */
    public static function jscpdZero(): array
    {
        return [
            ...self::jscpdBase(['src/Only.php']),
            'state' => 'complete',
            'observedCoverage' => [
                'analyzedFiles' => ['src/Only.php'],
                'bySourceSet' => ['production' => 1],
                'diagnostics' => [],
                'unsupported' => [],
            ],
            'metrics' => [
                ['id' => 'provider.jscpd.duplication.clone-pairs', 'state' => 'complete', 'value' => 0, 'unit' => 'count'],
            ],
            'findings' => [],
            'cloneEvidence' => [],
        ];
    }

    /**
     * An incomplete jscpd analysis: nothing in the selection was confirmed
     * analyzed, yet its partial evidence (one pair) is kept with the located
     * reason (upstream's mixed case).
     *
     * @return array<string, mixed>
     */
    public static function jscpdIncomplete(): array
    {
        return [
            ...self::jscpdBase(['src/CloneA.php', 'src/CloneB.php', 'src/Tiny.php']),
            'state' => 'incomplete',
            'reason' => "src/CloneA.php, src/CloneB.php, src/Tiny.php were omitted from jscpd's source statistics; analyzed coverage cannot be asserted",
            'location' => 'src/Tiny.php',
            'observedCoverage' => [
                'analyzedFiles' => [],
                'diagnostics' => [['message' => "3 selected files missing from jscpd's statistics"]],
                'unsupported' => [['path' => 'src/Tiny.php', 'reason' => 'below the minimum token threshold']],
            ],
            'findings' => [self::jscpdFinding('src/CloneA.php', 1, 13)],
            'cloneEvidence' => [self::exactPair('src/CloneA.php', 'src/CloneB.php')],
        ];
    }

    /**
     * A jscpd analysis with twelve exact pairs and one group — more findings
     * than the default bound of ten (upstream's bounded Markdown case).
     *
     * @return array<string, mixed>
     */
    public static function jscpdMany(): array
    {
        $files = [];
        $findings = [];
        $evidence = [];
        foreach (range(0, 11) as $i) {
            $a = sprintf('src/Clone%02dA.php', $i);
            $b = sprintf('src/Clone%02dB.php', $i);
            array_push($files, $a, $b);
            $findings[] = self::jscpdFinding($a, 1, 13);
            if ($i < 11) {
                $evidence[] = self::exactPair($a, $b);
            }
        }
        $evidence[] = [
            'kind' => 'group',
            'matchMode' => 'exact',
            'members' => [
                ['path' => 'src/Clone11A.php', 'range' => self::CLONE_RANGE],
                ['path' => 'src/Clone11B.php', 'range' => self::CLONE_RANGE],
            ],
        ];
        sort($files, SORT_STRING);

        return [
            ...self::jscpdBase($files),
            'state' => 'complete',
            'observedCoverage' => [
                'analyzedFiles' => $files,
                'bySourceSet' => ['production' => 24],
                'diagnostics' => [],
                'unsupported' => [],
            ],
            'metrics' => [
                ['id' => 'provider.jscpd.duplication.clone-pairs', 'state' => 'complete', 'value' => 11, 'unit' => 'count'],
            ],
            'findings' => $findings,
            'cloneEvidence' => $evidence,
        ];
    }

    /**
     * A requested provider that resolves to located `unsupported` evidence in
     * phase 1 (the peer of upstream's `undeliveredProviderEvidence`).
     *
     * @return array<string, mixed>
     */
    public static function unsupported(string $id, string $reason, string $mode = 'capability-request'): array
    {
        return [
            'scoring' => 'advisory',
            'metricIds' => [],
            'provider' => self::externalProvider($id, $mode, [], '0.0.0', '0.0.0'),
            'state' => 'unsupported',
            'reason' => $reason,
        ];
    }

    /**
     * The gated `sonarphp` provider's unsupported evidence, its reason carrying
     * the recorded deferral decision.
     *
     * @return array<string, mixed>
     */
    public static function sonarphpUnsupported(): array
    {
        return self::unsupported(
            'sonarphp',
            'adapter not delivered in trellis-php phase 1; gated like upstream SonarJS (SPEC §16.7): no permitted '
            . 'SonarPHP distribution route or metric interface is established for trellis-php '
            . '(deferred by docs/parity/contract.md, issue trellis-db3e; prerequisite trellis-7f5d)',
        );
    }

    /**
     * A contract-valid `unrequested` external entry (the core does not emit
     * one; upstream appends it additively).
     *
     * @return array<string, mixed>
     */
    public static function unrequested(string $id = 'zzz'): array
    {
        return [
            'scoring' => 'advisory',
            'metricIds' => [],
            'provider' => self::externalProvider($id, 'capability-request', [], '0.0.0', '0.0.0'),
            'state' => 'unrequested',
        ];
    }

    /**
     * An unavailable provider (pinned tool not installed): located reason, no evidence.
     *
     * @return array<string, mixed>
     */
    public static function deptracUnavailable(): array
    {
        return [
            'scoring' => 'advisory',
            'metricIds' => [],
            'provider' => self::externalProvider('deptrac', 'declared-rules', ['rules' => 2], '3.0.0', '0.1.0'),
            'state' => 'unavailable',
            'reason' => 'pinned tool deptrac 3.0.0 is not installed',
            'location' => 'deptrac.yaml',
        ];
    }

    /**
     * A complete reachability analysis whose contextual candidates render as
     * candidates, never defects (the peer of upstream's knip case).
     *
     * @return array<string, mixed>
     */
    public static function deadCodeComplete(): array
    {
        $files = ['src/CloneA.php', 'src/CloneB.php'];

        return [
            'scoring' => 'advisory',
            'metricIds' => [],
            'provider' => self::externalProvider('dead-code-detector', 'contextual', [], '0.13.0', '0.1.0'),
            'state' => 'complete',
            'analysis' => [
                'selection' => ['sourceSets' => ['production'], 'files' => self::selectionFiles($files)],
                'parser' => ['engine' => 'phpstan.parser', 'version' => '2.1.0'],
                'options' => ['plugin-discovery' => false],
            ],
            'observedCoverage' => [
                'analyzedFiles' => $files,
                'bySourceSet' => ['production' => 2],
                'diagnostics' => [],
                'unsupported' => [],
            ],
            'metrics' => [
                ['id' => 'provider.dead-code-detector.candidates.total', 'state' => 'complete', 'value' => 2, 'unit' => 'count'],
                [
                    'id' => 'provider.dead-code-detector.context.assumptions',
                    'state' => 'complete',
                    'value' => 4,
                    'unit' => 'count',
                    'detail' => ['ids' => [
                        'dependency-context-unverified',
                        'no-entries-declared',
                        'no-public-surfaces-declared',
                        'plugin-discovery-disabled',
                    ]],
                ],
            ],
            'findings' => array_map(static fn (string $path): array => [
                'kind' => 'provider.dead-code-detector.unused-file',
                'path' => $path,
                'range' => ['start' => ['line' => 1], 'end' => ['line' => 1]],
                'summary' => "unreferenced file candidate '{$path}' under the declared context — never confirmed dead code",
            ], $files),
        ];
    }

    // ---------------------------------------------------------------- internals

    /**
     * Build, roll up and validate one evidence-carrying report.
     *
     * @param array<string, mixed> $spec coverage, metrics (id → value spec), findings?, safeguards?, native?, run?, durationMs?
     * @return array<string, mixed>
     */
    private static function assemble(string $identity, array $spec): array
    {
        $metrics = [];
        foreach ($spec['metrics'] as $id => $value) {
            $metrics[$id] = self::metric($id, $value);
        }
        ksort($metrics, SORT_STRING);
        $analyses = [];
        foreach (array_keys(self::NATIVE_ANALYZERS) as $id) {
            $analyses[] = $spec['native'][$id] ?? self::nativeAnalysis($id);
        }
        $score = Sloppiness::scoreSloppiness(array_values($metrics))['score'];
        $report = [
            'schemaVersion' => Version::SCHEMA_VERSION,
            'analyzerVersion' => Version::ANALYZER_VERSION,
            'scoringVersion' => Version::SCORING_VERSION,
            'repo' => ['root' => "/tmp/trellis-{$identity}", 'identity' => $identity],
            'sourceCoverage' => $spec['coverage'],
            'completeness' => States::rollUpCompleteness(array_column($metrics, 'state')),
            'metrics' => $metrics,
            'score' => $score,
            'findings' => $spec['findings'] ?? [],
            'safeguards' => self::safeguards($spec['safeguards'] ?? []),
            'run' => $spec['run'] ?? [
                'auditedAt' => self::AUDITED_AT,
                'durationMs' => $spec['durationMs'] ?? 7,
            ],
            'evidence' => [
                'completeness' => Evidence::rollUpEvidenceCompleteness($analyses, array_values($metrics)),
                'analyses' => $analyses,
            ],
        ];

        return Report::auditReport()->parse($report);
    }

    /**
     * One contract metric from a compact spec: a number (complete), `null`
     * (not-applicable), a `[value, extra…]` list, or a full field map.
     *
     * @return array<string, mixed>
     */
    private static function metric(string $id, mixed $spec): array
    {
        $base = ['id' => $id, 'unit' => self::unit($id)];
        if ($spec === null) {
            return [...$base, 'state' => 'not-applicable'];
        }
        if (is_int($spec) || is_float($spec)) {
            return [...$base, 'state' => 'complete', 'value' => $spec];
        }
        if (array_key_exists(0, $spec)) {
            $value = $spec[0];
            unset($spec[0]);

            return [...$base, 'state' => 'complete', 'value' => $value, ...$spec];
        }

        return [...$base, 'state' => 'complete', ...$spec];
    }

    private static function unit(string $id): string
    {
        foreach (self::UNITS as $prefix => $unit) {
            if (str_starts_with($id, $prefix)) {
                return $unit;
            }
        }

        throw new \LogicException("no unit for {$id}");
    }

    /**
     * The whole native catalog at zero debt: complete zero counts, ratios
     * with their raw pairs (not-applicable over an empty denominator), and
     * not-applicable CC percentiles where a scope has no functions.
     *
     * @return array<string, mixed>
     */
    private static function zeroMetrics(int $prodFiles, int $prodSloc, int $testFiles, int $testSloc): array
    {
        $metrics = [];
        foreach (['production' => [$prodFiles, $prodSloc], 'test' => [$testFiles, $testSloc]] as $set => [$files, $sloc]) {
            $metrics["complexity.functions.{$set}"] = [0, 'detail' => ['files' => $files, 'sloc' => $sloc]];
            foreach (['p50', 'p90', 'max'] as $stat) {
                $metrics["complexity.cc.{$stat}.{$set}"] = null;
            }
            $metrics["complexity.nesting.max.{$set}"] = 0;
            $metrics["erosion.mass.{$set}"] = 0;
            $metrics["erosion.eroded-count.{$set}"] = 0;
            $metrics["erosion.eroded-share.{$set}"] = null;
            $metrics["duplication.density.{$set}"] = $sloc === 0
                ? null
                : ['value' => 0, 'numerator' => 0, 'denominator' => $sloc];
            $metrics["duplication.duplicated-lines.{$set}"] = 0;
            $metrics["duplication.groups.{$set}"] = 0;
        }
        $metrics['graph.files'] = $prodFiles + $testFiles;
        $metrics['graph.edges.local'] = 0;
        $metrics['graph.edges.external'] = 0;
        $metrics['graph.edges.unresolved'] = 0;
        $graphFiles = $prodFiles + $testFiles;
        $metrics['import-cycle.density'] = $graphFiles === 0
            ? null
            : ['value' => 0, 'numerator' => 0, 'denominator' => $graphFiles];
        $metrics['import-cycle.groups'] = 0;
        $metrics['import-cycle.modules'] = 0;

        return $metrics;
    }

    /** @return array<string, array{files: int, sloc: int}> */
    private static function cleanCoverage(): array
    {
        return ['production' => ['files' => 2, 'sloc' => 9], 'test' => ['files' => 1, 'sloc' => 5]];
    }

    /** @return array<string, mixed> */
    private static function cleanMetrics(): array
    {
        return [
            ...self::zeroMetrics(2, 9, 1, 5),
            'complexity.functions.production' => [1, 'detail' => ['files' => 2, 'sloc' => 9]],
            'complexity.cc.p50.production' => 2,
            'complexity.cc.p90.production' => 2,
            'complexity.cc.max.production' => 2,
            'complexity.nesting.max.production' => 1,
            'erosion.mass.production' => 3.5,
            'erosion.eroded-share.production' => 0,
            'graph.edges.local' => 2,
        ];
    }

    /** @return array<string, mixed> */
    private static function clonePairSpec(): array
    {
        return [
            'coverage' => ['production' => ['files' => 2, 'sloc' => 26], 'test' => ['files' => 0, 'sloc' => 0]],
            'metrics' => [
                ...self::zeroMetrics(2, 26, 0, 0),
                'complexity.functions.production' => [2, 'detail' => ['files' => 2, 'sloc' => 26]],
                'complexity.cc.p50.production' => 10,
                'complexity.cc.p90.production' => 10,
                'complexity.cc.max.production' => 10,
                'complexity.nesting.max.production' => 1,
                'erosion.mass.production' => 40.8,
                'erosion.eroded-share.production' => 0,
                'duplication.density.production' => ['value' => 1, 'numerator' => 26, 'denominator' => 26],
                'duplication.duplicated-lines.production' => 26,
                'duplication.groups.production' => 1,
            ],
            'findings' => [self::cloneGroup('src/CloneA.php', 'src/CloneB.php', false)],
        ];
    }

    /**
     * A native clone-group finding with v1 line-overlap facts.
     *
     * @return array<string, mixed>
     */
    private static function cloneGroup(string $first, string $second, bool $overlaps): array
    {
        $members = $overlaps
            ? [['path' => $first, 'startLine' => 20, 'endLine' => 32], ['path' => $second, 'startLine' => 26, 'endLine' => 38]]
            : [['path' => $first, 'startLine' => 1, 'endLine' => 13], ['path' => $second, 'startLine' => 1, 'endLine' => 13]];
        $lineOverlap = $overlaps
            ? ['version' => 1, 'overlaps' => true, 'memberIndexes' => [0, 1], 'spans' => [['path' => $first, 'startLine' => 26, 'endLine' => 32]]]
            : ['version' => 1, 'overlaps' => false, 'memberIndexes' => [], 'spans' => []];

        return [
            'kind' => 'duplication.clone-group',
            'path' => $first,
            'range' => ['start' => ['line' => $members[0]['startLine']], 'end' => ['line' => $members[0]['endLine']]],
            'summary' => '2 copies of 105 normalized tokens',
            'facts' => ['members' => $members, 'tokenCount' => 105, 'lineOverlap' => $lineOverlap],
        ];
    }

    /**
     * The report's safeguard list: every id, absent unless overridden.
     *
     * @param array<string, array<string, mixed>> $overrides
     * @return list<array<string, mixed>>
     */
    private static function safeguards(array $overrides): array
    {
        return array_map(
            static fn (string $id): array => ['id' => $id, ...($overrides[$id] ?? ['evidence' => 'absent', 'locations' => []])],
            self::SAFEGUARD_IDS,
        );
    }

    /**
     * A complete, scored native analysis owning its registry metric ids.
     *
     * @return array<string, mixed>
     */
    private static function nativeAnalysis(string $id): array
    {
        $entry = ReportFixtures::fixtureNativeAnalysis(self::NATIVE_ANALYZERS[$id]['metrics']);
        $entry['provider']['id'] = $id;
        $entry['provider']['mode'] = self::NATIVE_ANALYZERS[$id]['mode'];

        return $entry;
    }

    /**
     * The jscpd identity over `$files` (production selection, pinned options).
     *
     * @param list<string> $files
     * @return array<string, mixed>
     */
    private static function jscpdBase(array $files): array
    {
        return [
            'scoring' => 'advisory',
            'metricIds' => [],
            'provider' => self::externalProvider('jscpd', 'exact', [
                'max-size' => '1mb',
                'min-lines' => 5,
                'min-tokens' => 50,
                'no-gitignore' => true,
                'reporters' => 'json',
                'skip-comments' => true,
                'workers' => 1,
            ]),
            'analysis' => [
                'selection' => ['sourceSets' => ['production'], 'files' => self::selectionFiles($files)],
                'parser' => ['engine' => 'jscpd.tokenizer', 'version' => '5.2.1'],
                'options' => ['min-tokens' => 50],
            ],
        ];
    }

    /**
     * @param list<string> $paths
     * @return list<array{path: string, fingerprint: string}>
     */
    private static function selectionFiles(array $paths): array
    {
        return array_map(
            static fn (string $path): array => ['path' => $path, 'fingerprint' => hash('sha256', $path)],
            $paths,
        );
    }

    /** @return array<string, mixed> */
    private static function jscpdFinding(string $path, int $start, int $end): array
    {
        return [
            'kind' => 'provider.jscpd.clone-pair',
            'path' => $path,
            'range' => ['start' => ['line' => $start], 'end' => ['line' => $end]],
            'summary' => 'jscpd exact clone pair',
        ];
    }

    /** @return array<string, mixed> */
    private static function exactPair(string $a, string $b): array
    {
        return [
            'kind' => 'pair',
            'matchMode' => 'exact',
            'members' => [['path' => $a, 'range' => self::CLONE_RANGE], ['path' => $b, 'range' => self::CLONE_RANGE]],
        ];
    }
}
