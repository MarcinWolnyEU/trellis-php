<?php

declare(strict_types=1);

use Trellis\Contract\Safeguard;
use Trellis\Safeguards\ConfigText;
use Trellis\Tests\Safeguards\Support\SafeguardFixtures as F;
use Trellis\Tests\Support\TempDir;

// No upstream test: CiPipeline has no upstream file. Levels and notes of the
// ci-pipeline safeguard.

beforeEach(function () {
    $this->repo = TempDir::create('trellis-safeguards-');
    $this->result = fn(): array => F::result($this->repo, 'ci-pipeline');
    ConfigText::resetBudget();
});

afterEach(function () {
    TempDir::remove($this->repo);
});

describe('levels', function () {
    test('no CI file is absent', function () {
        expect(($this->result)())->toBe(['id' => 'ci-pipeline', 'evidence' => 'absent', 'locations' => []]);
    });

    test('a CI file without a recognized check is configured', function () {
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['echo hello', 'composer install']));
        expect(($this->result)()['evidence'])->toBe('configured');
    });

    test('a recognized check command is structurally-wired', function () {
        F::put($this->repo, '.gitlab-ci.yml', "test:\n  script:\n    - vendor/bin/phpunit\n");
        $result = ($this->result)();
        expect($result['evidence'])->toBe('structurally-wired')
            ->and($result['locations'])->toBe([['path' => '.gitlab-ci.yml']]);
    });

    test('a catalog tool command is structurally-wired', function () {
        F::put($this->repo, '.travis.yml', "script: composer audit\n");
        expect(($this->result)()['evidence'])->toBe('structurally-wired');
    });

    test('an inline coverage minimum is structurally-wired', function () {
        F::put($this->repo, '.circleci/config.yml', "jobs:\n  build:\n    steps:\n      - run: vendor/bin/pest --coverage --min=80\n");
        expect(($this->result)()['evidence'])->toBe('structurally-wired');
    });

    // The pipeline counts what the panel counts: a duplication check and a hook run are checks, a hook install is not.
    test('a duplication check or a hook run is structurally-wired', function () {
        foreach (['vendor/bin/phpcpd src', 'vendor/bin/grumphp run', 'pre-commit run --all-files', 'lefthook run pre-commit', 'npx jscpd src'] as $command) {
            F::put($this->repo, '.github/workflows/ci.yml', F::workflow([$command]));
            $pipeline = ($this->result)();
            expect($pipeline['evidence'])->toBe('structurally-wired', $command)
                ->and($pipeline['notes'])->toContain('1 run recognized checks');
        }
    });

    test('installing a hook is not running a check', function () {
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['vendor/bin/grumphp git:init', 'lefthook install']));
        expect(($this->result)()['evidence'])->toBe('configured');
    });

    test('a reference to a composer script whose closure runs a check is structurally-wired', function () {
        F::put($this->repo, 'composer.json', F::manifest(['ci' => ['@lint'], 'lint' => 'phpcs', 'deploy' => 'echo deploy']));
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['composer ci']));
        expect(($this->result)()['evidence'])->toBe('structurally-wired');
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['composer deploy', 'composer missing']));
        expect(($this->result)()['evidence'])->toBe('configured');
    });

    test('a recognized action is structurally-wired', function () {
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow([], ['pre-commit/action@v3.0.1']));
        expect(($this->result)()['evidence'])->toBe('structurally-wired');
        F::put($this->repo, '.github/workflows/ci.yml', F::workflowOfSteps("      - uses: zaproxy/action-baseline@v0.15.0\n        with:\n          fail_action: true\n"));
        expect(($this->result)()['evidence'])->toBe('structurally-wired');
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow([], ['zaproxy/action-baseline@v0.15.0']));
        expect(($this->result)()['evidence'])->toBe('configured');
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow([], ['php-actions/phpunit@v3']));
        expect(($this->result)()['evidence'])->toBe('structurally-wired');
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow([], ['actions/checkout@v6']));
        expect(($this->result)()['evidence'])->toBe('configured');
    });

    test('an unparseable YAML file is unknown', function () {
        F::put($this->repo, '.gitlab-ci.yml', "test:\n  script: [unclosed\n");
        $result = ($this->result)();
        expect($result['evidence'])->toBe('unknown')
            ->and($result['notes'])->toContain('.gitlab-ci.yml: not parseable YAML');
    });

    test('a Scripted Pipeline is unknown even when it mentions a check', function () {
        F::put($this->repo, 'Jenkinsfile', "node {\n  sh 'vendor/bin/phpunit'\n}\n");
        $result = ($this->result)();
        expect($result['evidence'])->toBe('unknown')
            ->and($result['notes'])->toContain('Jenkinsfile: scripted pipeline: arbitrary Groovy is not read');
    });

    test('the level is the highest per-file level, so an unknown file never lowers it', function () {
        F::put($this->repo, '.gitlab-ci.yml', "test:\n  script: [unclosed\n");
        expect(($this->result)()['evidence'])->toBe('unknown');
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['echo hello']));
        expect(($this->result)()['evidence'])->toBe('configured');
        F::put($this->repo, '.travis.yml', "script: vendor/bin/pest\n");
        expect(($this->result)()['evidence'])->toBe('structurally-wired');
    });

    test('externals and issues never raise the level', function () {
        F::put($this->repo, '.gitlab-ci.yml', "include:\n  - local: checks.yml\n");
        F::put($this->repo, '.circleci/config.yml', "version: 2.1\nsetup: true\norbs:\n  php: circleci/php@1\n");
        expect(($this->result)()['evidence'])->toBe('configured');
    });
});

describe('a file whose checks do not gate', function () {
    test('ci-pipeline is configured, and says the checks do not gate', function () {
        F::put($this->repo, '.gitlab-ci.yml', "t:\n  allow_failure: true\n  script: vendor/bin/phpunit\n");
        $pipeline = ($this->result)();
        expect($pipeline['evidence'])->toBe('configured')
            ->and($pipeline['notes'])->toContain('.gitlab-ci.yml: its checks run in non-gating steps, so they do not gate');
        F::put($this->repo, '.gitlab-ci.yml', "t:\n  script: vendor/bin/phpunit || true\n");
        expect(($this->result)()['notes'])->toContain('so they do not gate');
        F::put($this->repo, '.gitlab-ci.yml', "t:\n  script: vendor/bin/phpunit\n");
        expect(($this->result)()['evidence'])->toBe('structurally-wired')
            ->and(($this->result)()['notes'])->not->toContain('do not gate');
    });

    test('a wired ci-pipeline file is not noted as non-gating, though it also has a masked check', function () {
        F::put($this->repo, '.gitlab-ci.yml', "a:\n  script: vendor/bin/phpunit\nb:\n  script: vendor/bin/phpcs || true\n");
        $pipeline = ($this->result)();
        expect($pipeline['evidence'])->toBe('structurally-wired')
            ->and($pipeline['notes'])->not->toContain('do not gate');
    });
});

describe('notes and locations', function () {
    test('report one note per provider with file and check counts', function () {
        foreach (['a', 'b', 'c', 'd', 'e'] as $i => $name) {
            F::put($this->repo, ".github/workflows/{$name}.yml", F::workflow($i < 2 ? ['vendor/bin/phpunit'] : ['echo x']));
        }
        F::put($this->repo, '.gitlab-ci.yml', "t:\n  script: echo x\n");
        $result = ($this->result)();
        expect($result['notes'])->toStartWith('GitHub Actions: 5 config file(s), 2 run recognized checks; GitLab CI: 1 config file(s), 0 run recognized checks');
    });

    test('list every CI file as a location, GitHub first and then each provider in order', function () {
        F::put($this->repo, 'Jenkinsfile', "pipeline {\n}\n");
        F::put($this->repo, '.travis.yml', "script: x\n");
        F::put($this->repo, '.github/workflows/b.yml', F::workflow(['x']));
        F::put($this->repo, '.github/workflows/a.yml', F::workflow(['x']));
        F::put($this->repo, '.gitlab-ci.yml', "t:\n  script: x\n");
        F::put($this->repo, '.semaphore/semaphore.yml', "blocks: []\n");
        F::put($this->repo, '.circleci/config.yml', "jobs: {}\n");
        expect(array_column(($this->result)()['locations'], 'path'))->toBe([
            '.github/workflows/a.yml', '.github/workflows/b.yml', '.gitlab-ci.yml', '.circleci/config.yml',
            '.travis.yml', '.semaphore/semaphore.yml', 'Jenkinsfile',
        ]);
    });

    test('name every external construct that is not followed', function () {
        F::put($this->repo, '.gitlab-ci.yml', "include:\n  - local: a.yml\n");
        F::put($this->repo, '.circleci/config.yml', "setup: true\norbs: {}\n");
        F::put($this->repo, '.travis.yml', "import: x.yml\n");
        F::put($this->repo, '.semaphore/semaphore.yml', "blocks:\n  - task:\n      jobs:\n        - commands_file: run.sh\n");
        F::put($this->repo, 'Jenkinsfile', "@Library('x') _\npipeline {\n  agent any\n  stages { stage('a') { steps {\n    load 'a.groovy'\n  } } }\n}\n");
        $notes = ($this->result)()['notes'];
        foreach ([
            '.gitlab-ci.yml: include: is not followed', '.circleci/config.yml: orbs: is not followed',
            '.circleci/config.yml: setup: true is not followed', '.travis.yml: import: is not followed',
            '.semaphore/semaphore.yml: commands_file: is not followed', 'Jenkinsfile: @Library is not followed',
            'Jenkinsfile: load is not followed',
        ] as $note) {
            expect($notes)->toContain($note);
        }
    });

    test('say that setup-php installs tooling and is not check evidence', function () {
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow([], ['shivammathur/setup-php@v2']));
        $result = ($this->result)();
        expect($result['evidence'])->toBe('configured')
            ->and($result['notes'])->toContain('shivammathur/setup-php is in use; installing PHP or tools is not check evidence');
    });

    test('say that setup-php is in use in a workflow_call workflow that nothing calls', function () {
        F::put($this->repo, '.github/workflows/callee.yml', "on:\n  workflow_call:\njobs:\n  t:\n    runs-on: ubuntu-latest\n    steps:\n      - uses: shivammathur/setup-php@v2\n      - run: vendor/bin/phpunit\n");
        expect(($this->result)()['notes'])->toContain('shivammathur/setup-php is in use');
    });

    test('say that a task runner hides what runs behind it', function (string $path, string $content, string $runners) {
        F::put($this->repo, $path, $content);
        $result = ($this->result)();
        expect($result['evidence'])->toBe('configured')
            ->and($result['notes'])->toContain("CI invokes {$runners}; what runs behind the task runner is unverified");
    })->with([
        'phing and robo' => ['.gitlab-ci.yml', "t:\n  script:\n    - vendor/bin/phing test\n    - robo ci\n", 'phing and robo'],
        'make and castor' => ['.github/workflows/ci.yml', F::workflow(['make test', 'vendor/bin/castor ci']), 'make and castor'],
    ]);

    test('validate against the safeguard contract', function () {
        F::put($this->repo, '.gitlab-ci.yml', "include: x\ntest:\n  script: vendor/bin/phpunit\n");
        F::put($this->repo, 'Jenkinsfile', "node {}\n");
        expect(fn() => Safeguard::safeguardResult()->parse(($this->result)()))->not->toThrow(Throwable::class);
    });
});
