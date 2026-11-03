<?php

declare(strict_types=1);

use Trellis\Safeguards\CiCommands;
use Trellis\Safeguards\CiEnvironment;
use Trellis\Safeguards\GrammarFacts;
use Trellis\Tests\Safeguards\Support\Levels;
use Trellis\Tests\Safeguards\Support\Steps;

// No upstream test: the variables a CI file sets (`CiEnvironment`). A variable the file gives a value is no part of the environment a
// script may test: a guard on it decides nothing about the project, in every provider, and a word with it is read with its value. A
// variable that changes how the shell starts (`SHELLOPTS`, `BASH_ENV`, `PATH` …) takes the credit of the script.

describe('a variable the file sets is not the environment, in a script of every provider', function () {
    $guard = "if [ -z \"\$SKIP\" ]; then %C; fi";

    test('GitHub env: (the step, the job, the workflow): a test of one of its variables is no guard, whatever its value', function () {
        foreach (["'1'", "''", 'true', '${{ matrix.skip }}', '0'] as $value) {
            expect(Levels::ofGithubStep(Steps::NAME_GUARDED, "        env:\n          SKIP: {$value}\n"))->toBe('configured', $value)
                ->and(Levels::ofGithubStep("[ -z \"\$SKIP\" ] && %C\necho done", '', "    env:\n      SKIP: {$value}\n"))->toBe('configured', $value)
                ->and(Levels::ofGithubStep("if [ \"\$SKIP\" != 1 ]; then\n  %C\nfi", '', '', "env:\n  SKIP: {$value}\n"))->toBe('configured', $value);
        }
    });

    test('GitHub: a variable the workflow does not set is still a guard, and a check behind no guard is credited whatever env: holds', function () {
        expect(Levels::ofGithubStep(Steps::NAME_GUARDED, "        env:\n          OTHER: '1'\n"))->toBe('structurally-wired')
            ->and(Levels::ofGithubStep('%C', "        env:\n          SKIP: '1'\n"))->toBe('structurally-wired')
            ->and(Levels::ofGithubStep(Steps::PATH_GUARDED, "        env:\n          SKIP: '1'\n"))->toBe('structurally-wired')
            ->and(Levels::ofGithubStep("if [ \"\$COVERAGE\" = 1 ]; then\n  %C --a\nelse\n  %C --b\nfi", "        env:\n          COVERAGE: \${{ matrix.coverage }}\n"))->toBe('structurally-wired');
    });

    test('GitHub: with more names than are carried, every variable counts as set by the file', function () {
        $env = "    env:\n";
        for ($i = 0; $i < 70; $i++) {
            $env .= "      V{$i}: x\n";
        }
        expect(Levels::ofGithubStep(Steps::NAME_GUARDED, '', $env))->toBe('configured')
            ->and(Levels::ofGithubStep('%C', '', $env))->toBe('structurally-wired');
    });

    test('GitLab variables: (the file, the job, a job it extends)', function () use ($guard) {
        expect(Levels::ofGitlabJob($guard))->toBe('structurally-wired')
            ->and(Levels::ofGitlabJob($guard, '', "variables:\n  SKIP: \"1\"\n"))->toBe('configured')
            ->and(Levels::ofGitlabJob($guard, "  variables:\n    SKIP: \"\"\n"))->toBe('configured')
            ->and(Levels::ofGitlabJob($guard, "  extends: .base\n", ".base:\n  variables:\n    SKIP: \$OTHER\n"))->toBe('configured')
            ->and(Levels::ofGitlabJob("[ -n \"\$OTHER\" ] && %C\necho done", '', "variables:\n  SKIP: \"1\"\n"))->toBe('structurally-wired')
            // a word with a variable of the file is read with its value
            ->and(Levels::ofGitlabJob("cp /bin/true \"\$TOOL\"\n%C", '', "variables:\n  TOOL: vendor/bin/phpstan\n"))->toBe('configured')
            ->and(Levels::ofGitlabJob("cp /bin/true \"\$TOOL\"\n%C", '', "variables:\n  TOOL: build/x\n"))->toBe('structurally-wired')
            ->and(Levels::ofGitlabJob("URL=https://example.com/\${FILE}\ncurl -o \"\$FILE\" \"\$URL\"\n%C", '', "variables:\n  FILE: cache/result.php\n"))->toBe('structurally-wired')
            ->and(Levels::ofGitlabJob("mysql --password=\"\$MYSQL_ROOT_PASSWORD\" -e 'select 1'\n%C", '', "variables:\n  MYSQL_ROOT_PASSWORD: root\n"))->toBe('structurally-wired')
            ->and(Levels::ofGitlabJob('%C', '', "variables:\n  SHELLOPTS: noexec\n"))->toBe('configured')
            ->and(Levels::ofGitlabJob('%C', "  variables:\n    BASH_ENV: ci/env.sh\n"))->toBe('configured');
    });

    test('Travis env: (global, the entries of a matrix, an entry of jobs.include)', function () use ($guard) {
        expect(Levels::ofTravis("script:\n  - {$guard}\n"))->toBe('structurally-wired')
            ->and(Levels::ofTravis("env:\n  global:\n    - SKIP=1\nscript:\n  - {$guard}\n"))->toBe('configured')
            ->and(Levels::ofTravis("env:\n  global: SKIP=1 OTHER=2\nscript:\n  - {$guard}\n"))->toBe('configured')
            ->and(Levels::ofTravis("env: SKIP=1\nscript:\n  - {$guard}\n"))->toBe('configured')
            ->and(Levels::ofTravis("env:\n  - SKIP=1\n  - SKIP=\nscript:\n  - {$guard}\n"))->toBe('configured')
            ->and(Levels::ofTravis("env:\n  jobs:\n    - DB=mysql SKIP=1\nscript:\n  - {$guard}\n"))->toBe('configured')
            ->and(Levels::ofTravis("jobs:\n  include:\n    - env: SKIP=1\n      script:\n        - {$guard}\n"))->toBe('configured')
            ->and(Levels::ofTravis("env:\n  global:\n    - secure: \"abc=\"\n    - OTHER=1\nscript:\n  - {$guard}\n"))->toBe('structurally-wired')
            ->and(Levels::ofTravis("env:\n  global:\n    - SHELLOPTS=noexec\nscript:\n  - %C\n"))->toBe('configured');
    });

    test('CircleCI environment: (the job, its first container, its executor, the run)', function () use ($guard) {
        $circle = static fn(string $job, string $run = '', string $top = ''): string => Levels::ofFile('.circleci/config.yml', "version: 2.1\n{$top}jobs:\n  build:\n{$job}    steps:\n      - run:\n          command: " . Steps::withCheck($run === '' ? 'x' : $run) . "\n");
        $docker = "    docker:\n      - image: cimg/php:8.3\n";
        expect($circle($docker, $guard))->toBe('structurally-wired')
            ->and($circle($docker . "    environment:\n      SKIP: 1\n", $guard))->toBe('configured')
            ->and($circle("    docker:\n      - image: cimg/php:8.3\n        environment:\n          SKIP: 1\n", $guard))->toBe('configured')
            ->and($circle("    executor: php\n", $guard, "executors:\n  php:\n    docker:\n      - image: cimg/php:8.3\n    environment:\n      SKIP: 1\n"))->toBe('configured')
            ->and($circle("    executor:\n      name: php\n", $guard, "executors:\n  php:\n    docker:\n      - image: cimg/php:8.3\n        environment:\n          - SKIP=1\n"))->toBe('configured')
            ->and($circle($docker . "    environment:\n      SHELLOPTS: noexec\n", '%C'))->toBe('configured')
            ->and($circle($docker . "    environment:\n      BASH_ENV: /tmp/env\n", '%C'))->toBe('configured');
        $step = "version: 2.1\njobs:\n  build:\n    docker:\n      - image: cimg/php:8.3\n    steps:\n      - run:\n          environment:\n            SKIP: 1\n          command: " . Steps::withCheck($guard) . "\n";
        expect(Levels::ofFile('.circleci/config.yml', $step))->toBe('configured');
        $command = "version: 2.1\ncommands:\n  check:\n    steps:\n      - run: " . Steps::withCheck($guard) . "\njobs:\n  build:\n    docker:\n      - image: cimg/php:8.3\n    environment:\n      SKIP: 1\n    steps:\n      - check\n";
        expect(Levels::ofFile('.circleci/config.yml', $command))->toBe('configured');
    });

    test('Jenkins environment { } and withEnv', function () use ($guard) {
        $jenkins = static fn(string $steps, string $top = ''): string => Levels::ofFile('Jenkinsfile', "pipeline {\n  agent any\n{$top}  stages {\n    stage('t') {\n      steps {\n" . Steps::withCheck($steps) . "\n      }\n    }\n  }\n}\n");
        expect($jenkins("        sh '{$guard}'"))->toBe('structurally-wired')
            ->and($jenkins("        sh '{$guard}'", "  environment {\n    SKIP = '1'\n  }\n"))->toBe('configured')
            ->and($jenkins("        sh '{$guard}'", "  environment {\n    SKIP = credentials('x')\n    OTHER = \"\${env.BUILD_ID}\"\n  }\n"))->toBe('configured')
            ->and($jenkins("        withEnv(['SKIP=1']) {\n          sh '{$guard}'\n        }"))->toBe('configured')
            ->and($jenkins("        withEnv([\"SKIP=\${x}\"]) {\n          sh '{$guard}'\n        }"))->toBe('configured')
            ->and($jenkins("        withEnv(envList) {\n          sh '{$guard}'\n        }"))->toBe('configured')
            ->and($jenkins("        sh '%C'", "  environment {\n    BASH_ENV = 'ci/env.sh'\n  }\n"))->toBe('configured');
    });
});

describe('the variables a CI file sets, as the grammar reads them', function () {
    test('reads the forms a provider writes its variables in', function () {
        expect(CiEnvironment::ofMap(['A' => 1, 'B' => 'x y', 'C' => true, 'D' => '$A/x', 'E' => ['value' => 'v', 'description' => 'd'], 'F' => ['x'], 'G' => null, 'H' => '<< parameters.x >>'], true))
            ->toBe(['A' => ['1'], 'B' => ['x y'], 'C' => ['true'], 'D' => null, 'E' => ['v'], 'F' => null, 'G' => null, 'H' => null])
            ->and(CiEnvironment::ofMap(['D' => '$A/x'], false))->toBe(['D' => ['$A/x']])
            ->and(CiEnvironment::ofMap(['A=1', 'B="x y"'], false))->toBe(['A' => ['1'], 'B' => ['x y']])
            ->and(CiEnvironment::ofMap('x', true))->toBe([])
            ->and(CiEnvironment::ofTravis('A=1 B="x y" C=$HOME/x'))->toBe(['A' => ['1'], 'B' => ['x y'], 'C' => null])
            ->and(CiEnvironment::ofTravis(['DB=mysql', 'DB=pgsql', 'DB=mysql']))->toBe(['DB' => ['mysql', 'pgsql']])
            ->and(CiEnvironment::ofTravis(['global' => ['A=1', ['secure' => 'x'], ['B' => 2]], 'jobs' => ['C=1', 'C=2'], 'matrix' => 'D=1']))->toBe(['A' => ['1'], 'B' => ['2'], 'C' => ['1', '2'], 'D' => ['1']])
            ->and(CiEnvironment::ofTravis(['A' => 'x', 'B' => '`id`']))->toBe(['A' => ['x'], 'B' => null])
            ->and(CiEnvironment::ofTravis(null))->toBe([])
            ->and(CiEnvironment::ofJenkins("environment {\n  A = '1'\n  B = \"x\${y}\"\n  C = credentials('c')\n}\nwithEnv(['D=1', \"E=2\"]) { }\nwithEnv(list) { }"))
            ->toBe(['A' => ['1'], 'B' => null, 'C' => null, 'D' => ['1'], 'E' => ['2'], '*' => null])
            ->and(CiEnvironment::names(['A' => ['1'], 'B' => ["it's", 'x'], 'C' => null]))->toBe(["A='1'", "B='it'\\''s'", "B='x'", 'C'])
            ->and(CiEnvironment::names(array_fill_keys(array_map(static fn(int $i): string => "V{$i}", range(1, 65)), ['1'])))->toBe(['*'])
            ->and(CiEnvironment::constants(['A' => ['1'], 'B' => ['x', 'y'], 'C' => null]))->toBe(['A' => '1'])
            ->and(CiEnvironment::modes(['A' => 1, 'SHELLOPTS' => 'x']))->toBe(CiCommands::UNVERIFIED)
            ->and(CiEnvironment::modes(['A' => 1, 'COMPOSER_HOME' => 'x']))->toBe(0);
    });

    test('a variable with a value is read like an assignment at the top of the script, and one without is set in a way that is not followed', function () {
        $facts = new GrammarFacts([], ["TOOL='vendor/bin/phpstan'", "DB='mysql'", "DB='pgsql'", 'SECRET', "QUOTED='it'\\''s'"]);
        expect($facts->assigns('TOOL'))->toBeTrue()
            ->and($facts->valuesOf('TOOL'))->toBe(["'vendor/bin/phpstan'"])
            ->and($facts->valuesOf('DB'))->toBe(["'mysql'", "'pgsql'"])
            ->and($facts->valuesOf('SECRET'))->toBeNull()
            ->and($facts->assigns('SECRET'))->toBeTrue()
            ->and($facts->assigns('OTHER'))->toBeFalse()
            ->and($facts->constants())->toBe(['TOOL' => 'vendor/bin/phpstan', 'QUOTED' => "it's"]);
    });
});

describe('a variable that changes how the shell starts', function () {
    test('takes the credit of the step from the env: of the step, the job or the workflow, and a name that only looks like one does not', function () {
        foreach (['SHELLOPTS: noexec', 'SHELLOPTS: errexit', 'BASHOPTS: extglob', 'BASH_ENV: ci/env.sh', 'ENV: ci/env.sh', 'PATH: /nonexistent:/usr/bin:/bin', 'IFS: ","', 'LD_PRELOAD: x.so', 'PHPRC: ci',
            'PHP_INI_SCAN_DIR: ci', 'COMPOSER: other.json', 'NODE_OPTIONS: --require ./x.js', 'GLOBIGNORE: "*"', 'PS4: x', 'BASH_XTRACEFD: 9', 'CDPATH: /tmp', 'SHELL: /bin/true', 'MAKEFLAGS: -n'] as $pair) {
            expect(Levels::ofGithubStep('%C', "        env:\n          {$pair}\n"))->toBe('configured', "step {$pair}")
                ->and(Levels::ofGithubStep('%C', '', "    env:\n      {$pair}\n"))->toBe('configured', "job {$pair}")
                ->and(Levels::ofGithubStep('%C', '', '', "env:\n  {$pair}\n"))->toBe('configured', "workflow {$pair}");
        }
        foreach (['COMPOSER_NO_INTERACTION: 1', 'COMPOSER_ROOT_VERSION: dev-main', 'XDEBUG_MODE: coverage', 'APP_ENV: test', 'SHELLCHECK_OPTS: -e SC1091', 'PATHS: src', 'MY_PATH: /x'] as $pair) {
            expect(Levels::ofGithubStep('%C', "        env:\n          {$pair}\n"))->toBe('structurally-wired', $pair);
        }
    });
});
