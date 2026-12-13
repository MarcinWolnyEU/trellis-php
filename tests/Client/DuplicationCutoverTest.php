<?php

declare(strict_types=1);

/*
 * Port of src/client/duplication-cutover.test.ts — the native duplication
 * cutover through the public surfaces: forty copies complete identically
 * through CLI and SDK with no target writes; line-overlap context rides
 * through CLI, SDK and historical artifacts without score churn; forced
 * budget exhaustion stays incomplete and unmeasured; prior artifacts are read
 * while changed analyzer and resource semantics are refused.
 *
 * PHP peers: `repeatedSource()` copies (229 tokens, 27 lines each → 1080
 * duplicated lines over 40 files); the self-overlapping repetition is 40
 * `$valueN = N + M;` statements in `Repeat.php` and its test twin
 * `RepeatTest.php`; the hostile manifest is a `composer.json` with a
 * `post-install-cmd` script; the CLI side is a real process with an empty
 * PATH.
 */

use Trellis\Client\Client;
use Trellis\Compare\Load;
use Trellis\Contract\LineOverlap;
use Trellis\Contract\Report;
use Trellis\Report\AuditMarkdown;
use Trellis\Report\AuditTerminal;
use Trellis\Tests\Cli\Support\Cli;
use Trellis\Tests\Client\Support\Parity;
use Trellis\Tests\Metrics\Support\DuplicationFixtures;
use Trellis\Tests\Support\TempDir;

beforeEach(function () {
    $this->root = TempDir::create('trellis-native-cutover-');
    $this->artifacts = TempDir::create('trellis-cutover-artifacts-');
    $this->cli = fn(array $args): array => Cli::spawn($args, ['PATH' => '', 'TRELLIS_DB' => "{$this->artifacts}/unrequested.db"]);
    $this->copies = function (int $count): void {
        for ($i = 0; $i < $count; $i++) {
            file_put_contents("{$this->root}/f{$i}.php", DuplicationFixtures::repeatedSource("fn{$i}"));
        }
    };
    $this->entries = fn(): array => array_values(array_diff(scandir($this->root) ?: [], ['.', '..']));
});

afterEach(function () {
    TempDir::remove($this->root);
    TempDir::remove($this->artifacts);
});

/** The report as an older analyzer (0.2.2) would have written it, with the pre-cutover duplication identity. */
function previousIdentity(array $report): array
{
    $old = $report;
    $old['analyzerVersion'] = '0.2.2';
    foreach ($old['evidence']['analyses'] as $i => $analysis) {
        if ($analysis['provider']['kind'] !== 'native') {
            continue;
        }
        $old['evidence']['analyses'][$i]['provider']['toolVersion'] = '0.2.2';
        $old['evidence']['analyses'][$i]['provider']['adapterVersion'] = '0.2.2';
        if ($analysis['provider']['id'] !== 'trellis.duplication') {
            continue;
        }
        $old['evidence']['analyses'][$i]['provider']['options'] = [];
        if (isset($analysis['analysis'])) {
            $old['evidence']['analyses'][$i]['analysis']['options'] = ['max-tokens' => 2_000_000, 'max-match-work' => 100_000_000];
        }
    }

    return $old;
}

describe('native duplication cutover', function () {
    test('completes forty copies identically through CLI and SDK with no target writes', function () {
        ($this->copies)(40);
        file_put_contents("{$this->root}/composer.json", json_encode(['scripts' => ['post-install-cmd' => "php -r \"touch('must-not-execute');\""]]));
        $names = ($this->entries)();
        $contents = array_map(fn(string $name): string => (string) file_get_contents("{$this->root}/{$name}"), $names);
        $sdk = Client::audit($this->root);
        $ran = ($this->cli)(['audit', $this->root, '--json', '--quiet']);
        expect($ran['code'])->toBe(0);
        $report = Report::auditReport()->parse(Parity::json($ran['stdout']));
        expect(Report::measurementPayload($report))->toEqual(Report::measurementPayload($sdk['report']))
            ->and($report['analyzerVersion'])->toBe(\Trellis\Version::VERSION)
            ->and($report['schemaVersion'])->toBe('1.2.0')
            ->and($report['scoringVersion'])->toBe('0.2.0-provisional')
            ->and($report['metrics']['duplication.groups.production'])->toMatchArray(['state' => 'complete', 'value' => 1])
            ->and($report['metrics']['duplication.duplicated-lines.production'])->toMatchArray(['state' => 'complete', 'value' => 1080])
            ->and($report['metrics']['duplication.density.production'])->toMatchArray(['state' => 'complete', 'value' => 1])
            ->and($report['score']['partial'])->toBeFalse()
            ->and($report['metrics']['duplication.groups.test']['value'])->toBe(0);
        $clone = array_values(array_filter($report['findings'], static fn(array $f): bool => $f['kind'] === 'duplication.clone-group'))[0];
        expect($clone['facts']['memberCount'])->toBe(40)
            ->and($clone['facts']['lineOverlap'])->toEqual(['version' => 1, 'overlaps' => false, 'memberIndexes' => [], 'spans' => []])
            ->and(($this->entries)())->toBe($names)
            ->and(array_map(fn(string $name): string => (string) file_get_contents("{$this->root}/{$name}"), $names))->toBe($contents);
        foreach (['vendor', '.git', 'must-not-execute'] as $name) {
            expect(file_exists("{$this->root}/{$name}"))->toBeFalse();
        }
        expect(file_exists("{$this->artifacts}/unrequested.db"))->toBeFalse();
    });

    test('carries overlap context through CLI, SDK and historical artifacts without score churn', function () {
        $lines = [];
        for ($i = 0; $i < 40; $i++) {
            $lines[] = "\$value{$i} = {$i} + " . ($i + 1) . ';';
        }
        $source = "<?php\n" . implode("\n", $lines) . "\n";
        file_put_contents("{$this->root}/Repeat.php", $source);
        file_put_contents("{$this->root}/RepeatTest.php", $source);
        $current = Client::audit($this->root)['report'];
        $ran = ($this->cli)(['audit', $this->root, '--json', '--quiet']);
        expect($ran['code'])->toBe(0)
            ->and(Report::measurementPayload(Report::auditReport()->parse(Parity::json($ran['stdout']))))->toEqual(Report::measurementPayload($current));
        $clones = array_values(array_filter($current['findings'], static fn(array $f): bool => $f['kind'] === 'duplication.clone-group'));
        $sourceSets = array_unique(array_map(static fn(array $f): string => $f['facts']['sourceSet'], $clones));
        sort($sourceSets);
        expect($sourceSets)->toBe(['production', 'test']);
        foreach ($clones as $clone) {
            $overlap = LineOverlap::lineOverlap()->parse($clone['facts']['lineOverlap']);
            expect($overlap['overlaps'])->toBeTrue()
                ->and(count($overlap['memberIndexes']))->toBeGreaterThanOrEqual(2)
                ->and(array_values(array_unique(array_column($overlap['spans'], 'path'))))->toBe([$clone['path']]);
        }
        expect(AuditTerminal::renderAuditTerminal($current))->toContain('review the repeated structure')
            ->and(AuditMarkdown::renderAuditMarkdown($current))->toContain('review the repeated structure');

        $historical = $current;
        foreach ($historical['findings'] as $i => $finding) {
            unset($historical['findings'][$i]['facts']['lineOverlap']);
        }
        $before = "{$this->artifacts}/before-overlap.json";
        $after = "{$this->artifacts}/with-overlap.json";
        file_put_contents($before, json_encode($historical));
        file_put_contents($after, json_encode($current));
        expect(Load::loadReportArtifact($before))->toEqual($historical)
            ->and($historical['metrics'])->toEqual($current['metrics'])
            ->and($historical['score'])->toEqual($current['score']);
        $compared = Client::compare($before, $after);
        expect($compared['comparison']['compatibility']['comparable'])->toBeTrue()
            ->and($compared['comparison']['score']['delta'])->toBe(0)
            ->and($compared['comparison']['findings']['new'])->toBe([])
            ->and($compared['comparison']['findings']['resolved'])->toBe([]);
        foreach (['1.0.0', '1.1.0', '1.2.0'] as $schemaVersion) {
            $artifact = [...$historical, 'schemaVersion' => $schemaVersion];
            if ($schemaVersion === '1.0.0') {
                unset($artifact['evidence']);
            }
            file_put_contents($before, json_encode($artifact));
            $loaded = Load::loadReportArtifact($before);
            expect($loaded['schemaVersion'])->toBe($schemaVersion)
                ->and(AuditTerminal::renderAuditTerminal($loaded))->toContain('line overlap: unknown')
                ->and(AuditMarkdown::renderAuditMarkdown($loaded))->toContain('line overlap: unknown');
        }
        file_put_contents("{$this->root}/Broken.php", "<?php\nfunction broken( {");
        $partial = Client::audit($this->root)['report'];
        expect($partial['metrics']['duplication.groups.production']['state'])->toBe('incomplete')
            ->and(array_values(array_filter($partial['findings'], static fn(array $f): bool => $f['kind'] === 'duplication.clone-group')))->toEqual($clones);
    });

    test('keeps forced exhaustion incomplete and unmeasured through the SDK', function () {
        ($this->copies)(2);
        foreach ([['maxTokens' => 5, 'maxMatchWork' => 100_000_000], ['maxTokens' => 2_000_000, 'maxMatchWork' => 5]] as $budget) {
            $result = Client::audit($this->root, ['duplicationBudget' => $budget]);
            expect($result['report']['score']['partial'])->toBeTrue();
            foreach (['groups', 'density', 'duplicated-lines'] as $name) {
                $metric = $result['report']['metrics']["duplication.{$name}.production"];
                expect($metric['state'])->toBe('incomplete')
                    ->and($metric)->not->toHaveKey('value')
                    ->and($metric['reason'])->toContain('input');
            }
            expect(array_filter($result['report']['findings'], static fn(array $f): bool => $f['kind'] === 'duplication.clone-group'))->toBe([]);
        }
    });

    test('reads prior artifacts while refusing changed analyzer and resource semantics', function () {
        ($this->copies)(2);
        $current = Client::audit($this->root)['report'];
        $old = previousIdentity($current);
        $baseline = "{$this->artifacts}/old.json";
        $after = "{$this->artifacts}/new.json";
        $configPath = "{$this->artifacts}/policy.yaml";
        file_put_contents($configPath, "policy:\n  failOnNew: [complexity.hotspot]\n");
        file_put_contents($baseline, json_encode($old));
        file_put_contents($after, json_encode($current));
        expect(Load::loadReportArtifact($baseline))->toEqual($old);
        $compared = Client::compare($baseline, $after, ['configPath' => $configPath]);
        expect($compared['policy']['failed'])->toBeTrue()
            ->and(array_column($compared['comparison']['compatibility']['issues'], 'code'))->toContain('analyzer-version')
            ->and($compared['comparison'])->not->toHaveKey('findings');
        $ran = ($this->cli)(['compare', $baseline, $after, '--config', $configPath, '--json']);
        expect($ran['code'])->toBe(2)
            ->and(Parity::json($ran['stdout']))->toEqual($compared['comparison']);
        $disguised = previousIdentity($current);
        $disguised['analyzerVersion'] = $current['analyzerVersion'];
        foreach ($disguised['evidence']['analyses'] as $i => $analysis) {
            $disguised['evidence']['analyses'][$i]['provider']['toolVersion'] = $current['analyzerVersion'];
            $disguised['evidence']['analyses'][$i]['provider']['adapterVersion'] = $current['analyzerVersion'];
        }
        file_put_contents($baseline, json_encode($disguised));
        $guarded = Client::compare($baseline, $after, ['configPath' => $configPath]);
        expect(array_column($guarded['comparison']['compatibility']['issues'], 'code'))->toContain('scored-measurement')
            ->and($guarded['policy']['failed'])->toBeTrue();
    });
});
