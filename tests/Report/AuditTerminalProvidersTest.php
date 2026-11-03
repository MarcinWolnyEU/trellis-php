<?php

declare(strict_types=1);

/*
 * Port of src/report/audit-terminal-providers.test.ts — terminal rendering
 * of the optional-provider evidence section (SPEC §6.6, §16.2).
 *
 * As upstream, every report the phase-1 core can produce comes from the real
 * core over a temp clone-pair repository with a declarative provider
 * selection (CoreReports::audit): the native-only default, the empty
 * providers block (byte-identical to the default apart from the run line),
 * requested gated and undelivered providers (located `unsupported`), and the
 * required-but-unsupported provider (measurement unchanged by
 * `requireEvidence`). Phase 1 delivers no adapter, so the analyses only a
 * delivered adapter emits (upstream's binary-gated jscpd/knip cases:
 * complete, zero, incomplete, many findings, reachability; plus unavailable)
 * are the contract-validated entries of tests/Report/Fixtures/RenderReports.php
 * carried by its native clone-pair stand-in (PHP ids: jscpd,
 * dead-code-detector for knip, sonarphp for sonarjs).
 */

use Trellis\Contract\Report;
use Trellis\Report\AuditTerminal;
use Trellis\Tests\Audit\Fixtures\ProviderFixtures;
use Trellis\Tests\Report\Fixtures\CoreReports;
use Trellis\Tests\Report\Fixtures\RenderReports;
use Trellis\Tests\Support\TempDir;

beforeEach(function () {
    $this->repo = TempDir::create('trellis-terminal-providers-');
});

afterEach(function () {
    TempDir::remove($this->repo);
});

/** The section title the renderer emits when provider evidence is carried. */
const REPORT_TERMINAL_SECTION_TITLE = 'provider analyses (optional engineering evidence — never folded into the score)';

/** Terminal output is plain text: no ANSI escape codes anywhere (SPEC §12). */
function reportExpectPlain(string $output): void
{
    expect($output)->not->toContain("\x1b[");
}

/** The headline sloppiness line of a rendered report. */
function reportHeadline(string $output): string
{
    foreach (explode("\n", $output) as $line) {
        if (str_contains($line, 'sloppiness index')) {
            return $line;
        }
    }

    throw new RuntimeException('rendered report has no score headline');
}

/** The rendered terminal report of the clone-pair stand-in carrying `$analyses` (delivered-adapter evidence). */
function reportTerminalWith(array $analyses, array $options = []): string
{
    return AuditTerminal::renderAuditTerminal(RenderReports::withAnalyses(RenderReports::clonePair(), $analyses), $options);
}

describe('renderAuditTerminal without optional providers', function () {
    test('renders a native-only audit with no provider section and no provider noise', function () {
        ProviderFixtures::seedClonePair($this->repo);
        $output = AuditTerminal::renderAuditTerminal(CoreReports::audit($this->repo));
        reportExpectPlain($output);
        expect($output)->not->toContain(REPORT_TERMINAL_SECTION_TITLE)
            ->and($output)->not->toContain('evidence:')
            ->and($output)->not->toMatch('/provider\.[a-z]/')
            ->and(reportHeadline($output))->not->toContain('PARTIAL');
    });

    test('renders an empty providers block byte-identically to the default', function () {
        ProviderFixtures::seedClonePair($this->repo);
        $empty = CoreReports::audit($this->repo, []);
        $default = CoreReports::audit($this->repo);
        $output = AuditTerminal::renderAuditTerminal($empty);
        reportExpectPlain($output);
        expect($output)->not->toContain(REPORT_TERMINAL_SECTION_TITLE)
            // Same measurement ⇒ same rendering (only run metadata is excluded).
            ->and(Report::measurementPayload($empty))->toEqual(Report::measurementPayload($default))
            ->and(CoreReports::withoutRunLine($output))
            ->toBe(CoreReports::withoutRunLine(AuditTerminal::renderAuditTerminal($default)));
    });

    test('renders a pre-provider (1.0.0) artifact with no provider section', function () {
        ProviderFixtures::seedClonePair($this->repo);
        $output = AuditTerminal::renderAuditTerminal(RenderReports::legacy(CoreReports::audit($this->repo)));
        expect($output)->not->toContain(REPORT_TERMINAL_SECTION_TITLE)
            ->and($output)->toContain('safeguards (configuration evidence');
    });
});

describe('renderAuditTerminal with a complete provider analysis', function () {
    test('explains state, provenance, asserted coverage, clone units and bounded findings', function () {
        $output = reportTerminalWith([RenderReports::jscpdComplete()]);
        reportExpectPlain($output);
        expect($output)->toContain(REPORT_TERMINAL_SECTION_TITLE)
            ->and($output)->toContain('evidence: complete — every carried analysis ran over its full selection')
            ->and($output)->toMatch('/jscpd +complete +mode exact · tool 5\.2\.1 · adapter 0\.1\.0/')
            // Asserted coverage — never inferred from the exit status.
            ->and($output)->toContain('coverage: analyzed 2 of 2 selected files (production 2)')
            // Pairs and groups are distinct units, never interchangeable with native groups.
            ->and($output)->toContain(
                'clone evidence: 1 pair (exact: 1 · normalized: 0 · near: 0) · 0 groups — '
                . 'provider pairs and native clone groups are distinct units, never summed',
            )
            ->and($output)->toContain(
                'match modes: exact = identical text · normalized = renamed identifiers · '
                . 'near = similar text (pair-only, never grouped)',
            )
            ->and($output)->toContain('provider.jscpd.duplication.clone-pairs = 1')
            ->and($output)->toContain('provider findings (1 of 1)')
            ->and($output)->toMatch('/provider\.jscpd\.clone-pair +src\/CloneA\.php:1-13 · jscpd exact clone pair/')
            ->and($output)->toContain(
                "full evidence: the JSON report (--json) carries every analysis's selection, "
                . 'clone members, diagnostics and metrics',
            )
            // A complete advisory analysis never labels the native score partial.
            ->and(reportHeadline($output))->not->toContain('PARTIAL')
            ->and($output)->toContain('completeness: complete');
    });

    test('bounds provider findings while always printing the total, in the carried order', function () {
        $full = reportTerminalWith([RenderReports::jscpdMany()]);
        expect($full)->toContain('provider findings (10 of 12)');
        $bounded = reportTerminalWith([RenderReports::jscpdMany()], ['providerFindingLimit' => 1]);
        expect($bounded)->toContain('provider findings (1 of 12)');
        $rows = array_values(array_filter(
            explode("\n", $bounded),
            static fn(string $line): bool => str_starts_with(ltrim($line), 'provider.jscpd.clone-'),
        ));
        expect($rows)->toHaveCount(1)
            ->and($rows[0])->toContain('src/Clone00A.php:1-13');
    });

    test('states a completed analysis with zero findings explicitly, never as silence', function () {
        $output = reportTerminalWith([RenderReports::jscpdZero()]);
        reportExpectPlain($output);
        expect($output)->toMatch('/jscpd +complete/')
            ->and($output)->toContain('clone evidence: 0 pairs (exact: 0 · normalized: 0 · near: 0) · 0 groups')
            ->and($output)->toContain('findings: none — the analysis completed and found none')
            ->and($output)->toContain('evidence: complete');
    });
});

describe('renderAuditTerminal with missing or partial provider evidence', function () {
    test('renders mixed complete, incomplete and unsupported analyses without labelling the score partial', function () {
        $output = reportTerminalWith([RenderReports::jscpdIncomplete(), RenderReports::sonarphpUnsupported()]);
        reportExpectPlain($output);
        expect($output)->toContain('evidence: incomplete')
            // The incomplete analysis keeps its located reason and its partial evidence — never a clean zero.
            ->and($output)->toMatch('/jscpd +incomplete +mode exact/')
            ->and($output)->toMatch("/reason: .*omitted from jscpd's source statistics/")
            ->and($output)->toContain('coverage: analyzed 0 of 3 selected files')
            ->and($output)->toContain('clone evidence: 1 pair (exact: 1 · normalized: 0 · near: 0)')
            ->and($output)->toContain('provider findings (1 of 1)')
            // The deferred provider is explained as deferred, never as absent.
            ->and($output)->toMatch('/sonarphp +unsupported +mode capability-request/')
            ->and($output)->toMatch('/reason: .*deferred by docs\/parity\/contract\.md/')
            // Overall evidence incompleteness is visible, and the native score —
            // complete — is never labelled partial by an advisory failure.
            ->and(reportHeadline($output))->not->toContain('PARTIAL')
            ->and($output)->toContain('completeness: complete');
    });

    test('renders requested gated providers as located unsupported evidence, never a clean zero', function () {
        ProviderFixtures::seedClonePair($this->repo);
        $output = AuditTerminal::renderAuditTerminal(CoreReports::audit($this->repo, ['sonarphp' => []]));
        reportExpectPlain($output);
        expect($output)->toContain(REPORT_TERMINAL_SECTION_TITLE)
            ->and($output)->toContain('evidence: incomplete')
            ->and($output)->toMatch('/sonarphp +unsupported +mode capability-request/')
            ->and($output)->toMatch('/reason: .*deferred by docs\/parity\/contract\.md/')
            ->and(reportHeadline($output))->not->toContain('PARTIAL');
    });

    test('renders reachability evidence with its candidates and assumptions, unscored', function () {
        $output = reportTerminalWith([RenderReports::deadCodeComplete()]);
        reportExpectPlain($output);
        expect($output)->toContain(REPORT_TERMINAL_SECTION_TITLE)
            ->and($output)->toMatch('/dead-code-detector +complete +mode contextual/')
            // Contextual candidates render as candidates, never defects.
            ->and($output)->toContain("unreferenced file candidate 'src/CloneA.php'")
            ->and($output)->toContain('never confirmed dead code')
            ->and($output)->toContain('provider.dead-code-detector.context.assumptions = 4')
            ->and(reportHeadline($output))->not->toContain('PARTIAL');
    });

    test('renders a provider that cannot run over an empty selection as unsupported with its reason', function () {
        TempDir::write($this->repo, ['README.md' => "no php here\n"]);
        $output = AuditTerminal::renderAuditTerminal(CoreReports::audit($this->repo, ['jscpd' => ['mode' => 'near']]));
        reportExpectPlain($output);
        // Phase 1: the undelivered adapter's reason (upstream: the empty
        // selection); the requested mode is not observable until it ships.
        expect($output)->toMatch('/jscpd +unsupported +mode capability-request/')
            ->and($output)->toMatch('/reason: .*adapter not delivered in trellis-php phase 1/')
            ->and($output)->toContain('evidence: incomplete')
            ->and(reportHeadline($output))->not->toContain('PARTIAL');
    });

    test('renders the missing evidence a required-but-unsupported provider leaves, without touching the score', function () {
        ProviderFixtures::seedClonePair($this->repo);
        $required = ['sonarphp' => []];
        $policy = ['budgets' => [], 'failOnNew' => [], 'requireEvidence' => ['sonarphp']];
        $output = AuditTerminal::renderAuditTerminal(CoreReports::audit($this->repo, $required, $policy));
        reportExpectPlain($output);
        expect($output)->toMatch('/sonarphp +unsupported/')
            ->and($output)->toMatch('/reason: .*deferred by docs\/parity\/contract\.md/')
            ->and($output)->toContain('evidence: incomplete')
            // The requirement is policy, not measurement: the report it gates is
            // the same one a plain request produces (the policy exit code is
            // assessed elsewhere).
            ->and(Report::measurementPayload(CoreReports::audit($this->repo, $required, $policy)))
            ->toEqual(Report::measurementPayload(CoreReports::audit($this->repo, $required)))
            ->and(reportHeadline($output))->not->toContain('PARTIAL');
    });

    test('renders an unavailable provider with its located reason and no evidence', function () {
        $output = reportTerminalWith([RenderReports::deptracUnavailable()]);
        expect($output)->toMatch('/deptrac +unavailable +mode declared-rules · tool 3\.0\.0 · adapter 0\.1\.0/')
            ->and($output)->toContain('reason: pinned tool deptrac 3.0.0 is not installed')
            ->and($output)->toContain('coverage: analyzed 0 of 0 selected files')
            ->and($output)->not->toContain('findings: none')
            ->and($output)->toContain('evidence: incomplete');
    });

    test('renders an unrequested provider entry as not requested, distinct from a completed zero', function () {
        ProviderFixtures::seedClonePair($this->repo);
        // A contract-valid `unrequested` external entry — the core does not
        // emit one today, so it is appended additively and re-validated.
        $carried = RenderReports::withAnalyses(CoreReports::audit($this->repo, ['sonarphp' => []]), [RenderReports::unrequested()]);
        expect(Report::auditReport()->parse($carried))->toEqual($carried);
        $output = AuditTerminal::renderAuditTerminal($carried);
        reportExpectPlain($output);
        expect($output)->toMatch('/zzz +not requested +mode capability-request/')
            ->and($output)->toContain(
                'not requested — no analysis ran and no evidence exists '
                . '(a completed analysis that found nothing is a different, positive result)',
            )
            // An unrequested analysis never degrades the evidence (§16.2): the
            // unsupported sonarphp entry still does.
            ->and($output)->toContain('evidence: incomplete');
    });

    test('keeps the evidence complete when the only external entry is unrequested', function () {
        ProviderFixtures::seedClonePair($this->repo);
        $output = AuditTerminal::renderAuditTerminal(
            RenderReports::withAnalyses(CoreReports::audit($this->repo), [RenderReports::unrequested()]),
        );
        expect($output)->toContain('evidence: complete')
            ->and($output)->not->toContain('coverage:');
    });
});
