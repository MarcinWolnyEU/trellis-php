<?php

declare(strict_types=1);

/*
 * Port of src/compare/run.test.ts — the artifact-comparison service (SPEC
 * §9, §12, trellis-9a88): load two saved report artifacts, compare them
 * purely, and evaluate a supplied configuration's policy. Upstream audits
 * its render fixtures; these save the schema-validated stand-ins in
 * ArtifactFixtures through the canonical JSON renderer.
 */

use Trellis\Compare\ReportArtifactError;
use Trellis\Compare\Run;
use Trellis\Support\Json;
use Trellis\Tests\Compare\Fixtures\ArtifactFixtures as A;
use Trellis\Tests\Contract\Fixtures\Arr;
use Trellis\Tests\Support\TempDir;

beforeEach(function () {
    $this->dir = TempDir::create('trellis-compare-run-');
});

afterEach(function () {
    TempDir::remove($this->dir);
});

describe('runComparison', function () {
    test('compares two artifacts without an audit and gates nothing without a config', function () {
        $baseline = A::save($this->dir, 'a.json', A::clean());
        $current = A::save($this->dir, 'b.json', A::sloppy());
        $result = Run::runComparison($baseline, $current);
        expect($result['comparison']['compatibility']['comparable'])->toBeTrue();
        expect($result['comparison']['score']['delta'])->toBeGreaterThan(0);
        expect(count($result['comparison']['findings']['new']))->toBeGreaterThan(0);
        expect($result['policy'])->toBeNull();
        // The artifacts round-trip onto the result for the renderers.
        expect($result['baseline']['score']['index'])->toBe(0);
        expect($result['current']['score']['index'])->toBeGreaterThan(0);
        expect(array_keys($result))->toBe(['baseline', 'current', 'comparison', 'policy']);
    });

    test('a supplied config gates the comparison (declarative policy, SPEC §9)', function () {
        $baseline = A::save($this->dir, 'a.json', A::clean());
        $current = A::save($this->dir, 'b.json', A::sloppy());
        TempDir::write($this->dir, ['trellis.yaml' => "policy:\n  regression: {}\n  failOnNew:\n    - import-cycle\n"]);
        $result = Run::runComparison($baseline, $current, ['configPath' => "{$this->dir}/trellis.yaml"]);
        expect($result['policy']['failed'])->toBeTrue();
        $kinds = array_column(array_filter($result['policy']['results'], static fn(array $r): bool => $r['status'] === 'fail'), 'policy');
        expect($kinds)->toContain('score-regression')
            ->and($kinds)->toContain('new-findings');
    });

    test('a passing policy leaves the comparison clean', function () {
        $baseline = A::save($this->dir, 'a.json', A::sloppy());
        $current = A::save($this->dir, 'b.json', A::sloppy());
        TempDir::write($this->dir, ['trellis.yaml' => "policy:\n  maxIndex: 100\n"]);
        $result = Run::runComparison($baseline, $current, ['configPath' => "{$this->dir}/trellis.yaml"]);
        expect($result['policy']['failed'])->toBeFalse();
    });

    test('a preloaded config gates the comparison like a config path', function () {
        $baseline = A::save($this->dir, 'a.json', A::sloppy());
        $current = A::save($this->dir, 'b.json', A::sloppy());
        $config = Trellis\Contract\Config::auditConfig()->parse(['policy' => ['maxIndex' => 10]]);
        $result = Run::runComparison($baseline, $current, ['config' => $config]);
        expect($result['policy']['failed'])->toBeTrue();
        // A supplied configuration stands for both sides: no unverifiable caveat.
        expect(array_column($result['comparison']['compatibility']['caveats'], 'code'))
            ->not->toContain('configuration-unverifiable');
    });

    test('a raw config array is parsed like a config file; an invalid one is a ConfigError (PHP addition)', function () {
        $baseline = A::save($this->dir, 'a.json', A::sloppy());
        $current = A::save($this->dir, 'b.json', A::sloppy());
        TempDir::write($this->dir, ['trellis.yaml' => "policy:\n  maxIndex: 10\n"]);
        $raw = Run::runComparison($baseline, $current, ['config' => ['policy' => ['maxIndex' => 10]]]);
        $file = Run::runComparison($baseline, $current, ['configPath' => "{$this->dir}/trellis.yaml"]);
        expect($raw['policy'])->toEqual($file['policy'])
            ->and($raw['policy']['failed'])->toBeTrue()
            ->and($raw['comparison'])->toEqual($file['comparison'])
            ->and(fn() => Run::runComparison($baseline, $current, ['config' => ['policy' => ['maxIndex' => 400]]]))
            ->toThrow(Trellis\Config\ConfigError::class, 'invalid config option: policy.maxIndex');
    });

    test('an incompatible pair is reported explicitly, never silently compared', function () {
        $baseline = A::save($this->dir, 'a.json', A::clean());
        $current = A::save($this->dir, 'b.json', A::sloppy());
        // Tamper the scoring version: the two indices are no longer on one scale.
        $tampered = Json::decode((string) file_get_contents($current));
        $tampered['scoringVersion'] = '0.0.0-tampered';
        file_put_contents($current, Json::pretty($tampered));
        $result = Run::runComparison($baseline, $current);
        expect($result['comparison']['compatibility']['comparable'])->toBeFalse();
        expect(array_column($result['comparison']['compatibility']['issues'], 'code'))->toContain('scoring-version');
        expect($result['comparison'])->not->toHaveKey('score');
    });

    test('refuses a pre-provider baseline for a scoped-identity report', function () {
        $baseline = A::save($this->dir, 'a.json', A::clean());
        // Downgrade the baseline to a pre-provider (schema 1.0.0) artifact: strip
        // the additive evidence area — exactly the shape older trellis emitted.
        $legacy = Arr::omit(Json::decode((string) file_get_contents($baseline)), 'evidence');
        $legacy['schemaVersion'] = '1.0.0';
        file_put_contents($baseline, Json::pretty($legacy));
        $current = A::save($this->dir, 'b.json', A::sloppy());
        $result = Run::runComparison($baseline, $current);
        // Identity provenance changed: refuse even when the analyzer field was retained.
        expect($result['comparison']['compatibility']['comparable'])->toBeFalse();
        expect(array_column($result['comparison']['compatibility']['issues'], 'code'))->toContain('schema-version');
        expect($result['comparison'])->not->toHaveKey('score');
        // The pre-provider side's provider evidence reads as unrequested — never a regression.
        $carried = $result['comparison']['evidence']['providers'];
        expect(count($carried))->toBeGreaterThan(0);
        foreach ($carried as $provider) {
            expect($provider['status'])->toBe('absent-on-baseline');
            expect($provider['reasons'][0]['message'])->toContain('predates the provider-evidence area');
        }
    });

    test('an unreadable artifact is an operational error', function () {
        $current = A::save($this->dir, 'b.json', A::sloppy());
        expect(fn() => Run::runComparison("{$this->dir}/absent.json", $current))->toThrow(ReportArtifactError::class);
    });

    test('an invalid artifact is an operational error', function () {
        TempDir::write($this->dir, ['bad.json' => Json::encode(['not' => 'a report'])]);
        $current = A::save($this->dir, 'b.json', A::sloppy());
        expect(fn() => Run::runComparison("{$this->dir}/bad.json", $current))->toThrow(ReportArtifactError::class, 'invalid audit report');
    });

    test('config and configPath are mutually exclusive', function () {
        $baseline = A::save($this->dir, 'a.json', A::clean());
        $current = A::save($this->dir, 'b.json', A::sloppy());
        expect(fn() => Run::runComparison($baseline, $current, [
            'config' => [
                'source' => ['exclude' => [], 'classify' => []],
                'providers' => [],
                'policy' => ['budgets' => [], 'failOnNew' => [], 'requireEvidence' => []],
            ],
            'configPath' => "{$this->dir}/trellis.yaml",
        ]))->toThrow(InvalidArgumentException::class, 'at most one of config');
    });
});
