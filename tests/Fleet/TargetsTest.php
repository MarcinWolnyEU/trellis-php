<?php

declare(strict_types=1);

/*
 * Port of src/fleet/targets.test.ts — the strict `targets.yaml` loader and
 * the drift-option mapping. The bundled example is trellis-php's
 * `targets.yaml.example` (ids billing-api / trellis-php / external-repo,
 * canonical set 1.0.1, the shipped PHP canon).
 */

use Trellis\Fleet\Targets;
use Trellis\Fleet\TargetsError;
use Trellis\Support\Path;
use Trellis\Tests\Support\TempDir;

function loadTargetsYaml(string $dir, string $body): array
{
    $file = "{$dir}/" . Targets::TARGETS_FILE;
    file_put_contents($file, $body);

    return Targets::loadFleet($file);
}

describe('loadFleet', function () {
    beforeEach(function () {
        $this->dir = TempDir::create('trellis-fleet-');
    });

    afterEach(function () {
        TempDir::remove($this->dir);
    });

    test('loads the bundled targets.yaml.example and resolves its paths', function () {
        $fleet = Targets::loadFleet(dirname(__DIR__, 2) . '/targets.yaml.example');
        expect(array_map(static fn(array $t): string => $t['spec']['id'], $fleet['targets']))
            ->toBe(['billing-api', 'trellis-php', 'external-repo'])
            ->and($fleet['defaults']['canonicalVersion'])->toBe('1.0.1')
            ->and($fleet['defaults']['canonicalVersion'])->toBe(Trellis\Standards\Manifest::loadManifest()['version']);
        // The relative target path resolves off the fleet-file directory, not cwd.
        $external = $fleet['targets'][2];
        expect($external['spec']['path'])->toBe('../some-other-php-repo')
            ->and(Path::isAbsolute($external['absPath']))->toBeTrue()
            ->and($external['absPath'])->toBe(Path::resolve($fleet['baseDir'], '../some-other-php-repo'))
            // The example's allowed deltas name files of the PHP canonical set.
            ->and(array_column($fleet['targets'][0]['spec']['canonical']['allowedDeltas'], 'file'))
            ->toBe(['.php-cs-fixer.dist.php', '.jscpd.json']);
        $manifestPaths = array_column(Trellis\Standards\Manifest::loadManifest()['files'], 'path');
        foreach ($fleet['targets'][0]['spec']['canonical']['allowedDeltas'] as $delta) {
            expect($manifestPaths)->toContain($delta['file']);
        }
    });

    test('resolves relative target paths and config against the targets.yaml directory', function () {
        $fleet = loadTargetsYaml(
            $this->dir,
            "targets:\n  - id: a\n    path: ./sub/a\n    config: ./configs/a.yaml\n  - id: b\n    path: /abs/b\n",
        );
        expect($fleet['baseDir'])->toBe($this->dir)
            ->and($fleet['targets'][0]['absPath'])->toBe(Path::resolve($this->dir, 'sub/a'))
            ->and($fleet['targets'][0]['absConfigPath'])->toBe(Path::resolve($this->dir, 'configs/a.yaml'))
            ->and($fleet['targets'][1]['absPath'])->toBe(Path::resolve('/abs/b'))
            ->and($fleet['targets'][1])->not->toHaveKey('absConfigPath');
    });

    test('rejects an unreadable / missing fleet file', function () {
        expect(fn() => Targets::loadFleet("{$this->dir}/nope.yaml"))
            ->toThrow(TargetsError::class, 'targets.yaml: source file not found or unreadable');
    });

    test('refuses a targets file over the size cap without reading it (hardening)', function () {
        $body = "targets:\n  - id: a\n    path: a\n# " . str_repeat('x', Targets::MAX_TARGETS_BYTES) . "\n";
        expect(fn() => loadTargetsYaml($this->dir, $body))->toThrow(TargetsError::class, 'larger than');
    });

    test('rejects a document nested past the YAML limit as unreadable, never fatally (hardening)', function () {
        $body = 'targets: ' . str_repeat('[', Targets::MAX_YAML_NESTING + 8) . str_repeat(']', Targets::MAX_YAML_NESTING + 8) . "\n";
        expect(fn() => loadTargetsYaml($this->dir, $body))->toThrow(TargetsError::class, 'source file not found or unreadable');
    });

    test('rejects a duplicate target id', function () {
        expect(fn() => loadTargetsYaml($this->dir, "targets:\n  - id: dup\n    path: a\n  - id: dup\n    path: b\n"))
            ->toThrow(TargetsError::class, 'targets.yaml [dup]: duplicate target id');
    });

    test('rejects an unknown key (strict schema)', function () {
        expect(fn() => loadTargetsYaml($this->dir, "targets:\n  - id: a\n    path: a\n    bogus: true\n"))
            ->toThrow(TargetsError::class);
    });

    test('rejects a non-semver canonical version', function () {
        expect(fn() => loadTargetsYaml($this->dir, "targets:\n  - id: a\n    path: a\n    canonical:\n      version: latest\n"))
            ->toThrow(TargetsError::class, 'semver');
    });

    test('rejects an empty targets list', function () {
        expect(fn() => loadTargetsYaml($this->dir, "targets: []\n"))->toThrow(TargetsError::class);
    });

    test('defaults to an empty defaults object when omitted', function () {
        expect(loadTargetsYaml($this->dir, "targets:\n  - id: a\n    path: a\n")['defaults'])->toBe([]);
    });

    test('names the offending location of a schema violation (PHP addition)', function () {
        try {
            loadTargetsYaml($this->dir, "targets:\n  - id: a\n");
            throw new RuntimeException('expected a TargetsError');
        } catch (TargetsError $error) {
            expect($error->where)->toBe('targets.0.path')
                ->and($error->getMessage())->toStartWith('targets.yaml [targets.0.path]: ');
        }
        expect(fn() => loadTargetsYaml($this->dir, "targets: [unclosed\n"))
            ->toThrow(TargetsError::class, 'source file not found or unreadable')
            ->and(fn() => loadTargetsYaml($this->dir, ''))
            ->toThrow(TargetsError::class, 'targets.yaml [<root>]: ');
    });
});

describe('targetDriftOptions', function () {
    /** Build a resolved target from a spec, with a fixed absolute path. */
    $resolved = static fn(array $spec): array => ['spec' => $spec, 'absPath' => "/abs/{$spec['id']}"];

    test('plumbs the id, resolved version, and allowed deltas into the drift options', function () use ($resolved) {
        $opts = Targets::targetDriftOptions(
            $resolved([
                'id' => 'billing-api',
                'path' => 'billing-api',
                'canonical' => [
                    'version' => '1.0.1',
                    'allowedDeltas' => [['file' => '.php-cs-fixer.dist.php', 'reason' => 'wider line width']],
                ],
            ]),
            ['canonicalVersion' => '0.9.0'],
        );
        expect($opts['repoId'])->toBe('billing-api')
            // Per-repo canonical version overrides the fleet default.
            ->and($opts['canonicalVersion'])->toBe('1.0.1')
            ->and($opts['allowedDeltas'])->toBe([['file' => '.php-cs-fixer.dist.php', 'reason' => 'wider line width']]);
    });

    test('falls back to the fleet default canonical version when the target omits one', function () use ($resolved) {
        $opts = Targets::targetDriftOptions($resolved(['id' => 'a', 'path' => 'a']), ['canonicalVersion' => '2.3.4']);
        expect($opts['canonicalVersion'])->toBe('2.3.4')
            ->and($opts['repoId'])->toBe('a');
    });

    test('omits optional knobs the target does not set', function () use ($resolved) {
        $opts = Targets::targetDriftOptions($resolved(['id' => 'a', 'path' => 'a']), []);
        // With no version anywhere, drift falls through to the bundled set.
        expect($opts)->not->toHaveKey('canonicalVersion')
            ->and($opts)->not->toHaveKey('allowedDeltas');
    });
});
