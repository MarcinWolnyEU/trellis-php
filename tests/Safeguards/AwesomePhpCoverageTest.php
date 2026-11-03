<?php

declare(strict_types=1);

use Trellis\Safeguards\Inspect;
use Trellis\Tests\Safeguards\Support\Levels;
use Trellis\Tests\Safeguards\Support\SafeguardFixtures as F;
use Trellis\Tests\Support\TempDir;

// No upstream test: the awesome-php coverage pin (docs/parity/safeguards.md,
// "awesome-php coverage"). One row per relevant entry of
// https://github.com/ziadoz/awesome-php at commit 2a84423 — a tool that acts as
// a hook, check or CI enforcement point — with a sample command or config file,
// run through Inspect::inspectSafeguards on a temp repo. Runtime libraries,
// installers and hosted monitoring are not rows; see the excluded table there.

/** @return array<string, string> a GitHub workflow running `$command` */
function awesomePhpStep(string $command): array
{
    return ['.github/workflows/ci.yml' => F::workflow([$command])];
}

/**
 * @return list<array{0: string, 1: array<string, string>, 2: string, 3: string, 4?: string}>
 *         [awesome-php entry, repo files, safeguard id, expected evidence, expected note substring?]
 */
function awesomePhpRows(): array
{
    // Each CI file is one its service accepts (CircleCI compiles `version: 2.1` and an executor, Semaphore needs `version` and `agent`, a GitHub
    // workflow `on:` and `runs-on:`): a file the CI refuses credits nothing.
    $phpunit = "version: 2.1\njobs:\n  build:\n    docker:\n      - image: cimg/php:8.3\n    steps:\n      - run: vendor/bin/phpunit\n";

    return [
        // Dependency Management
        ['Composer (validate)', awesomePhpStep('composer validate --strict'), 'dependency-check', Levels::WIRED],
        ['Composer (check-platform-reqs)', awesomePhpStep('composer check-platform-reqs'), 'dependency-check', Levels::WIRED],
        ['Composer (audit)', awesomePhpStep('composer audit'), 'security-check', Levels::WIRED],
        // Dependency Management Extras
        ['Composer Normalize', awesomePhpStep('composer normalize --dry-run'), 'dependency-check', Levels::WIRED],
        ['Composer Prefer Lowest Validator', awesomePhpStep('vendor/bin/validate-prefer-lowest'), 'dependency-check', Levels::WIRED],
        ['Composer Require Checker', awesomePhpStep('vendor/bin/composer-require-checker check composer.json'), 'dependency-check', Levels::WIRED],
        ['Composer Require Checker (config)', ['composer-require-checker.json' => "{\"symbol-whitelist\": []}\n"], 'dependency-check', 'configured'],
        ['Composer Unused', awesomePhpStep('vendor/bin/composer-unused --no-progress'), 'dependency-check', Levels::WIRED],
        ['Composer Unused (config)', ['composer-unused.php' => "<?php\nreturn fn() => 1;\n"], 'dependency-check', 'unknown'],
        // Testing
        ['Behat', awesomePhpStep('vendor/bin/behat --suite=default'), 'test-script', Levels::WIRED],
        ['Codeception', awesomePhpStep('vendor/bin/codecept run unit'), 'test-script', Levels::WIRED],
        ['Infection', awesomePhpStep('vendor/bin/infection --threads=4'), 'test-script', Levels::WIRED],
        ['Infection (coverage minimum)', awesomePhpStep('vendor/bin/infection --min-msi=80'), 'coverage-budget', Levels::WIRED],
        ['Kahlan', awesomePhpStep('vendor/bin/kahlan --config=kahlan-config.php'), 'test-script', Levels::WIRED],
        ['Nette Tester', awesomePhpStep('vendor/bin/tester tests'), 'test-script', Levels::WIRED],
        ['ParaTest', awesomePhpStep('vendor/bin/paratest -p4'), 'test-script', Levels::WIRED],
        ['Pest', awesomePhpStep('vendor/bin/pest --parallel'), 'test-script', Levels::WIRED],
        ['Pest (arch)', ['tests/ArchTest.php' => "<?php\n\narch()->preset()->php();\n"], 'architecture-check', 'configured'],
        ['Pest (arch, run)', [
            'tests/ArchTest.php' => "<?php\n\narch()->preset()->php();\n",
            'phpunit.xml.dist' => "<phpunit><testsuites><testsuite name=\"all\"><directory>tests</directory></testsuite></testsuites></phpunit>\n",
            ...awesomePhpStep('vendor/bin/pest --parallel'),
        ], 'architecture-check', Levels::WIRED],
        ['PHPSpec', awesomePhpStep('vendor/bin/phpspec run'), 'test-script', Levels::WIRED],
        ['PHPT (run-tests.php)', awesomePhpStep('php run-tests.php tests/'), 'test-script', Levels::WIRED],
        ['PHPUnit', awesomePhpStep('vendor/bin/phpunit'), 'test-script', Levels::WIRED],
        ['Laravel (artisan test)', awesomePhpStep('php artisan test --parallel'), 'test-script', Levels::WIRED],
        // Continuous Integration
        ['CircleCI', ['.circleci/config.yml' => $phpunit], 'ci-pipeline', Levels::WIRED],
        ['GitLab CI', ['.gitlab-ci.yml' => "test:\n  script:\n    - vendor/bin/phpunit\n"], 'ci-pipeline', Levels::WIRED],
        ['Jenkins', ['Jenkinsfile' => "pipeline {\n  agent any\n  stages { stage('t') { steps {\n    sh 'vendor/bin/phpunit'\n  } } }\n}\n"], 'ci-pipeline', Levels::WIRED],
        ['Jenkins (scripted)', ['Jenkinsfile' => "node {\n  sh 'vendor/bin/phpunit'\n}\n"], 'ci-pipeline', 'unknown'],
        ['SemaphoreCI', ['.semaphore/semaphore.yml' => "version: v1.0\nagent:\n  machine:\n    type: e1-standard-2\nblocks:\n  - task:\n      jobs:\n        - commands:\n            - vendor/bin/phpunit\n"], 'ci-pipeline', Levels::WIRED],
        ['Travis CI', ['.travis.yml' => "script:\n- vendor/bin/phpunit\n"], 'ci-pipeline', Levels::WIRED],
        ['Setup PHP', ['.github/workflows/ci.yml' => F::workflow(['composer install'], ['shivammathur/setup-php@v2'])], 'ci-pipeline', 'configured', 'installing PHP or tools is not check evidence'],
        // Build Tools and Task Runners
        ['Phing', awesomePhpStep('vendor/bin/phing test'), 'ci-pipeline', 'configured', 'what runs behind the task runner is unverified'],
        ['Robo', awesomePhpStep('vendor/bin/robo ci'), 'ci-pipeline', 'configured', 'what runs behind the task runner is unverified'],
        // Security
        ['Roave Security Advisories', F::requireDevFile(['roave/security-advisories' => 'dev-latest']), 'security-check', 'configured'],
        ['SQLMap', awesomePhpStep('python3 sqlmap/sqlmap.py --batch -r request.txt'), 'security-check', Levels::WIRED],
        ['Zap (baseline script)', awesomePhpStep('zap-baseline.py -t https://example.test'), 'security-check', Levels::WIRED],
        ['Zap (GitHub action, report only)', ['.github/workflows/zap.yml' => F::workflow([], ['zaproxy/action-baseline@v0.15.0'])], 'security-check', 'configured', 'does not gate'],
        ['Zap (GitHub action, fail_action)', ['.github/workflows/zap.yml' => F::workflowOfSteps("      - uses: zaproxy/action-baseline@v0.15.0\n        with:\n          fail_action: true\n")], 'security-check', Levels::WIRED],
        ['php-actions/phpunit', ['.github/workflows/ci.yml' => F::workflow([], ['php-actions/phpunit@v3'])], 'test-script', Levels::WIRED],
        ['php-actions/phpstan', ['.github/workflows/ci.yml' => F::workflow([], ['php-actions/phpstan@v3'])], 'typecheck-script', Levels::WIRED],
        ['OskarStark/phpstan-ga', ['.github/workflows/ci.yml' => F::workflow([], ['docker://oskarstark/phpstan-ga:1.0'])], 'typecheck-script', Levels::WIRED],
        ['10up/wpcs-action', ['.github/workflows/ci.yml' => F::workflow([], ['10up/wpcs-action@stable'])], 'lint-script', Levels::WIRED],
        ['overtrue/phplint', ['.github/workflows/ci.yml' => F::workflow([], ['overtrue/phplint@9.0'])], 'lint-script', Levels::WIRED],
        ['php-actions/phpcs', ['.github/workflows/ci.yml' => F::workflow([], ['php-actions/phpcs@v1'])], 'lint-script', Levels::WIRED],
        ['php-actions/phpmd', ['.github/workflows/ci.yml' => F::workflow([], ['php-actions/phpmd@v1'])], 'lint-script', Levels::WIRED],
        ['aglipanci/laravel-pint-action', ['.github/workflows/ci.yml' => F::workflow([], ['aglipanci/laravel-pint-action@2.0.0'])], 'lint-script', Levels::WIRED],
        ['OskarStark/php-cs-fixer-ga', ['.github/workflows/ci.yml' => F::workflow([], ['OskarStark/php-cs-fixer-ga@2.0.0'])], 'lint-script', Levels::WIRED],
        ['symfonycorp/security-checker-action', ['.github/workflows/ci.yml' => F::workflow([], ['symfonycorp/security-checker-action@v5'])], 'security-check', Levels::WIRED],
        // Code Analysis
        ['Bladestan', F::requireDevFile(['tomasvotruba/bladestan' => '^0.7']), 'typecheck-script', 'absent', 'dependency presence alone is not evidence'],
        ['Code Climate', awesomePhpStep('codeclimate analyze'), 'code-quality-check', Levels::WIRED],
        ['Code Climate (config)', ['.codeclimate.yml' => "version: '2'\n"], 'code-quality-check', 'configured'],
        ['Editorconfig-Checker', awesomePhpStep('vendor/bin/editorconfig-checker'), 'lint-script', Levels::WIRED],
        ['GrumPHP', ['grumphp.yml' => "grumphp:\n  tasks: {}\n"], 'pre-commit-hook', 'configured'],
        ['PHP Magic Number Detector', awesomePhpStep('vendor/bin/phpmnd src'), 'lint-script', Levels::WIRED],
        ['PHP Semantic Versioning Checker', awesomePhpStep('vendor/bin/php-semver-checker compare old new'), 'code-quality-check', 'configured', 'no gate mode'],
        ['PHPQA', awesomePhpStep('vendor/bin/phpqa --report'), 'code-quality-check', 'configured', 'no gate mode'],
        ['PHPQA (config)', ['.phpqa.yml' => "phpqa:\n  report: true\n"], 'code-quality-check', 'configured'],
        ['Rector', awesomePhpStep('vendor/bin/rector process --dry-run'), 'code-quality-check', Levels::WIRED],
        ['Rector (config)', ['rector.php' => "<?php\nreturn [];\n"], 'code-quality-check', 'unknown'],
        ['Scrutinizer', ['.scrutinizer.yml' => "checks:\n  php: true\n"], 'code-quality-check', 'configured'],
        // Code Quality
        ['CaptainHook', ['captainhook.json' => "{\"pre-commit\": {\"enabled\": true}}\n"], 'pre-commit-hook', 'configured'],
        ['Laravel Pint', awesomePhpStep('vendor/bin/pint --test'), 'lint-script', Levels::WIRED],
        ['PHP CodeSniffer', awesomePhpStep('vendor/bin/phpcs --standard=PSR12 src'), 'lint-script', Levels::WIRED],
        ['PHP CodeSniffer (phpcbf)', awesomePhpStep('vendor/bin/phpcbf src'), 'lint-script', Levels::WIRED],
        ['PHP CS Fixer', awesomePhpStep('vendor/bin/php-cs-fixer fix --dry-run'), 'lint-script', Levels::WIRED],
        ['PHP Mess Detector', awesomePhpStep('vendor/bin/phpmd src text phpmd.xml'), 'lint-script', Levels::WIRED],
        ['PHPCheckstyle', awesomePhpStep('vendor/bin/phpcheckstyle --src src'), 'lint-script', Levels::WIRED],
        ['JSON Lint', awesomePhpStep('vendor/bin/jsonlint composer.json'), 'lint-script', Levels::WIRED],
        // Static Analysis
        ['Dead Code Detector', F::requireDevFile(['shipmonk/dead-code-detector' => '^0.9']), 'typecheck-script', 'absent', 'dependency presence alone is not evidence'],
        ['Deptrac', awesomePhpStep('vendor/bin/deptrac analyse'), 'architecture-check', Levels::WIRED],
        ['Deptrac (config)', ['deptrac.yaml' => "deptrac:\n  paths: [src]\n"], 'architecture-check', 'configured'],
        ['Exakat', awesomePhpStep('php exakat.phar project -p demo'), 'typecheck-script', Levels::WIRED],
        ['Larastan', F::requireDevFile(['larastan/larastan' => '^3']), 'typecheck-script', 'absent', 'dependency presence alone is not evidence'],
        ['Mago (lint)', awesomePhpStep('mago lint'), 'lint-script', Levels::WIRED],
        ['Mago (analyze)', awesomePhpStep('mago analyze'), 'typecheck-script', Levels::WIRED],
        ['Mago (guard)', awesomePhpStep('mago guard'), 'architecture-check', Levels::WIRED],
        ['phan', awesomePhpStep('vendor/bin/phan'), 'typecheck-script', Levels::WIRED],
        ['PHP Architecture Tester', ['phpstan.neon' => "includes:\n  - vendor/phpat/phpat/extension.neon\n"], 'architecture-check', 'configured'],
        ['PHPCompatibility', F::requireDevFile(['phpcompatibility/php-compatibility' => '^9']), 'lint-script', 'absent', 'dependency presence alone is not evidence'],
        ['PHP Metrics', awesomePhpStep('vendor/bin/phpmetrics --report-html=build src'), 'code-quality-check', 'configured', 'no gate mode'],
        ['PHPStan', awesomePhpStep('vendor/bin/phpstan analyse'), 'typecheck-script', Levels::WIRED],
        ['Psalm', awesomePhpStep('vendor/bin/psalm'), 'typecheck-script', Levels::WIRED],
        // Debugging, Profiling and Error Tracking
        ['PHPBench', awesomePhpStep('vendor/bin/phpbench run --assert=mode:time'), 'performance-check', Levels::WIRED],
        ['PHPBench (config)', ['phpbench.json' => "{\"runner.bootstrap\": \"vendor/autoload.php\"}\n"], 'performance-check', 'configured'],
        ['Blackfire', awesomePhpStep('blackfire run php bin/console app:warmup'), 'performance-check', Levels::WIRED],
        ['Blackfire (config)', ['.blackfire.yaml' => "scenarios:\n  home:\n    path: /\n"], 'performance-check', 'configured'],
    ];
}

beforeEach(function () {
    $this->repo = TempDir::create('trellis-safeguards-');
});

afterEach(function () {
    TempDir::remove($this->repo);
});

describe('awesome-php entries', function () {
    foreach (awesomePhpRows() as $row) {
        [$entry, $files, $id, $level] = $row;
        $note = $row[4] ?? null;
        test("{$entry} is recognized as {$id} at {$level}", function () use ($files, $id, $level, $note) {
            TempDir::write($this->repo, $files);
            $result = F::result($this->repo, $id);
            expect($result['evidence'])->toBe($level);
            if ($note !== null) {
                expect($result['notes'])->toContain($note);
            }
        });
    }
});

describe('excluded entries', function () {
    test('runtime libraries, installers and hosted monitoring grant no safeguard evidence', function () {
        TempDir::write($this->repo, F::requireDevFile([
            'mockery/mockery' => '^1', 'fakerphp/faker' => '^1', 'sentry/sentry' => '^4', 'nelmio/alice' => '^3',
            'vimeo/php-mysql-engine' => '^0.5', 'php-mock/php-mock' => '^2', 'phpspec/prophecy' => '^1',
            'bovigo/vfs-stream' => '^1', 'composer/installers' => '^2', 'phpdocumentor/phpdocumentor' => '^3',
            'filp/whoops' => '^2', 'kint-php/kint' => '^5', 'tideways/tideways' => '^1', 'deployer/deployer' => '^7',
        ]));
        foreach (Inspect::inspectSafeguards($this->repo)['results'] as $result) {
            expect($result['evidence'])->toBe('absent');
        }
    });

    test('installing or probing a catalog tool is not running it', function () {
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow([
            'phive install phpcs', 'pip install sqlmap', 'apt-get install -y phpunit', 'composer require --dev rector/rector',
            'vendor/bin/deptrac --version',
        ]));
        $results = F::results($this->repo);
        foreach (['lint-script', 'test-script', 'security-check', 'code-quality-check', 'architecture-check'] as $id) {
            expect($results[$id]['evidence'])->toBe('absent');
        }
        expect($results['ci-pipeline']['evidence'])->toBe('configured');
    });
});
