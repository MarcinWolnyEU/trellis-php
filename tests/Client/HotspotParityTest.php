<?php

declare(strict_types=1);

/*
 * Port of src/client/hotspot-parity.test.ts — scoped hotspot surface
 * acceptance (docs/hotspot-identity.md, trellis-61d7): the identity controls
 * agree across saved comparison, CLI audit/compare, SDK and fleet (with
 * SQLite-resolved baselines); identified and ambiguous provenance survive
 * SQLite baseline resolution; historical reports without identity are read
 * while the transition is refused in human, JSON and Markdown output.
 *
 * PHP sources (conventions §6.2): a named function with eleven `if` returns
 * (CC 12) is an identified `function-declaration` hotspot; a class method
 * `run` is a `method` under a `class` scope; an unbound closure passed to
 * `array_map` is `ambiguous`/`anonymous`. The forty-copy corpus uses the
 * duplication fixtures' `repeatedSource()` (CC 25, 229 tokens, 27 lines per
 * copy → 1080 duplicated lines). CLI runs are real processes with an empty
 * PATH (no Git or project tools needed).
 */

use Trellis\Client\Client;
use Trellis\Compare\Load;
use Trellis\Contract\Report;
use Trellis\Report\AuditJson;
use Trellis\Store\AuditStore;
use Trellis\Store\Store;
use Trellis\Tests\Cli\Support\Cli;
use Trellis\Tests\Client\Support\Parity;
use Trellis\Tests\Metrics\Support\DuplicationFixtures;
use Trellis\Tests\Support\TempDir;

const HOTSPOT_POLICY = "policy:\n  failOnNew: [complexity.hotspot]\n";

function hotspotBody(): string
{
    $lines = [];
    for ($i = 0; $i < 11; $i++) {
        $lines[] = "    if (\$n === {$i}) return {$i};";
    }

    return implode("\n", $lines);
}

function namedHotspot(string $name): string
{
    return "function {$name}(int \$n): int\n{\n" . hotspotBody() . "\n    return -1;\n}\n";
}

function methodHotspot(string $name): string
{
    return "class {$name}\n{\n    public function run(int \$n): int\n    {\n" . hotspotBody() . "\n        return -1;\n    }\n}\n";
}

/** The forty-copy corpus's `a.php`, optionally with a leading comment line after the open tag. */
function repetitiveSource(string $comment = ''): string
{
    $source = DuplicationFixtures::repeatedSource('copy0');

    return $comment === '' ? $source : "<?php\n{$comment}\n" . substr($source, strlen("<?php\n"));
}

/** @return list<array{name: string, before: string, after: string, fails: bool, counts: list<int>, copies: int}> */
function hotspotControls(): array
{
    return [
        ['name' => 'forty-copy corpus with stable hotspot identities', 'before' => repetitiveSource(), 'after' => repetitiveSource('// unchanged functions below'), 'fails' => false, 'counts' => [0, 0, 40], 'copies' => 40],
        ['name' => 'comment-only shift', 'before' => "<?php\n" . namedHotspot('alpha') . namedHotspot('beta'), 'after' => "<?php\n// shift\n" . namedHotspot('alpha') . namedHotspot('beta'), 'fails' => false, 'counts' => [0, 0, 2], 'copies' => 0],
        ['name' => 'added gamma', 'before' => "<?php\n" . namedHotspot('alpha') . namedHotspot('beta'), 'after' => "<?php\n" . namedHotspot('alpha') . namedHotspot('beta') . namedHotspot('gamma'), 'fails' => true, 'counts' => [1, 0, 2], 'copies' => 0],
        ['name' => 'replacement beta', 'before' => "<?php\n" . namedHotspot('alpha'), 'after' => "<?php\n" . namedHotspot('beta'), 'fails' => true, 'counts' => [1, 1, 0], 'copies' => 0],
        ['name' => 'added B::run', 'before' => "<?php\n" . methodHotspot('A'), 'after' => "<?php\n" . methodHotspot('A') . methodHotspot('B'), 'fails' => true, 'counts' => [1, 0, 1], 'copies' => 0],
    ];
}

beforeEach(function () {
    $this->directory = TempDir::create('trellis-hotspot-surfaces-');
    $this->root = "{$this->directory}/workspace";
    mkdir($this->root);
    $this->configPath = "{$this->root}/trellis.yaml";
    file_put_contents($this->configPath, HOTSPOT_POLICY);
    $this->baselinePath = "{$this->directory}/baseline.json";
    $this->currentPath = "{$this->directory}/current.json";
    $this->db = "{$this->directory}/history.db";
    $this->cli = fn(array $args): array => Cli::spawn($args, ['PATH' => '', 'TRELLIS_DB' => $this->db]);
    $this->seed = function (string $source): array {
        file_put_contents("{$this->root}/a.php", $source);

        return Client::audit($this->root);
    };
    $this->persist = static function (string $path, array $report): void {
        $store = Store::openStore($path);
        try {
            $store->insertAuditRun($report);
        } finally {
            $store->close();
        }
    };
});

afterEach(function () {
    TempDir::remove($this->directory);
});

describe('scoped hotspot surface acceptance', function () {
    foreach (hotspotControls() as $control) {
        test("agrees on {$control['name']} across saved comparison, CLI, SDK and fleet", function () use ($control) {
            $extraFiles = [];
            for ($i = 1; $i < $control['copies']; $i++) {
                $extraFiles[] = "copy{$i}.php";
                file_put_contents("{$this->root}/copy{$i}.php", DuplicationFixtures::repeatedSource("copy{$i}"));
            }
            $baseline = ($this->seed)($control['before']);
            file_put_contents($this->baselinePath, AuditJson::renderAuditJson($baseline['report']));
            file_put_contents("{$this->root}/a.php", $control['after']);
            $sdk = Client::audit($this->root, ['baselinePath' => $this->baselinePath]);
            expect($sdk['policy']['failed'])->toBe($control['fails']);
            if ($control['copies'] > 0) {
                $metrics = $sdk['report']['metrics'];
                $clone = array_values(array_filter($sdk['report']['findings'], static fn(array $f): bool => $f['kind'] === 'duplication.clone-group'))[0];
                expect($metrics['duplication.groups.production'])->toMatchArray(['state' => 'complete', 'value' => 1])
                    ->and($metrics['duplication.duplicated-lines.production']['value'])->toBe(1080)
                    ->and($clone['facts'])->toMatchArray(['memberCount' => $control['copies'], 'tokenCount' => 229])
                    ->and($sdk['report']['score']['partial'])->toBeFalse();
            }

            file_put_contents($this->currentPath, AuditJson::renderAuditJson($sdk['report']));
            expect(Load::loadReportArtifact($this->baselinePath))->toEqual($baseline['report'])
                ->and(Load::loadReportArtifact($this->currentPath))->toEqual($sdk['report']);
            $saved = Client::compare($this->baselinePath, $this->currentPath, ['configPath' => $this->configPath]);
            expect($saved['policy'])->toEqual($sdk['policy']);
            $changes = $saved['comparison']['findings'];
            $count = static fn(array $findings): int => count(array_filter($findings, static fn(array $f): bool => $f['kind'] === 'complexity.hotspot'));
            expect([$count($changes['new']), $count($changes['resolved']), $count(array_column($changes['persistent'], 'current'))])
                ->toBe($control['counts']);

            $code = $control['fails'] ? 2 : 0;
            $audited = ($this->cli)(['audit', $this->root, '--baseline', $this->baselinePath, '--json', '--quiet']);
            expect($audited['code'])->toBe($code)
                ->and(Report::measurementPayload(Report::auditReport()->parse(Parity::json($audited['stdout']))))
                ->toEqual(Report::measurementPayload($sdk['report']));
            $compared = ($this->cli)(['compare', $this->baselinePath, $this->currentPath, '--config', $this->configPath, '--json']);
            expect($compared['code'])->toBe($code)
                ->and(Parity::json($compared['stdout']))->toEqual($saved['comparison']);
            if ($control['fails']) {
                $reasons = array_merge(...array_column($sdk['policy']['results'], 'reasons'));
                $reason = array_values(array_filter($reasons, static fn(array $r): bool => $r['code'] === 'new-finding'))[0];
                expect($audited['stderr'])->toContain($reason['message'])
                    ->and($compared['stderr'])->toContain($reason['message']);
            } else {
                expect($sdk['report']['metrics'])->toEqual($baseline['report']['metrics'])
                    ->and($sdk['report']['score'])->toEqual($baseline['report']['score']);
            }
            // Stateless surfaces have not created a DB, installed dependencies or touched the source.
            $entries = array_values(array_diff(scandir($this->root) ?: [], ['.', '..']));
            $expected = ['a.php', ...$extraFiles, 'trellis.yaml'];
            sort($entries);
            sort($expected);
            expect(file_exists($this->db))->toBeFalse()
                ->and($entries)->toBe($expected)
                ->and(file_get_contents("{$this->root}/a.php"))->toBe($control['after'])
                ->and(file_get_contents($this->configPath))->toBe(HOTSPOT_POLICY);

            // Each fleet resolves the same baseline from its own explicitly requested history DB.
            $targets = "{$this->directory}/targets.yaml";
            file_put_contents($targets, "targets:\n  - id: fixture\n    path: " . json_encode($this->root) . "\n");
            $sdkDb = "{$this->directory}/fleet-sdk.db";
            ($this->persist)($sdkDb, $baseline['report']);
            ($this->persist)($this->db, $baseline['report']);
            $fleet = Client::fleet($targets, ['history' => true, 'db' => $sdkDb]);
            $entry = $fleet['entries'][0];
            expect($entry['ok'])->toBeTrue()
                ->and($entry['policy'])->toEqual($sdk['policy'])
                ->and(Report::measurementPayload($entry['report']))->toEqual(Report::measurementPayload($sdk['report']))
                ->and(Client::assessFleet($fleet)['failed'])->toBe($control['fails']);
            $fleetCli = ($this->cli)(['fleet', '--targets', $targets, '--history', '--db', $this->db, '--json']);
            expect($fleetCli['code'])->toBe($code);
            $cliEntry = Parity::json($fleetCli['stdout'])['entries'][0];
            expect($cliEntry['ok'])->toBeTrue()
                ->and($cliEntry['policy'])->toEqual($sdk['policy'])
                ->and(Report::measurementPayload(Report::auditReport()->parse($cliEntry['report'])))
                ->toEqual(Report::measurementPayload($sdk['report']));
        });
    }

    test('preserves identified and ambiguous provenance through SQLite baseline resolution', function () {
        ($this->seed)("<?php\n" . namedHotspot('alpha') . "array_map(function (int \$n): int {\n" . hotspotBody() . "\n    return -1;\n}, \$values);\n");
        $first = Client::audit($this->root, ['history' => true, 'db' => $this->db]);
        $second = Client::audit($this->root, ['history' => true, 'db' => $this->db]);
        expect($second['baseline'])->toEqual($first['report'])
            // Anonymous identity never becomes persistent by singleton fallback.
            ->and($second['policy']['failed'])->toBeTrue();
        // Hotspot findings only: PHP's duplication engine also reports the two
        // identical bodies as a clone group (upstream's TS pair stays below the
        // token threshold), and that finding carries no identity.
        $hotspots = array_filter($first['report']['findings'], static fn(array $f): bool => $f['kind'] === 'complexity.hotspot');
        $states = array_values(array_map(static fn(array $f): ?string => $f['identity']['state'] ?? null, $hotspots));
        sort($states);
        expect($states)->toBe(['ambiguous', 'identified']);
        $store = Store::openStore($this->db);
        try {
            $rows = $store->auditRuns(AuditStore::repoIdentity($first['report']['repo']['root']));
            expect(array_map(AuditStore::storedAuditReport(...), $rows))->toEqual([$first['report'], $second['report']]);
        } finally {
            $store->close();
        }
    });

    test('reads historical reports without identity and exposes transition refusal in human and JSON output', function () {
        $modern = ($this->seed)("<?php\n" . namedHotspot('alpha'));
        foreach (['1.0.0', '1.1.0'] as $schemaVersion) {
            $historical = [
                ...$modern['report'],
                'schemaVersion' => $schemaVersion,
                'analyzerVersion' => '0.2.1',
                'findings' => array_map(static function (array $finding): array {
                    unset($finding['identity']);

                    return $finding;
                }, $modern['report']['findings']),
            ];
            if ($schemaVersion === '1.0.0') {
                unset($historical['evidence']);
            }
            file_put_contents($this->baselinePath, json_encode($historical, JSON_UNESCAPED_SLASHES));
            $loaded = Load::loadReportArtifact($this->baselinePath);
            expect($loaded['findings'][0])->not->toHaveKey('identity');
            file_put_contents($this->currentPath, AuditJson::renderAuditJson($modern['report']));
            $sdk = Client::compare($this->baselinePath, $this->currentPath, ['configPath' => $this->configPath]);
            expect($sdk['comparison']['compatibility']['comparable'])->toBeFalse()
                ->and($sdk['policy']['failed'])->toBeTrue();
            foreach ([[], ['--json'], ['--md']] as $mode) {
                $result = ($this->cli)(['compare', $this->baselinePath, $this->currentPath, '--config', $this->configPath, ...$mode]);
                expect($result['code'])->toBe(2)
                    ->and($result['stdout'])->toContain('fresh schema 1.2.0 baseline');
            }
            ($this->persist)($this->db, Report::auditReport()->parse($historical));
            $fresh = Client::audit($this->root, ['history' => true, 'db' => $this->db]);
            expect(($fresh['baseline']['schemaVersion'] ?? null) === $schemaVersion)->toBeFalse();
        }
    });
});
