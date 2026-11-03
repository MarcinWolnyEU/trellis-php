<?php

declare(strict_types=1);

use Trellis\Safeguards\Context;
use Trellis\Safeguards\PestArch;
use Trellis\Safeguards\ToolChecks;
use Trellis\Tests\Safeguards\Support\SafeguardFixtures as F;
use Trellis\Tests\Support\TempDir;

// No upstream test: ToolChecks has no upstream file. Evidence levels for the
// five tool-catalog safeguards, one surface kind at a time.

beforeEach(function () {
    $this->repo = TempDir::create('trellis-safeguards-');
    $this->result = fn(string $id): array => F::result($this->repo, $id);
});

afterEach(function () {
    TempDir::remove($this->repo);
});

describe('inspect', function () {
    test('reports every catalog id even for an empty repo', function () {
        $evidence = ToolChecks::inspect(Context::loadSafeguardContext($this->repo));
        expect(array_keys($evidence))->toBe([
            'architecture-check', 'dependency-check', 'security-check', 'code-quality-check', 'performance-check',
        ]);
        foreach ($evidence as $one) {
            expect($one['level'])->toBe('absent');
        }
    });
});

describe('config files', function () {
    test('a parseable config is configured and located at the file', function () {
        F::put($this->repo, 'deptrac.yaml', "deptrac:\n  paths: [src]\n");
        $result = ($this->result)('architecture-check');
        expect($result['evidence'])->toBe('configured')
            ->and($result['locations'])->toBe([['path' => 'deptrac.yaml']])
            ->and($result['notes'])->toContain('no CI-reachable invocation');
    });

    test('a config reached by a CI step is structurally-wired', function () {
        F::put($this->repo, 'depfile.yaml', "deptrac:\n  paths: [src]\n");
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['vendor/bin/deptrac analyse']));
        $result = ($this->result)('architecture-check');
        expect($result['evidence'])->toBe('structurally-wired')
            ->and($result['notes'])->toContain('.github/workflows/ci.yml line 7');
    });

    test('a config reached through a composer script chain is structurally-wired', function () {
        F::put($this->repo, 'phpbench.json', "{\"runner.bootstrap\": \"vendor/autoload.php\"}\n");
        F::put($this->repo, 'composer.json', F::manifest(['bench' => 'phpbench run --assert=x', 'ci' => ['@bench']]));
        F::put($this->repo, '.gitlab-ci.yml', "perf:\n  script:\n    - composer ci\n");
        $result = ($this->result)('performance-check');
        expect($result['evidence'])->toBe('structurally-wired')
            ->and($result['notes'])->toContain('.gitlab-ci.yml: ci → bench');
    });

    test('an unparseable yaml or json config is unknown', function () {
        F::put($this->repo, 'deptrac.yaml', "deptrac: [unclosed\n");
        F::put($this->repo, 'composer-require-checker.json', "{not json\n");
        F::put($this->repo, '.blackfire.yaml', "scenarios: [unclosed\n");
        expect(($this->result)('architecture-check')['evidence'])->toBe('unknown')
            ->and(($this->result)('architecture-check')['notes'])->toContain('is not parseable YAML')
            ->and(($this->result)('dependency-check')['evidence'])->toBe('unknown')
            ->and(($this->result)('dependency-check')['notes'])->toContain('is not parseable JSON')
            ->and(($this->result)('performance-check')['evidence'])->toBe('unknown');
    });

    test('an executable PHP config is unknown with a note and is never evaluated', function () {
        F::put($this->repo, 'rector.php', "<?php\nfile_put_contents(__DIR__ . '/evaluated', 'yes');\nreturn [];\n");
        F::put($this->repo, 'composer-unused.php', "<?php\nreturn fn() => 1;\n");
        $result = ($this->result)('code-quality-check');
        expect($result['evidence'])->toBe('unknown')
            ->and($result['notes'])->toContain('is executable PHP and is never evaluated')
            ->and(($this->result)('dependency-check')['evidence'])->toBe('unknown')
            ->and(file_exists($this->repo . '/evaluated'))->toBeFalse();
    });

    test('an executable config is outranked by a real invocation', function () {
        F::put($this->repo, 'rector.php', "<?php\nreturn [];\n");
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['vendor/bin/rector process --dry-run']));
        expect(($this->result)('code-quality-check')['evidence'])->toBe('structurally-wired');
    });

    test('a marker config without its marker contributes nothing', function () {
        F::put($this->repo, 'mago.toml', "[linter]\nenabled = true\n# [guard]\n");
        F::put($this->repo, 'phpstan.neon', "parameters:\n  level: 8\n# includes: vendor/phpat/phpat/extension.neon\n");
        expect(($this->result)('architecture-check')['evidence'])->toBe('absent');
    });

    test('mago guard config is configured, and wired by a mago guard step', function () {
        F::put($this->repo, 'mago.toml', "[guard]\nmode = \"structural\"\n");
        expect(($this->result)('architecture-check')['evidence'])->toBe('configured');
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['vendor/bin/mago guard']));
        expect(($this->result)('architecture-check')['evidence'])->toBe('structurally-wired');
    });

    test('the PHPat marker is the extension include, a phpat.test tag or a phpat parameters key, not a path or a comment that names it', function () {
        F::put($this->repo, 'phpstan.neon', "parameters:\n  excludePaths:\n    - tests/phpat/*\n");
        expect(($this->result)('architecture-check')['evidence'])->toBe('absent');
        foreach (["includes:\n  - vendor/phpat/phpat/extension.neon\n", "services:\n  - tags: [phpat.test]\n", "parameters:\n  phpat:\n    ignore_built_in_classes: false\n"] as $neon) {
            F::put($this->repo, 'phpstan.neon', $neon);
            expect(($this->result)('architecture-check')['evidence'])->toBe('configured');
        }
        F::put($this->repo, 'phpstan.neon', "# - vendor/phpat/phpat/extension.neon\n");
        expect(($this->result)('architecture-check')['evidence'])->toBe('absent');
    });

    test('phpat registered in the PHPStan neon is wired by a phpstan analyse step', function () {
        F::put($this->repo, 'phpstan.neon', "includes:\n  - vendor/phpat/phpat/extension.neon\nservices:\n  - class: A\n    tags: [phpat.test]\n");
        $configured = ($this->result)('architecture-check');
        expect($configured['evidence'])->toBe('configured')
            ->and($configured['locations'])->toBe([['path' => 'phpstan.neon']]);
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['vendor/bin/phpstan analyse']));
        expect(($this->result)('architecture-check')['evidence'])->toBe('structurally-wired');
    });

    test('a hosted service with no command stays configured', function () {
        F::put($this->repo, '.scrutinizer.yml', "checks:\n  php: true\n");
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['vendor/bin/phpunit']));
        expect(($this->result)('code-quality-check')['evidence'])->toBe('configured');
    });
});

describe('Pest arch', function () {
    beforeEach(function () {
        $this->arch = "<?php\n\narch('layers')->expect('App\\Domain')->not->toUse('App\\Http');\n";
        $this->suites = "<phpunit>\n  <testsuites>\n    <testsuite name=\"all\"><directory>tests</directory></testsuite>\n  </testsuites>\n</phpunit>\n";
    });

    test('an arch test file is configured, and wired by a CI Pest run whose configuration holds it', function () {
        F::put($this->repo, 'tests/ArchTest.php', $this->arch);
        $configured = ($this->result)('architecture-check');
        expect($configured['evidence'])->toBe('configured')
            ->and($configured['locations'])->toBe([['path' => 'tests/ArchTest.php']])
            ->and($configured['notes'])->toContain('Pest arch file tests/ArchTest.php exists; no CI-reachable Pest run of it found');
        F::put($this->repo, 'phpunit.xml.dist', $this->suites);
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['vendor/bin/pest --ci --parallel']));
        $wired = ($this->result)('architecture-check');
        expect($wired['evidence'])->toBe('structurally-wired')
            ->and($wired['notes'])->toContain('is run by a Pest run that CI reaches (.github/workflows/ci.yml line 7)');
    });

    test('a composer script running Pest wires it when CI reaches the script and hands it no arguments', function () {
        F::put($this->repo, 'tests/Unit/ArchTest.php', $this->arch);
        F::put($this->repo, 'phpunit.xml', $this->suites);
        F::put($this->repo, 'composer.json', F::manifest(['test' => ['Composer\\Config::disableProcessTimeout', 'pest'], 'ci' => ['@test']]));
        F::put($this->repo, '.gitlab-ci.yml', "test:\n  script:\n    - composer ci\n");
        expect(($this->result)('architecture-check')['notes'])->toContain('(.gitlab-ci.yml: ci → test)');
        F::put($this->repo, '.gitlab-ci.yml', "test:\n  script:\n    - composer ci -- --exclude-group=arch\n");
        $result = ($this->result)('architecture-check');
        expect($result['evidence'])->toBe('configured')
            ->and($result['notes'])->toContain('.gitlab-ci.yml line 3 hands arguments to a composer script');
    });

    test('an arch file outside every test suite of the configuration is configured', function () {
        F::put($this->repo, 'tests/Arch.php', $this->arch);
        F::put($this->repo, 'phpunit.xml.dist', $this->suites);
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['vendor/bin/pest']));
        expect(($this->result)('architecture-check')['evidence'])->toBe('configured');
        F::put($this->repo, 'phpunit.xml.dist', str_replace('<directory>', '<directory suffix=".php">', $this->suites));
        expect(($this->result)('architecture-check')['evidence'])->toBe('structurally-wired');
    });

    test('a CI Pest run that filters, selects a suite or a group, or excludes one is not a run of the file', function () {
        F::put($this->repo, 'tests/ArchTest.php', $this->arch);
        F::put($this->repo, 'phpunit.xml.dist', $this->suites);
        foreach (['--filter=Arch', '--testsuite=all', '--group=arch', '--exclude-group=arch', '--exclude-arch'] as $option) {
            F::put($this->repo, '.github/workflows/ci.yml', F::workflow(["vendor/bin/pest {$option}"]));
            expect(($this->result)('architecture-check')['evidence'])->toBe('configured', $option);
        }
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['vendor/bin/pest || true']));
        expect(($this->result)('architecture-check')['evidence'])->toBe('configured');
    });

    test('a commented-out arch call is no surface, and a skipped or todo one is configured', function () {
        F::put($this->repo, 'phpunit.xml.dist', $this->suites);
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['vendor/bin/pest']));
        F::put($this->repo, 'tests/ArchTest.php', "<?php\n\n// arch('layers')->expect('App')->toBeFinal();\n/* arch()->preset()->php(); */\n");
        expect(($this->result)('architecture-check')['evidence'])->toBe('absent');
        foreach (["arch('layers')->expect('App')->toBeFinal()->skip();", "arch('layers')->todo();"] as $call) {
            F::put($this->repo, 'tests/ArchTest.php', "<?php\n\n{$call}\n");
            $result = ($this->result)('architecture-check');
            expect($result['evidence'])->toBe('configured')
                ->and($result['notes'])->toContain('so no run of it is credited');
        }
    });

    test('a tests/Pest.php that may skip every test keeps the file configured', function () {
        F::put($this->repo, 'tests/ArchTest.php', $this->arch);
        F::put($this->repo, 'phpunit.xml.dist', $this->suites);
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['vendor/bin/pest']));
        F::put($this->repo, 'tests/Pest.php', "<?php\n\nuses()->beforeEach(fn () => \$this->markTestSkipped())->in(__DIR__);\n");
        expect(($this->result)('architecture-check')['notes'])->toContain("tests/Pest.php has 'markTestSkipped'");
    });

    test('an arch file over the size the tokens are read for is unknown', function () {
        F::put($this->repo, 'tests/ArchTest.php', $this->arch . '// ' . str_repeat('x', PestArch::MAX_BYTES));
        expect(($this->result)('architecture-check')['evidence'])->toBe('unknown');
    });

    test('an arch file is found only by its exact name, as on a CI runner', function () {
        foreach (['tests/archtest.php', 'Tests/ArchTest.php', 'tests/unit/ArchTest.php'] as $file) {
            $repo = TempDir::create('trellis-safeguards-');
            F::put($repo, $file, $this->arch);
            F::put($repo, 'phpunit.xml', $this->suites);
            F::put($repo, '.github/workflows/ci.yml', F::workflow(['vendor/bin/pest']));
            expect(F::result($repo, 'architecture-check')['evidence'])->toBe('absent', $file);
            TempDir::remove($repo);
        }
    });

    test('a configuration that stops on a result that passes the run keeps the file configured', function () {
        F::put($this->repo, 'tests/ArchTest.php', $this->arch);
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['vendor/bin/pest']));
        F::put($this->repo, 'phpunit.xml', str_replace('<phpunit>', '<phpunit stopOnSkipped="true" executionOrder="random">', $this->suites));
        expect(($this->result)('architecture-check')['evidence'])->toBe('configured');
        F::put($this->repo, 'phpunit.xml', str_replace('<phpunit>', '<phpunit stopOnSkipped="true" failOnAllIssues="true">', $this->suites));
        expect(($this->result)('architecture-check')['evidence'])->toBe('structurally-wired');
    });

    test('a helper, an expectation or a dataset that may end every run keeps the file configured', function () {
        F::put($this->repo, 'tests/ArchTest.php', $this->arch);
        F::put($this->repo, 'phpunit.xml', $this->suites);
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['vendor/bin/pest']));
        F::put($this->repo, 'tests/Datasets/Users.php', "<?php\n\nexit(0);\n");
        $result = ($this->result)('architecture-check');
        expect($result['evidence'])->toBe('configured')
            ->and($result['notes'])->toContain("but tests/Datasets/Users.php has 'exit', which may skip, filter or end the tests, so no run of it is credited");
    });

    test('a method called by a name that is not read, or an unqualified call in a namespace, keeps the file configured', function () {
        F::put($this->repo, 'phpunit.xml', $this->suites);
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['vendor/bin/pest']));
        F::put($this->repo, 'tests/ArchTest.php', $this->arch . "test('focus', fn () => expect(1)->toBe(1))->{'only'}();\n");
        expect(($this->result)('architecture-check')['notes'])->toContain("it calls a method by a name that is not read ('->{')");
        F::put($this->repo, 'tests/ArchTest.php', str_replace("<?php\n", "<?php\n\nnamespace Tests;\n", $this->arch));
        expect(($this->result)('architecture-check')['notes'])->toContain('an unqualified arch() call in a namespace');
        F::put($this->repo, 'tests/ArchTest.php', str_replace("<?php\n", "<?php\n\nnamespace Tests;\n\nuse function Pest\\arch;\n", $this->arch));
        expect(($this->result)('architecture-check')['evidence'])->toBe('structurally-wired');
    });
});

describe('commands', function () {
    test('a composer script running the tool is configured at its line', function () {
        F::put($this->repo, 'composer.json', F::manifest(['arch' => 'deptrac analyse', 'audit:deps' => 'composer audit']));
        $architecture = ($this->result)('architecture-check');
        expect($architecture['evidence'])->toBe('configured')
            ->and($architecture['locations'][0]['path'])->toBe('composer.json')
            ->and($architecture['locations'][0]['range']['start']['line'])->toBe(4)
            ->and($architecture['notes'])->toContain("deptrac: script 'arch' runs it; no CI workflow references the script")
            ->and(($this->result)('security-check')['evidence'])->toBe('configured');
    });

    test('a CI-reachable script is structurally-wired and the note names the tool and chain', function () {
        F::put($this->repo, 'composer.json', F::manifest(['arch' => 'deptrac analyse', 'verify' => ['@arch']]));
        F::put($this->repo, '.circleci/config.yml', "jobs:\n  build:\n    steps:\n      - run: composer verify\n");
        $result = ($this->result)('architecture-check');
        expect($result['evidence'])->toBe('structurally-wired')
            ->and($result['notes'])->toContain("deptrac: script 'arch' runs it and is reached from CI (.circleci/config.yml: verify → arch)");
    });

    test('a CI step running the tool is wired and located at its line, even without composer.json', function () {
        F::put($this->repo, '.travis.yml', "script:\n- composer validate --strict\n- vendor/bin/phpunit\n");
        $result = ($this->result)('dependency-check');
        expect($result['evidence'])->toBe('structurally-wired')
            ->and($result['locations'])->toBe([['path' => '.travis.yml', 'range' => ['start' => ['line' => 2], 'end' => ['line' => 2]]]]);
    });

    test('one command can be a test and an architecture check', function () {
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['vendor/bin/phpunit && vendor/bin/deptrac analyse']));
        expect(($this->result)('test-script')['evidence'])->toBe('structurally-wired')
            ->and(($this->result)('architecture-check')['evidence'])->toBe('structurally-wired');
    });

    test('a CI step running zap.sh -autorun is a ZAP scan', function () {
        F::put($this->repo, '.github/workflows/zap.yml', F::workflow(['/zap/zap.sh -autorun plan.yaml']));
        expect(($this->result)('security-check')['evidence'])->toBe('structurally-wired');
    });

    test('a script that is merely named after the tool is not the tool', function () {
        F::put($this->repo, 'composer.json', F::manifest(['deptrac' => 'echo hi', 'rector' => 'echo hi']));
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['composer deptrac', 'composer rector']));
        expect(($this->result)('architecture-check')['evidence'])->toBe('absent')
            ->and(($this->result)('code-quality-check')['evidence'])->toBe('absent');
    });

    test('installing a tool or asking for its version is not an invocation', function () {
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow([
            'phive install deptrac', 'pip install sqlmap', 'vendor/bin/rector --version', 'composer require --dev rector/rector',
        ]));
        foreach (['architecture-check', 'security-check', 'code-quality-check'] as $id) {
            expect(($this->result)($id)['evidence'])->toBe('absent');
        }
    });

    test('dependency presence alone is never evidence', function () {
        F::put($this->repo, 'composer.json', json_encode([
            'require-dev' => ['deptrac/deptrac' => '^3', 'rector/rector' => '^2', 'phpbench/phpbench' => '^1', 'composer/composer' => '^2'],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        foreach (['architecture-check', 'dependency-check', 'security-check', 'code-quality-check', 'performance-check'] as $id) {
            expect(($this->result)($id)['evidence'])->toBe('absent');
        }
    });
});

describe('actions', function () {
    test('a ZAP action in CI is structurally-wired and located at the workflow', function () {
        F::put($this->repo, '.github/workflows/zap.yml', F::workflowOfSteps("      - uses: zaproxy/action-baseline@v0.15.0\n        with:\n          fail_action: true\n"));
        $result = ($this->result)('security-check');
        expect($result['evidence'])->toBe('structurally-wired')
            ->and($result['locations'])->toBe([['path' => '.github/workflows/zap.yml']]);
    });

    test('the ZAP automation framework action is a scan', function () {
        F::put($this->repo, '.github/workflows/zap.yml', F::workflowOfSteps("      - uses: zaproxy/action-af@v0.1.0 # automation\n        with:\n          fail_action: true\n"));
        expect(($this->result)('security-check')['evidence'])->toBe('structurally-wired');
    });

    test('the ZAP shared library is not a scan', function () {
        F::put($this->repo, '.github/workflows/zap.yml', F::workflow([], ['zaproxy/actions-common@main']));
        expect(($this->result)('security-check')['evidence'])->toBe('absent');
    });
});

describe('roave/security-advisories', function () {
    test('is configured at the package line in require-dev and never wired', function () {
        F::put($this->repo, 'composer.json', implode("\n", [
            '{',
            '    "name": "demo/demo",',
            '    "require": {',
            '        "php": "^8.3"',
            '    },',
            '    "require-dev": {',
            '        "phpunit/phpunit": "^11",',
            '        "roave/security-advisories": "dev-latest"',
            '    }',
            '}',
        ]));
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['composer install']));
        $result = ($this->result)('security-check');
        expect($result['evidence'])->toBe('configured')
            ->and($result['locations'])->toBe([['path' => 'composer.json', 'range' => ['start' => ['line' => 8], 'end' => ['line' => 8]]]]);
    });

    test('also counts in require', function () {
        F::put($this->repo, 'composer.json', "{\n    \"require\": {\n        \"roave/security-advisories\": \"dev-latest\"\n    }\n}\n");
        expect(($this->result)('security-check')['evidence'])->toBe('configured');
    });
});

describe('unparseable composer.json', function () {
    test('is unknown for every catalog id that has no other surface', function () {
        F::put($this->repo, 'composer.json', '{ not json');
        F::put($this->repo, 'deptrac.yaml', "deptrac:\n  paths: [src]\n");
        $architecture = ($this->result)('architecture-check');
        expect($architecture['evidence'])->toBe('configured')
            ->and($architecture['locations'])->toBe([['path' => 'deptrac.yaml']]);
        foreach (['dependency-check', 'security-check', 'code-quality-check', 'performance-check'] as $id) {
            $result = ($this->result)($id);
            expect($result['evidence'])->toBe('unknown')
                ->and($result['locations'])->toBe([['path' => 'composer.json']])
                ->and($result['notes'])->toContain('composer.json is unparseable');
        }
    });
});

describe('matchesAnyTool and matchesAnyAction', function () {
    test('see catalog commands and actions only', function () {
        expect(ToolChecks::matchesAnyTool('vendor/bin/deptrac'))->toBeTrue()
            ->and(ToolChecks::matchesAnyTool('composer audit'))->toBeTrue()
            ->and(ToolChecks::matchesAnyTool('composer audit --version'))->toBeFalse()
            ->and(ToolChecks::matchesAnyTool('vendor/bin/phpunit'))->toBeFalse()
            ->and(ToolChecks::matchesAnyAction('zaproxy/action-full-scan@v1'))->toBeTrue()
            ->and(ToolChecks::matchesAnyAction('actions/checkout@v6'))->toBeFalse();
    });
});
