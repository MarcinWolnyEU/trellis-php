<?php

declare(strict_types=1);

/*
 * Port of src/report/audit-markdown-providers.test.ts — Markdown rendering
 * of the report's optional-provider evidence area (SPEC §6.6, §16.2),
 * mirroring AuditTerminalProvidersTest so the two views are proven to agree.
 * As there, everything the phase-1 core produces is audited by the real core
 * over a temp clone-pair repository (CoreReports::audit); delivered-adapter
 * evidence is the contract-validated entries of
 * tests/Report/Fixtures/RenderReports.php on its clone-pair stand-in (PHP
 * ids; see the terminal test's header).
 */

use Trellis\Contract\Report;
use Trellis\Report\AuditMarkdown;
use Trellis\Report\AuditMarkdownProviders;
use Trellis\Tests\Audit\Fixtures\ProviderFixtures;
use Trellis\Tests\Report\Fixtures\CoreReports;
use Trellis\Tests\Report\Fixtures\RenderReports;
use Trellis\Tests\Support\TempDir;

beforeEach(function () {
    $this->repo = TempDir::create('trellis-markdown-providers-');
});

afterEach(function () {
    TempDir::remove($this->repo);
});

/** The headline sloppiness line of a rendered Markdown report. */
function reportMarkdownHeadline(string $output): string
{
    foreach (explode("\n", $output) as $line) {
        if (str_contains($line, 'sloppiness index')) {
            return $line;
        }
    }

    throw new RuntimeException('rendered report has no score headline');
}

/** The rendered Markdown report of the clone-pair stand-in carrying `$analyses` (delivered-adapter evidence). */
function reportMarkdownWith(array $analyses, array $options = []): string
{
    return AuditMarkdown::renderAuditMarkdown(RenderReports::withAnalyses(RenderReports::clonePair(), $analyses), $options);
}

describe('renderAuditMarkdown without optional providers', function () {
    test('renders a native-only audit with no provider section and no provider noise', function () {
        ProviderFixtures::seedClonePair($this->repo);
        $output = AuditMarkdown::renderAuditMarkdown(CoreReports::audit($this->repo));
        expect($output)->not->toContain(AuditMarkdownProviders::PROVIDER_SECTION_TITLE)
            ->and($output)->not->toContain('Provider analyses')
            ->and($output)->not->toMatch('/provider\.[a-z]/');
    });

    test('renders an empty providers block byte-identically to the default', function () {
        ProviderFixtures::seedClonePair($this->repo);
        $output = AuditMarkdown::renderAuditMarkdown(CoreReports::audit($this->repo, []));
        // Same measurement ⇒ same rendering; Markdown carries no run metadata.
        expect($output)->toBe(AuditMarkdown::renderAuditMarkdown(CoreReports::audit($this->repo)));
    });

    test('renders a pre-provider (1.0.0) artifact with no provider section, never relabeled', function () {
        ProviderFixtures::seedClonePair($this->repo);
        $loaded = RenderReports::legacy(CoreReports::audit($this->repo));
        expect(Report::carriedAnalyses($loaded))->toBe([]);
        $output = AuditMarkdown::renderAuditMarkdown($loaded);
        expect($output)->not->toContain('Provider analyses')
            ->and($output)->toContain('## Safeguards');
    });
});

describe('renderAuditMarkdown with a complete provider analysis', function () {
    test('separates advisory evidence from the score and explains state, provenance and coverage', function () {
        $output = reportMarkdownWith([RenderReports::jscpdComplete()]);
        expect($output)->toContain('## ' . AuditMarkdownProviders::PROVIDER_SECTION_TITLE)
            ->and($output)->toContain('Evidence: complete — every carried analysis ran over its full selection.')
            ->and($output)->toContain(
                'Evidence completeness is independent of score completeness; '
                . 'advisory analyses never enter the sloppiness index or its contributions (SPEC §16.5).',
            )
            ->and($output)->toContain('### jscpd — complete')
            ->and($output)->toContain('- provenance: mode exact · tool 5.2.1 · adapter 0.1.0')
            // Asserted coverage — never inferred from the exit status.
            ->and($output)->toContain('- coverage: analyzed 2 of 2 selected files \\(production 2\\)')
            // Pairs and groups are distinct units, never interchangeable with native groups.
            ->and($output)->toContain(
                '- clone evidence: 1 pair (exact: 1 · normalized: 0 · near: 0) · 0 groups — '
                . 'provider pairs and native clone groups are distinct units, never summed',
            )
            ->and($output)->toContain(
                '- match modes: exact = identical text · normalized = renamed identifiers · '
                . 'near = similar text (pair-only, never grouped)',
            )
            ->and($output)->toContain('provider.jscpd.duplication.clone-pairs = 1')
            // Evidence locations are usable relative paths.
            ->and($output)->toContain(
                "- provider findings (1 of 1):\n  - `provider.jscpd.clone-pair` src/CloneA.php:1-13 — jscpd exact clone pair",
            )
            ->and($output)->toContain(
                "Full evidence: the JSON report carries every analysis's selection, "
                . 'clone members, diagnostics and metrics.',
            )
            // A complete advisory analysis never labels the native score partial.
            ->and(reportMarkdownHeadline($output))->not->toContain('PARTIAL')
            ->and($output)->toContain('completeness: complete');
    });

    test('bounds a large finding set while always printing the total, in the carried order', function () {
        $report = RenderReports::withAnalyses(RenderReports::clonePair(), [RenderReports::jscpdMany()]);
        $output = AuditMarkdown::renderAuditMarkdown($report);
        expect($output)->toContain('- provider findings (10 of 12):');
        $bounded = AuditMarkdown::renderAuditMarkdown($report, ['providerFindingLimit' => 3]);
        expect($bounded)->toContain('- provider findings (3 of 12):');
        // Every shown row carries an evidence location.
        $rows = array_values(array_filter(explode("\n", $bounded), static fn(string $line): bool => str_starts_with($line, '  - `provider.')));
        expect($rows)->toHaveCount(3);
        foreach ($rows as $row) {
            expect($row)->toMatch('/src\/Clone\d+[AB]\.php:\d+(-\d+)?/');
        }
        // Pair and group units stay distinct, never summed, at any bound — the
        // provider reports 11 pairs and 1 group beside the native detector's
        // own clone group, and no renderer ever merges them.
        expect($output)->toContain(
            '- clone evidence: 11 pairs (exact: 11 · normalized: 0 · near: 0) · 1 group — '
            . 'provider pairs and native clone groups are distinct units, never summed',
        )->and($output)->toContain('| duplication.clone-group | src/CloneA.php:1-13 | 2 copies of 105 normalized tokens |');
    });

    test('states a completed analysis with zero findings explicitly, never as silence', function () {
        $output = reportMarkdownWith([RenderReports::jscpdZero()]);
        expect($output)->toContain('### jscpd — complete')
            ->and($output)->toContain('- clone evidence: 0 pairs (exact: 0 · normalized: 0 · near: 0) · 0 groups')
            ->and($output)->toContain('- findings: none — the analysis completed and found none')
            ->and($output)->toContain('Evidence: complete');
    });

    test('keeps the structural score native: contributions sum to the index and no percentage is fabricated', function () {
        $report = RenderReports::withAnalyses(RenderReports::clonePair(), [RenderReports::jscpdComplete()]);
        $output = AuditMarkdown::renderAuditMarkdown($report);
        // The index is 0–100 lower-is-better — never a % of bad code (§3.4).
        expect($output)->not->toMatch('/\d+%/')
            ->and(reportMarkdownHeadline($output))->not->toContain('PARTIAL');
        // Native score contributions still sum to the native score.
        expect(array_sum(array_column($report['score']['contributions'], 'points')))
            ->toEqualWithDelta($report['score']['index'], 1e-6);
        // No provider metric or finding appears among the score contributions.
        foreach ($report['score']['contributions'] as $contribution) {
            foreach ($contribution['metricIds'] as $metricId) {
                expect($metricId)->not->toStartWith('provider.');
            }
        }
        // The advisory metrics live only in the provider section.
        expect($output)->toContain('provider.jscpd.duplication.clone-pairs = 1')
            ->and(strpos($output, '## Provider analyses'))->toBeGreaterThan(strpos($output, '## Score contributions'));
    });
});

describe('renderAuditMarkdown with missing or partial provider evidence', function () {
    test('renders mixed complete, incomplete and unsupported analyses without labelling the score partial', function () {
        $output = reportMarkdownWith([RenderReports::jscpdIncomplete(), RenderReports::sonarphpUnsupported()]);
        expect($output)->toContain('Evidence: incomplete')
            // The incomplete analysis keeps its located reason and its partial evidence — never a clean zero.
            ->and($output)->toContain('### jscpd — incomplete')
            ->and($output)->toMatch("/- reason: .*omitted from jscpd's source statistics/")
            ->and($output)->toContain('- coverage: analyzed 0 of 3 selected files')
            ->and($output)->toContain('1 pair (exact: 1 · normalized: 0 · near: 0)')
            ->and($output)->toContain('- provider findings (1 of 1):')
            // The deferred provider is explained as deferred, never as absent.
            ->and($output)->toContain('### sonarphp — unsupported')
            ->and($output)->toMatch('/- reason: .*deferred by docs\/parity\/contract\.md/')
            ->and(reportMarkdownHeadline($output))->not->toContain('PARTIAL')
            ->and($output)->toContain('completeness: complete');
    });

    test('renders requested gated providers as located unsupported evidence, never a clean zero', function () {
        ProviderFixtures::seedClonePair($this->repo);
        $output = AuditMarkdown::renderAuditMarkdown(CoreReports::audit($this->repo, ['sonarphp' => []]));
        expect($output)->toContain('## ' . AuditMarkdownProviders::PROVIDER_SECTION_TITLE)
            ->and($output)->toContain('Evidence: incomplete')
            ->and($output)->toContain('### sonarphp — unsupported')
            ->and($output)->toMatch('/- reason: .*SonarPHP distribution route/')
            ->and($output)->toMatch('/- reason: .*deferred by docs\/parity\/contract\.md/')
            ->and(reportMarkdownHeadline($output))->not->toContain('PARTIAL');
    });

    test('renders reachability evidence with its candidates and assumptions, unscored', function () {
        $output = reportMarkdownWith([RenderReports::deadCodeComplete()]);
        expect($output)->toContain('## ' . AuditMarkdownProviders::PROVIDER_SECTION_TITLE)
            ->and($output)->toContain('### dead-code-detector — complete')
            ->and($output)->toMatch('/mode contextual/')
            // Contextual candidates render as candidates, never defects.
            ->and($output)->toContain("unreferenced file candidate 'src/CloneA.php'")
            ->and($output)->toContain("unreferenced file candidate 'src/CloneB.php'")
            ->and($output)->toContain('never confirmed dead code')
            ->and($output)->toContain('provider.dead-code-detector.candidates.total')
            ->and($output)->toContain('provider.dead-code-detector.context.assumptions = 4')
            ->and(reportMarkdownHeadline($output))->not->toContain('PARTIAL');
    });

    test('renders a provider that cannot run over an empty selection as unsupported with its reason', function () {
        TempDir::write($this->repo, ['README.md' => "no php here\n"]);
        $output = AuditMarkdown::renderAuditMarkdown(CoreReports::audit($this->repo, ['jscpd' => ['mode' => 'near']]));
        // Phase 1: the undelivered adapter's reason (upstream: the empty selection).
        expect($output)->toContain('### jscpd — unsupported')
            ->and($output)->toMatch('/- reason: .*adapter not delivered in trellis-php phase 1/')
            ->and($output)->toContain('Evidence: incomplete')
            ->and(reportMarkdownHeadline($output))->not->toContain('PARTIAL');
    });

    test('renders an unrequested provider entry as not requested, distinct from a completed zero', function () {
        ProviderFixtures::seedClonePair($this->repo);
        // A contract-valid `unrequested` external entry — the core does not
        // emit one today, so it is appended additively and re-validated.
        $carried = RenderReports::withAnalyses(CoreReports::audit($this->repo, ['sonarphp' => []]), [RenderReports::unrequested()]);
        expect(Report::auditReport()->parse($carried))->toEqual($carried);
        $output = AuditMarkdown::renderAuditMarkdown($carried);
        expect($output)->toContain('### zzz — not requested')
            ->and($output)->toContain(
                '- not requested — no analysis ran and no evidence exists '
                . '(a completed analysis that found nothing is a different, positive result)',
            )
            // An unrequested analysis never degrades the evidence (§16.2).
            ->and($output)->toContain('Evidence: incomplete');
    });

    test('keeps multi-line provider finding summaries on one line so they cannot break the list', function () {
        $entry = RenderReports::jscpdComplete();
        $entry['findings'][0]['summary'] = "jscpd exact clone pair\nsecond line";
        expect(reportMarkdownWith([$entry]))->toContain('— jscpd exact clone pair\\\\nsecond line');
    });
});
