<?php

declare(strict_types=1);

namespace Trellis\Tests\Standards\DriftTest;

use RuntimeException;
use Trellis\Standards\Drift;
use Trellis\Standards\DriftError;
use Trellis\Standards\Manifest;
use Trellis\Support\Json;
use Trellis\Support\Path;
use Trellis\Tests\Safeguards\Support\Links;
use Trellis\Tests\Support\TempDir;

/** Port of src/standards/drift.test.ts, with the PHP canonical set as fixtures. */

/** Write `$content` at `$rel` under `$root`, creating parent dirs. */
function writeAt(string $root, string $rel, string $content): void
{
    TempDir::write($root, [$rel => $content]);
}

/** Seed a fresh temp repo whose files are the exact canonical bytes (a clean repo). */
function cleanRepo(): string
{
    $root = TempDir::create('trellis-drift-');
    foreach (Manifest::loadManifest()['files'] as $file) {
        writeAt($root, $file['path'], Manifest::readCanonical($file['path']));
    }

    return $root;
}

/** The FileDrift for `$path` in a drift run over `$root`. */
function fileState(string $root, string $path, ?array $allowedDeltas = null): array
{
    $report = Drift::driftRepo($root, $allowedDeltas !== null ? ['allowedDeltas' => $allowedDeltas] : []);
    foreach ($report['files'] as $file) {
        if ($file['path'] === $path) {
            return $file;
        }
    }
    throw new RuntimeException("no drift result for {$path}");
}

/** Run `$fn` against a fresh clean repo, always cleaning up the temp dir. */
function withRepo(callable $fn): void
{
    $root = cleanRepo();
    try {
        $fn($root);
    } finally {
        TempDir::remove($root);
    }
}

/** True when any divergence has the given path (and kind, when given). */
function hasDivergence(array $file, string $path, ?string $kind = null): bool
{
    foreach ($file['divergences'] as $d) {
        if ($d['path'] === $path && ($kind === null || $d['kind'] === $kind)) {
            return true;
        }
    }

    return false;
}

/** The canonical `.jscpd.json`, decoded with objects kept as objects. */
function canonJson(): object
{
    return json_decode(Manifest::readCanonical('.jscpd.json'), false, 512, JSON_THROW_ON_ERROR);
}

describe('driftRepo (clean repo)', function () {
    test('every canonical file matches when the repo is a verbatim copy', function () {
        withRepo(function (string $root) {
            $report = Drift::driftRepo($root);
            $drifted = array_values(array_filter($report['files'], static fn(array $f): bool => $f['state'] !== 'match'));
            expect($drifted)->toBe([])
                ->and($report['summary']['match'])->toBe(count(Manifest::loadManifest()['files']));
        });
    });

    test('reports the resolved canonical version and repo basename', function () {
        withRepo(function (string $root) {
            $report = Drift::driftRepo($root);
            expect($report['canonicalVersion'])->toBe(Manifest::loadManifest()['version'])
                ->and($report['repo'])->toBe(Path::basename($root))
                ->and(strlen($report['repo']))->toBeGreaterThan(0)
                ->and(Drift::driftRepo($root, ['repoId' => 'fleet-id'])['repo'])->toBe('fleet-id');
        });
    });

    test('summary counts sum to the number of canonical files', function () {
        withRepo(function (string $root) {
            $s = Drift::driftRepo($root)['summary'];
            expect(array_keys($s))->toBe(['match', 'allowed-delta', 'drift', 'missing', 'extra'])
                ->and(array_sum($s))->toBe(count(Manifest::loadManifest()['files']));
        });
    });

    test('a re-run on an unchanged tree is byte-identical', function () {
        withRepo(function (string $root) {
            expect(Json::pretty(Drift::driftRepo($root)))->toBe(Json::pretty(Drift::driftRepo($root)));
        });
    });
});

describe('reads that stay inside the repository (trellis-php hardening)', function () {
    test('a target file over the size cap is drift and never read', function () {
        withRepo(function (string $root) {
            file_put_contents($root . '/phpstan.neon.dist', str_repeat('#', Drift::MAX_TARGET_BYTES + 1));
            $file = fileState($root, 'phpstan.neon.dist');
            expect($file['state'])->toBe('drift')
                ->and($file['divergences'])->toBe([['path' => '', 'kind' => 'changed', 'detail' => 'is larger than ' . Drift::MAX_TARGET_BYTES . ' bytes; not read']]);
        });
    });

    test('a target file that links outside the repository is drift and never read', function () {
        withRepo(function (string $root) {
            $outside = TempDir::create('trellis-drift-outside-');
            try {
                copy($root . '/phpstan.neon.dist', $outside . '/phpstan.neon.dist');
                unlink($root . '/phpstan.neon.dist');
                Links::orSkip($outside . '/phpstan.neon.dist', $root . '/phpstan.neon.dist');
                $file = fileState($root, 'phpstan.neon.dist');
                expect($file['state'])->toBe('drift')
                    ->and($file['divergences'][0]['detail'])->toBe('resolves outside the repository; not read');
            } finally {
                TempDir::remove($outside);
            }
        });
    });
});

describe('missing state', function () {
    test('a deleted canonical file reports missing', function () {
        withRepo(function (string $root) {
            unlink($root . '/phpstan.neon.dist');
            $file = fileState($root, 'phpstan.neon.dist');
            expect($file['state'])->toBe('missing')
                ->and($file['divergences'])->toBe([]);
        });
    });

    test('a directory in place of a canonical file reports missing', function () {
        withRepo(function (string $root) {
            unlink($root . '/.jscpd.json');
            mkdir($root . '/.jscpd.json');
            expect(fileState($root, '.jscpd.json')['state'])->toBe('missing');
        });
    });
});

describe('exact matcher', function () {
    $hookPath = 'scripts/hooks/pre-commit';

    test('a byte-identical hook matches', function () use ($hookPath) {
        withRepo(function (string $root) use ($hookPath) {
            expect(fileState($root, $hookPath)['state'])->toBe('match');
        });
    });

    test('any byte change is drift (no subset tolerance)', function () use ($hookPath) {
        withRepo(function (string $root) use ($hookPath) {
            writeAt($root, $hookPath, Manifest::readCanonical($hookPath) . "\n# local tweak\n");
            $file = fileState($root, $hookPath);
            expect($file['state'])->toBe('drift')
                ->and($file['divergences'][0]['path'])->toBe('');
        });
    });

    test('line-ending changes are byte changes', function () use ($hookPath) {
        withRepo(function (string $root) use ($hookPath) {
            writeAt($root, $hookPath, str_replace("\n", "\r\n", Manifest::readCanonical($hookPath)));
            expect(fileState($root, $hookPath)['state'])->toBe('drift');
        });
    });

    test('a whole-file allowed delta downgrades exact drift to allowed-delta', function () use ($hookPath) {
        withRepo(function (string $root) use ($hookPath) {
            writeAt($root, $hookPath, "#!/usr/bin/env bash\necho custom\n");
            $file = fileState($root, $hookPath, [['file' => $hookPath, 'reason' => 'custom gate']]);
            expect($file['state'])->toBe('allowed-delta')
                ->and($file['allowedBy'][0]['reason'])->toBe('custom gate');
        });
    });
});

describe('text matcher', function () {
    $neonPath = 'phpstan.neon.dist';

    test('whitespace-only changes still match (normalized text)', function () use ($neonPath) {
        withRepo(function (string $root) use ($neonPath) {
            writeAt($root, $neonPath, Manifest::readCanonical($neonPath) . "   \n\n\n");
            expect(fileState($root, $neonPath)['state'])->toBe('match');
        });
    });

    test('a CRLF checkout still matches', function () use ($neonPath) {
        withRepo(function (string $root) use ($neonPath) {
            writeAt($root, $neonPath, str_replace("\n", "\r\n", Manifest::readCanonical($neonPath)));
            expect(fileState($root, $neonPath)['state'])->toBe('match');
        });
    });

    test('a content change is drift', function () use ($neonPath) {
        withRepo(function (string $root) use ($neonPath) {
            writeAt($root, $neonPath, "# entirely different comment\n");
            expect(fileState($root, $neonPath)['state'])->toBe('drift');
        });
    });

    test('executable PHP config is compared as text and never executed', function () {
        withRepo(function (string $root) {
            $marker = $root . '/executed.txt';
            $payload = "<?php\nfile_put_contents(" . var_export($marker, true) . ", 'ran');\nreturn [];\n";
            writeAt($root, '.php-cs-fixer.dist.php', $payload);
            $file = fileState($root, '.php-cs-fixer.dist.php');
            expect($file['state'])->toBe('drift')
                ->and($file['divergences'])->toBe([
                    ['path' => '', 'kind' => 'changed', 'detail' => 'normalized text differs from canonical'],
                ])
                ->and(file_exists($marker))->toBeFalse();
        });
    });
});

describe('json-subset matcher', function () {
    $jsonPath = '.jscpd.json';

    test('extra top-level keys read as extra, not drift', function () use ($jsonPath) {
        withRepo(function (string $root) use ($jsonPath) {
            $canon = canonJson();
            $canon->output = 'build/jscpd';
            writeAt($root, $jsonPath, json_encode($canon, JSON_UNESCAPED_SLASHES));
            $file = fileState($root, $jsonPath);
            expect($file['state'])->toBe('extra')
                ->and(hasDivergence($file, 'output', 'added'))->toBeTrue();
        });
    });

    test('a changed canonical value is drift at the structural path', function () use ($jsonPath) {
        withRepo(function (string $root) use ($jsonPath) {
            $canon = canonJson();
            $canon->formatsExts->php = ['php', 'inc'];
            writeAt($root, $jsonPath, json_encode($canon, JSON_UNESCAPED_SLASHES));
            $file = fileState($root, $jsonPath);
            expect($file['state'])->toBe('drift')
                ->and(hasDivergence($file, 'formatsExts.php'))->toBeTrue();
        });
    });

    test('a missing canonical key is drift', function () use ($jsonPath) {
        withRepo(function (string $root) use ($jsonPath) {
            $canon = canonJson();
            unset($canon->formatsExts);
            writeAt($root, $jsonPath, json_encode($canon, JSON_UNESCAPED_SLASHES));
            $file = fileState($root, $jsonPath);
            expect($file['state'])->toBe('drift')
                ->and(hasDivergence($file, 'formatsExts', 'missing'))->toBeTrue();
        });
    });

    test('numbers compare by value (100 equals 1.0e2) and key order is irrelevant', function () use ($jsonPath) {
        withRepo(function (string $root) use ($jsonPath) {
            $canon = (array) canonJson();
            $reordered = array_reverse($canon, true);
            $text = str_replace('"minTokens":100', '"minTokens":1.0e2', json_encode($reordered, JSON_UNESCAPED_SLASHES));
            writeAt($root, $jsonPath, $text);
            expect(fileState($root, $jsonPath)['state'])->toBe('match');
        });
    });

    test('an empty object is not an empty array', function () use ($jsonPath) {
        withRepo(function (string $root) use ($jsonPath) {
            $text = str_replace('"formatsExts":{"php":["php"]}', '"formatsExts":[]', json_encode(canonJson(), JSON_UNESCAPED_SLASHES));
            writeAt($root, $jsonPath, $text);
            $file = fileState($root, $jsonPath);
            expect($file['state'])->toBe('drift')
                ->and($file['divergences'])->toBe([
                    ['path' => 'formatsExts', 'kind' => 'changed', 'detail' => 'formatsExts differs from canonical'],
                ]);
        });
    });

    test('a structural-path allowed delta whitelists exactly that path', function () use ($jsonPath) {
        withRepo(function (string $root) use ($jsonPath) {
            $canon = canonJson();
            $canon->formatsExts->php = ['php', 'inc'];
            writeAt($root, $jsonPath, json_encode($canon, JSON_UNESCAPED_SLASHES));
            $file = fileState($root, $jsonPath, [
                ['file' => $jsonPath, 'paths' => ['formatsExts'], 'reason' => 'legacy .inc sources'],
            ]);
            expect($file['state'])->toBe('allowed-delta');
        });
    });

    test('a structural-path delta on the wrong path leaves drift', function () use ($jsonPath) {
        withRepo(function (string $root) use ($jsonPath) {
            $canon = canonJson();
            $canon->formatsExts->php = ['php', 'inc'];
            writeAt($root, $jsonPath, json_encode($canon, JSON_UNESCAPED_SLASHES));
            $file = fileState($root, $jsonPath, [
                ['file' => $jsonPath, 'paths' => ['ignore'], 'reason' => 'unrelated'],
            ]);
            expect($file['state'])->toBe('drift');
        });
    });

    test('a path prefix only covers dotted descendants', function () use ($jsonPath) {
        withRepo(function (string $root) use ($jsonPath) {
            $canon = canonJson();
            $canon->formatsExts->php = ['php', 'inc'];
            writeAt($root, $jsonPath, json_encode($canon, JSON_UNESCAPED_SLASHES));
            $file = fileState($root, $jsonPath, [
                ['file' => $jsonPath, 'paths' => ['formats'], 'reason' => 'not a dotted prefix'],
            ]);
            expect($file['state'])->toBe('drift');
        });
    });

    test('invalid JSON in the target is whole-file drift', function () use ($jsonPath) {
        withRepo(function (string $root) use ($jsonPath) {
            writeAt($root, $jsonPath, '{ not json');
            $file = fileState($root, $jsonPath);
            expect($file['state'])->toBe('drift')
                ->and($file['divergences'][0])->toBe(['path' => '', 'kind' => 'changed', 'detail' => 'target is not valid JSON']);
        });
    });
});

describe('yaml-subset matcher', function () {
    $yamlPath = '.github/dependabot.yml';

    test('a verbatim YAML file matches', function () use ($yamlPath) {
        withRepo(function (string $root) use ($yamlPath) {
            expect(fileState($root, $yamlPath)['state'])->toBe('match');
        });
    });

    test('a changed scalar is drift', function () use ($yamlPath) {
        withRepo(function (string $root) use ($yamlPath) {
            $text = Manifest::readCanonical($yamlPath);
            writeAt($root, $yamlPath, str_replace('version: 2', 'version: 9', $text));
            $file = fileState($root, $yamlPath);
            expect($file['state'])->toBe('drift')
                ->and(hasDivergence($file, 'version', 'changed'))->toBeTrue();
        });
    });

    test('an added top-level key reads as extra', function () use ($yamlPath) {
        withRepo(function (string $root) use ($yamlPath) {
            $text = Manifest::readCanonical($yamlPath) . "registries:\n  private:\n    type: composer-repository\n";
            writeAt($root, $yamlPath, $text);
            $file = fileState($root, $yamlPath);
            expect($file['state'])->toBe('extra')
                ->and(hasDivergence($file, 'registries', 'added'))->toBeTrue();
        });
    });

    test('comments, CRLF and a byte-order mark do not change the parsed document', function () use ($yamlPath) {
        withRepo(function (string $root) use ($yamlPath) {
            $text = "\u{FEFF}# local note\n" . str_replace("\n", "\r\n", Manifest::readCanonical($yamlPath)) . "\t\n";
            writeAt($root, $yamlPath, $text);
            expect(fileState($root, $yamlPath)['state'])->toBe('match');
        });
    });

    test('unparseable or document-free YAML is whole-file drift', function () use ($yamlPath) {
        withRepo(function (string $root) use ($yamlPath) {
            foreach (["updates: [\n", '', "   \n"] as $text) {
                writeAt($root, $yamlPath, $text);
                expect(fileState($root, $yamlPath)['divergences'])->toBe([
                    ['path' => '', 'kind' => 'changed', 'detail' => 'target is not valid YAML'],
                ]);
            }
            writeAt($root, $yamlPath, "# only a comment\n"); // js-yaml: an explicit null document
            expect(fileState($root, $yamlPath)['divergences'])->toBe([
                ['path' => '', 'kind' => 'changed', 'detail' => 'value differs from canonical'],
            ]);
        });
    });
});

describe('template matcher', function () {
    $tmplPath = 'AGENTS.md';

    test('a doc with every required section matches (tokens filled in)', function () use ($tmplPath) {
        withRepo(function (string $root) use ($tmplPath) {
            // The verbatim canonical AGENTS.md retains all its own headings.
            expect(['match', 'extra'])->toContain(fileState($root, $tmplPath)['state']);
        });
    });

    test('dropping a required section is drift', function () use ($tmplPath) {
        withRepo(function (string $root) use ($tmplPath) {
            $text = (string) preg_replace('/^## Conventions$/m', '## Renamed', Manifest::readCanonical($tmplPath));
            writeAt($root, $tmplPath, $text);
            $file = fileState($root, $tmplPath);
            expect($file['state'])->toBe('drift')
                ->and(hasDivergence($file, 'section:conventions'))->toBeTrue();
        });
    });

    test('an added section reads as extra', function () use ($tmplPath) {
        withRepo(function (string $root) use ($tmplPath) {
            writeAt($root, $tmplPath, Manifest::readCanonical($tmplPath) . "\n## Local Extras\n\nstuff\n");
            $file = fileState($root, $tmplPath);
            expect($file['state'])->toBe('extra')
                ->and(hasDivergence($file, 'section:local extras'))->toBeTrue();
        });
    });

    test('headings compare case- and whitespace-insensitively; fenced and ### headings are ignored', function () use ($tmplPath) {
        withRepo(function (string $root) use ($tmplPath) {
            $text = (string) preg_replace('/^## Mission$/m', "##   MISSION \t", Manifest::readCanonical($tmplPath));
            $text .= "\n```md\n## Not A Section\n```\n\n### Sub Heading\n";
            writeAt($root, $tmplPath, str_replace("\n", "\r\n", $text));
            expect(fileState($root, $tmplPath)['state'])->toBe('match');
        });
    });

    test('a missing template section can be whitelisted by section path', function () use ($tmplPath) {
        withRepo(function (string $root) use ($tmplPath) {
            $text = (string) preg_replace('/^## Conventions$/m', '## Renamed', Manifest::readCanonical($tmplPath));
            writeAt($root, $tmplPath, $text);
            $file = fileState($root, $tmplPath, [
                ['file' => $tmplPath, 'paths' => ['section:conventions'], 'reason' => 'merged into README'],
            ]);
            expect($file['state'])->toBe('allowed-delta')
                ->and($file['divergences'])->toBe([
                    ['path' => 'section:conventions', 'kind' => 'missing', 'detail' => 'required section absent'],
                ]);
        });
    });
});

describe('template tokens', function () {
    test('<<TOKEN>> headings act as wildcards', function () {
        $dir = TempDir::create('trellis-drift-tokens-');
        $repo = TempDir::create('trellis-drift-repo-');
        try {
            $doc = "# Doc\n\n## Replaceable tokens\n\n## About <<REPO_NAME>>\n\n## Usage\n";
            TempDir::write($dir, ['canonical/DOC.md.canon' => $doc]);
            file_put_contents($dir . '/manifest.yaml', "version: \"1.0.0\"\nfiles:\n  - path: DOC.md\n    version: \"1.0.0\"\n"
                . '    hash: "' . Manifest::hashContent($doc) . "\"\n    matcher: template\n");
            TempDir::write($repo, ['DOC.md' => "# Doc\n\n## About ledger\n\n## Usage\n"]);
            $opts = ['manifestDir' => $dir, 'canonicalDir' => $dir . '/canonical'];
            $file = Drift::driftRepo($repo, $opts)['files'][0];
            // The filled-in heading satisfies the wildcard but is not literally canonical: extra.
            expect($file['state'])->toBe('extra')
                ->and($file['divergences'])->toBe([
                    ['path' => 'section:about ledger', 'kind' => 'added', 'detail' => 'target-only section'],
                ]);
            TempDir::write($repo, ['DOC.md' => "# Doc\n\n## Usage\n"]);
            expect(Drift::driftRepo($repo, $opts)['files'][0]['divergences'])->toBe([
                ['path' => 'section:about <<repo_name>>', 'kind' => 'missing', 'detail' => 'required section absent'],
            ]);
        } finally {
            TempDir::remove($dir);
            TempDir::remove($repo);
        }
    });
});

describe('resolveCanonicalVersion', function () {
    test('per-repo override wins over default and fallback', function () {
        expect(Drift::resolveCanonicalVersion('2.0.0', '1.5.0', '1.0.0'))->toBe('2.0.0');
    });

    test('default is used when there is no per-repo override', function () {
        expect(Drift::resolveCanonicalVersion(null, '1.5.0', '1.0.0'))->toBe('1.5.0');
    });

    test('fallback is used when neither override nor default is set', function () {
        expect(Drift::resolveCanonicalVersion(null, null, '1.0.0'))->toBe('1.0.0');
    });
});

describe('driftRepo (version resolution)', function () {
    test('an unbundled canonical version throws DriftError', function () {
        withRepo(function (string $root) {
            expect(fn() => Drift::driftRepo($root, ['canonicalVersion' => '9.9.9']))
                ->toThrow(DriftError::class, 'canonical version 9.9.9 is not bundled (have 1.0.1)');
        });
    });

    test('requesting the bundled version succeeds', function () {
        withRepo(function (string $root) {
            $version = Manifest::loadManifest()['version'];
            expect(Drift::driftRepo($root, ['canonicalVersion' => $version])['canonicalVersion'])->toBe($version);
        });
    });
});
