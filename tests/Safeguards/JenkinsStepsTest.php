<?php

declare(strict_types=1);

use Trellis\Safeguards\CiConfigs;
use Trellis\Safeguards\ConfigText;
use Trellis\Safeguards\CreditGrammar;
use Trellis\Safeguards\JenkinsSteps;
use Trellis\Safeguards\Shell;
use Trellis\Safeguards\ShellMarks;
use Trellis\Safeguards\ShellSegments;
use Trellis\Tests\Safeguards\Support\Levels;
use Trellis\Tests\Safeguards\Support\SafeguardFixtures as F;

// The shell steps JenkinsSteps reads from a Declarative Pipeline: the forms of a step, the pipeline block and the functions it
// calls, the steps that cannot fail the build (returnStatus, catchError, warnError, post, a try whose catch swallows the failure),
// a `when` that may skip a stage, the body of a step, and what a multi-line step exits with in its shell. A describe that lifts the
// credit gate pins what is read when the status model alone decides the credit.
// No upstream test: JenkinsSteps has no upstream file.

/**
 * @return list<string> "line:text" of the commands read from a declarative pipeline body
 */
function jenkinsRows(string $steps): array
{
    $text = "pipeline {\n  agent any\n  stages {\n    stage('x') {\n      steps {\n{$steps}\n      }\n    }\n  }\n}\n";

    return array_map(
        static fn(array $c): string => "{$c['line']}:" . ShellMarks::plain($c['text']),
        JenkinsSteps::read($text)['commands'],
    );
}

/** @return list<string> the commands of a whole Jenkinsfile text */
function jenkinsFileCommands(string $text): array
{
    return array_column(JenkinsSteps::read($text)['commands'], 'text');
}

/**
 * @return array{commands: list<string>, nonGating: list<string>} the commands of a Jenkinsfile text that gate, and those that do not as "text (reason)"
 */
function jenkinsSplit(string $text): array
{
    $read = JenkinsSteps::read($text);

    return [
        'commands' => array_column($read['commands'], 'text'),
        'nonGating' => array_map(static fn(array $c): string => "{$c['text']} ({$c['why']})", $read['nonGating']),
    ];
}

/** A pipeline whose one stage runs `$block` in a script block. */
function jenkinsScript(string $block): string
{
    return "pipeline {\n  stages { stage('a') { steps {\n    script {\n      {$block}\n    }\n  } } }\n}\n";
}

// every test starts with an unspent budget of the inspection
beforeEach(fn() => ConfigText::resetBudget());

describe('read', function () {
    test('recognizes a Declarative Pipeline by a pipeline block opening a line', function () {
        expect(JenkinsSteps::read("pipeline {\n}\n")['declarative'])->toBeTrue()
            ->and(JenkinsSteps::read("pipeline{ agent any }\n")['declarative'])->toBeTrue()
            ->and(JenkinsSteps::read("node {\n  sh 'x'\n}\n")['declarative'])->toBeFalse()
            ->and(JenkinsSteps::read("// pipeline {\nnode {}\n")['declarative'])->toBeFalse()
            ->and(JenkinsSteps::read("echo 'pipeline {'\n")['declarative'])->toBeFalse()
            ->and(JenkinsSteps::read("def pipeline = 1\n")['declarative'])->toBeFalse();
    });

    test('reads single-quoted and double-quoted steps', function () {
        expect(jenkinsRows("        sh 'composer install'\n        sh \"vendor/bin/phpunit\""))
            ->toBe(['6:composer install', '7:vendor/bin/phpunit']);
    });

    test('reads every shell step name', function () {
        expect(jenkinsRows("        bat 'a'\n        powershell 'b'\n        pwsh 'c'\n        sh 'd'"))
            ->toBe(['6:a', '7:b', '8:c', '9:d']);
    });

    test('reads single-line triple-quoted steps', function () {
        expect(jenkinsRows("        sh '''composer test'''\n        sh \"\"\"composer lint\"\"\""))
            ->toBe(['6:composer test', '7:composer lint']);
    });

    test('reads multi-line triple-quoted steps with each inner line at its own line', function () {
        expect(jenkinsRows("        sh '''\n          composer lint\n\n          # note\n          composer test\n        '''"))
            ->toBe(['7:composer lint', '10:composer test']);
        expect(jenkinsRows("        sh \"\"\"\n          a\n          b\n        \"\"\""))->toBe(['7:a', '8:b']);
    });

    test('reads the script argument of a parenthesized step in any position', function () {
        expect(jenkinsRows("        sh(script: 'vendor/bin/pint --test', returnStdout: true)"))
            ->toBe(['6:vendor/bin/pint --test'])
            ->and(jenkinsRows("        sh(returnStdout: true, script: 'vendor/bin/pest')"))->toBe(['6:vendor/bin/pest'])
            ->and(jenkinsRows("        sh('composer audit')"))->toBe(['6:composer audit'])
            ->and(jenkinsRows("        sh(\n          script: \"phpcs\",\n          returnStdout: true\n        ).trim()"))
            ->toBe(['7:phpcs']);
    });

    test('reads named arguments without parentheses', function () {
        expect(jenkinsRows("        sh label: 'lint', script: 'phpcs'"))->toBe(['6:phpcs'])
            ->and(jenkinsRows("        sh script: 'psalm', returnStdout: true"))->toBe(['6:psalm'])
            ->and(jenkinsRows("        sh label: 'only a label'"))->toBe([]);
    });

    test('reads steps written inline in braces', function () {
        expect(jenkinsRows("        steps { sh 'composer test' }"))->toBe(['6:composer test']);
    });

    test('decodes escaped quotes', function () {
        expect(jenkinsRows("        sh 'echo \\'hi\\' && composer test'\n        sh \"echo \\\"hi\\\"\""))
            ->toBe(["6:echo 'hi' && composer test", '7:echo "hi"']);
    });

    test('skips comments, member calls, dollar names and strings that mention a step', function () {
        $steps = "        // sh 'no'\n        /* sh 'no'\n        bat 'no' */\n        obj.sh 'no'\n"
            . "        \$sh 'no'\n        echo \"sh 'no'\"\n        sh 'yes'";
        expect(jenkinsRows($steps))->toBe(['12:yes']);
    });

    test('skips a step whose argument is not one string literal', function () {
        expect(jenkinsRows("        sh 'a' + suffix\n        sh cmd\n        sh(script: cmd)\n        sh\n        'later'"))
            ->toBe([]);
    });

    test('reads no step from a Scripted Pipeline but still reports its externals', function () {
        $read = JenkinsSteps::read("@Library('shared') _\nnode {\n  sh 'composer test'\n}\n");
        expect($read['declarative'])->toBeFalse()
            ->and($read['externals'])->toBe(['@Library']);
    });

    test('records library loading and file loading as externals in a fixed order', function () {
        $text = "pipeline {\n  agent any\n  stages { stage('x') { steps {\n    script { load 'ci.groovy' }\n"
            . "    library(identifier: 'lib@1')\n  } } }\n}\n@Library('x') _\n";
        expect(JenkinsSteps::read($text)['externals'])->toBe(['@Library', 'library(', 'load ']);
    });

    test('does not count a member call or a string as an external', function () {
        $text = "pipeline {\n  agent any\n  stages { stage('x') { steps {\n    echo 'load \"x\"'\n    obj.load('x')\n  } } }\n}\n";
        expect(JenkinsSteps::read($text)['externals'])->toBe([]);
    });
});

describe('read: the pipeline block guard', function () {
    test('reads steps only inside the top-level pipeline block', function () {
        $text = "def before() {\n}\nsh 'vendor/bin/phpunit'\npipeline {\n  agent any\n  stages { stage('a') { steps { sh 'vendor/bin/pest' } } }\n}\nsh 'vendor/bin/phpcs'\n";
        expect(jenkinsFileCommands($text))->toBe(['vendor/bin/pest']);
    });

    test('only the first top-level pipeline block is read', function () {
        $text = "pipeline {\n  stages { stage('a') { steps { sh 'vendor/bin/pest' } } }\n}\npipeline {\n  stages { stage('a') { steps { sh 'vendor/bin/phpcs' } } }\n}\n";
        expect(jenkinsSplit($text)['commands'])->toBe(['vendor/bin/pest']);
    });

    test('a pipeline label inside another block is not the top-level pipeline', function () {
        $text = "def uncalled() {\n  node {\n    pipeline {\n      sh 'vendor/bin/inner'\n    }\n  }\n}\npipeline {\n  stages { stage('a') { steps { sh 'vendor/bin/real' } } }\n}\n";
        expect(array_column(JenkinsSteps::read($text)['commands'], 'text'))->toBe(['vendor/bin/real']);
    });
});

describe('read: called functions', function () {
    test('a def is read when it is called from a gating position, and not when it is not called', function () {
        $text = implode("\n", [
            'def phpunit(args) {',
            '  sh "vendor/bin/phpunit ${args}"',
            '}',
            'def unused() {',
            '  sh "vendor/bin/psalm"',
            '}',
            'pipeline {',
            "  stages { stage('a') { steps {",
            "    script { phpunit('--testdox') }",
            '  } } }',
            '}',
            // a def after the pipeline block is no different
            'def helper() {',
            "  sh 'vendor/bin/pint'",
            '}',
        ]);
        expect(jenkinsSplit($text))->toBe(['commands' => ['vendor/bin/phpunit ${args}'], 'nonGating' => []]);
    });

    test('a def called only from a non-gating position is non-gating, and a gating call wins', function () {
        $defs = "def lint() {\n  sh 'vendor/bin/phpcs'\n}\ndef test() {\n  sh 'vendor/bin/pest'\n}\n";
        $text = $defs . "pipeline {\n  stages { stage('a') { steps {\n    warnError('x') { lint() }\n    warnError('y') { test() }\n    test()\n  } } }\n}\n";
        expect(jenkinsSplit($text))->toBe(['commands' => ['vendor/bin/pest'], 'nonGating' => ['vendor/bin/phpcs (warnError)']]);
    });

    test('calls inside a called def are followed, a def header and a member call are not calls', function () {
        $text = "def inner() {\n  sh 'vendor/bin/phpstan analyse'\n}\ndef outer() {\n  inner()\n}\ndef never() {\n  sh 'vendor/bin/phpunit'\n}\npipeline {\n  stages { stage('a') { steps {\n    outer()\n    helper.never()\n  } } }\n}\n";
        expect(jenkinsSplit($text)['commands'])->toBe(['vendor/bin/phpstan analyse']);
    });
});

describe('read: argument scan bound', function () {
    test('reads an argument list up to 256 tokens and ignores a longer one', function () {
        $filler = static fn(int $n): string => str_repeat('a, ', $n);
        $within = "pipeline {\n  stages { stage('a') { steps {\n    sh(script: 'vendor/bin/phpunit', " . $filler(124) . "x: 1)\n  } } }\n}\n";
        $beyond = "pipeline {\n  stages { stage('a') { steps {\n    sh(script: 'vendor/bin/phpunit', " . $filler(126) . "x: 1)\n  } } }\n}\n";
        expect(array_column(JenkinsSteps::read($within)['commands'], 'text'))->toBe(['vendor/bin/phpunit'])
            ->and(JenkinsSteps::read($beyond)['commands'])->toBe([]);
    });
});

describe('read: non-gating steps', function () {
    test('skips a step that returns its status instead of failing the build', function () {
        expect(jenkinsRows("        sh(script: 'vendor/bin/pint --test', returnStatus: true)"))->toBe([])
            ->and(jenkinsRows("        sh(returnStatus: true, script: 'vendor/bin/pest')"))->toBe([])
            ->and(jenkinsRows("        sh script: 'psalm', returnStatus: true"))->toBe([])
            ->and(jenkinsRows("        sh(script: 'vendor/bin/phpcs', returnStatus: false)"))->toBe(['6:vendor/bin/phpcs'])
            // a returnStatus: that is not the literal false may be true
            ->and(jenkinsRows("        sh(script: 'vendor/bin/phan', returnStatus: flag)"))->toBe([]);
    });

    test('catchError gates unless its buildResult is SUCCESS, UNSTABLE or null', function () {
        $wrap = static fn(string $block): string => "pipeline {\n  stages { stage('a') { steps {\n    {$block}\n  } } }\n}\n";
        expect(jenkinsSplit($wrap("catchError(buildResult: 'FAILURE', stageResult: 'FAILURE') { sh './vendor/bin/phpunit' }"))['commands'])->toBe(['./vendor/bin/phpunit'])
            ->and(jenkinsSplit($wrap("catchError { sh 'vendor/bin/pest' }"))['commands'])->toBe(['vendor/bin/pest'])
            ->and(jenkinsSplit($wrap("catchError(message: 'x') { sh 'vendor/bin/phpcs' }"))['commands'])->toBe(['vendor/bin/phpcs']);
        foreach (["'SUCCESS'", "'UNSTABLE'", 'null'] as $result) {
            $split = jenkinsSplit($wrap("catchError(buildResult: {$result}) { sh 'vendor/bin/psalm' }"));
            expect($split['commands'])->toBe([])
                ->and($split['nonGating'])->toHaveCount(1)
                ->and($split['nonGating'][0])->toContain('vendor/bin/psalm (catchError(buildResult: ');
        }
    });

    test('warnError, post and returnStatus are non-gating and keep their reason', function () {
        $text = "pipeline {\n  stages { stage('a') { steps {\n    warnError('x') { sh 'vendor/bin/phpcs' }\n    sh(script: 'vendor/bin/pint', returnStatus: true)\n  } } }\n  post { always { sh 'vendor/bin/phan' } }\n}\n";
        expect(jenkinsSplit($text))->toBe([
            'commands' => [],
            'nonGating' => ['vendor/bin/phpcs (warnError)', 'vendor/bin/pint (returnStatus: true)', 'vendor/bin/phan (a post block)'],
        ]);
    });

    test('keeps the steps that follow a skipped block', function () {
        $text = "pipeline {\n  agent any\n  stages { stage('a') { steps {\n    catchError(buildResult: 'SUCCESS') { sh 'a' }\n    sh 'vendor/bin/phpunit'\n    warnError('x') { sh 'b' }\n    sh 'vendor/bin/pest'\n  } } }\n}\n";
        expect(jenkinsFileCommands($text))->toBe(['vendor/bin/phpunit', 'vendor/bin/pest']);
    });
});

describe('read: non-gating steps, by the status model alone', function () {
    beforeEach(fn() => CreditGrammar::lift(true));
    afterEach(fn() => CreditGrammar::lift(false));

    test('catchError(buildResult: ...) is found past nested parentheses', function () {
        $text = "pipeline {\n agent any\n stages { stage('a') { steps {\n catchError(message: foo(bar(1)), buildResult: 'UNSTABLE') { sh 'vendor/bin/phpunit' }\n } } }\n}\n";
        $steps = JenkinsSteps::read($text);
        expect($steps['commands'])->toBe([])
            ->and($steps['nonGating'][0]['why'])->toBe('catchError(buildResult: UNSTABLE)');
    });
});

describe('read: try/catch', function () {
    test('a try whose catch swallows the failure is non-gating', function () {
        $text = jenkinsScript("try { sh 'vendor/bin/phpstan analyze src' } catch (err) { echo \"continuing\" }");
        expect(jenkinsSplit($text))->toBe(['commands' => [], 'nonGating' => ['vendor/bin/phpstan analyze src (try/catch swallows the failure)']]);
    });

    test('a catch that rethrows or fails the build, and try/finally without catch, stay gating', function () {
        foreach ([
            "try { sh 'vendor/bin/phpunit' } catch (err) { throw err }",
            "try { sh 'vendor/bin/phpunit' } catch (err) { error 'tests failed' }",
            "try { sh 'vendor/bin/phpunit' } catch (err) { currentBuild.result = 'FAILURE' }",
            "try { sh 'vendor/bin/phpunit' } finally { echo 'done' }",
        ] as $block) {
            $split = jenkinsSplit(jenkinsScript($block));
            expect($split['commands'])->toBe(['vendor/bin/phpunit'], $block);
        }
    });

    test('a catch parameter named error and a member access are not rethrows, every catch is checked', function () {
        // what follows the try => whether the step in it still gates (it is read as a command) or is swallowed (read as non-gating)
        $cases = [
            'catch (error) { echo error.getMessage() }' => false,
            'catch (Exception error) { echo "failed: ${error}" }' => false,
            'catch (err) { echo err.error }' => false,
            'catch (err) { error("failed") }' => true,
            'catch (error) { error(error.message) }' => true,
            'catch (e) { error msg }' => true,
            'catch (e) { logger.error("x") }' => false,
            "catch (e) { logger.error 'x' }" => false,
            "catch (error) { error 'x' }" => false,
            "catch (err) { error 'failed' }" => true,
            'catch (err) { throw err }' => true,
            "catch (a) { echo 'a' } catch (b) { echo 'b' }" => false,
            "catch (a) { echo 'a' } catch (b) { error 'b' }" => true,
            "catch (a) { throw a } catch (b) { echo 'b' }" => true,
        ];
        foreach ($cases as $catch => $gates) {
            $read = JenkinsSteps::read(jenkinsScript("try { sh 'vendor/bin/pest' } {$catch}"));
            expect(array_column($read[$gates ? 'commands' : 'nonGating'], 'text'))->toBe(['vendor/bin/pest'], $catch);
        }
    });

    test('a catch after a nested try is matched to its own try', function () {
        $text = jenkinsScript("try { try { sh 'vendor/bin/pest' } catch (a) { echo 'x' } } catch (b) { throw b }");
        expect(jenkinsSplit($text))->toBe(['commands' => [], 'nonGating' => ['vendor/bin/pest (try/catch swallows the failure)']]);
    });

    test('Result.FAILURE and setResult in a catch fail the build; echo, a named argument and a variable do not', function () {
        $verdict = static fn(string $catch): string => Levels::of([
            'composer.json' => F::manifest(['test' => 'vendor/bin/phpunit']),
            'Jenkinsfile' => "pipeline {\n  agent any\n  stages {\n    stage('t') {\n      steps {\n        script {\n          try {\n            sh 'vendor/bin/phpunit'\n          } catch (e) {\n            {$catch}\n          }\n        }\n      }\n    }\n  }\n}\n",
        ], 'test-script');
        expect($verdict('currentBuild.result = Result.FAILURE'))->toBe('structurally-wired')
            ->and($verdict('currentBuild.result = hudson.model.Result.FAILURE'))->toBe('structurally-wired')
            ->and($verdict("currentBuild.rawBuild.setResult(Result.FAILURE)"))->toBe('structurally-wired')
            ->and($verdict("currentBuild.setResult('FAILURE')"))->toBe('structurally-wired')
            ->and($verdict("currentBuild.result = 'FAILURE'"))->toBe('structurally-wired')
            ->and($verdict("notify(status: 'FAILURE')"))->toBe('configured')
            ->and($verdict("def status = 'FAILURE'"))->toBe('configured')
            ->and($verdict("echo 'FAILURE'"))->toBe('configured')
            ->and($verdict("currentBuild.description = 'FAILURE'"))->toBe('configured');
    });
});

describe('read: try/catch, by the status model alone', function () {
    beforeEach(fn() => CreditGrammar::lift(true));
    afterEach(fn() => CreditGrammar::lift(false));

    test('a rethrow in a catch nested in a catch is seen, and a catch parameter named error is not a step call', function () {
        $read = static fn(string $body): array => JenkinsSteps::read("pipeline {\n agent any\n stages { stage('a') { steps { script {\n{$body}\n } } } }\n}\n");
        expect($read("try { sh 'vendor/bin/phpunit' } catch (e) { try { x() } catch (f) { error 'no' } }")['commands'])->toHaveCount(1)
            ->and($read("try { sh 'vendor/bin/phpunit' } catch (e) { throw e }")['commands'])->toHaveCount(1)
            ->and($read("try { sh 'vendor/bin/phpunit' } catch (error) { echo error.message }")['commands'])->toHaveCount(0)
            ->and($read("try { sh 'vendor/bin/phpunit' } catch (error) { error(error.message) }")['commands'])->toHaveCount(1);
    });
});

describe('read: a `when` that may skip a stage credits nothing', function () {
    test('an expression { … } or a not { … } in a `when` costs the credit of the file, a branch alone does not', function () {
        $level = static fn(string $when): string => Levels::of(
            ['Jenkinsfile' => "pipeline {\n  agent any\n  stages {\n    stage('x') {\n      {$when}\n      steps {\n        sh 'vendor/bin/phpunit'\n      }\n    }\n  }\n}\n"],
            'test-script',
        );
        foreach (['when { not { branch "main" } }', 'when { not { expression { return true } } }', 'when { expression { return 1 == 2 } }', 'when { expression { env.X == "1" } }', 'when { expression { return false } }', 'when { allOf { branch "main"; not { changeRequest() } } }'] as $when) {
            expect($level($when))->toBe('configured', $when);
        }
        expect($level('when { branch "main" }'))->toBe('structurally-wired')->and($level(''))->toBe('structurally-wired');
    });
});

describe('read: the body of a bat or sh step', function () {
    test('reads a Windows path, joins a continuation and takes no command from a heredoc body', function () {
        $steps = "    bat 'vendor\\\\bin\\\\phpunit'\n    sh '''\n      vendor/bin/phpcs \\\n        src\n      cat <<EOF\n      vendor/bin/psalm\n      EOF\n    '''\n";
        $files = ['Jenkinsfile' => "pipeline {\n  agent any\n  stages { stage('a') { steps {\n{$steps}  } } }\n}\n"];
        expect(Levels::of($files, 'test-script'))->toBe('structurally-wired')
            ->and(Levels::of($files, 'lint-script'))->toBe('structurally-wired')
            ->and(Levels::of($files))->toBe('absent');
    });
});

describe('read: what a multi-line step exits with, by its shell and by the status model alone', function () {
    beforeEach(fn() => CreditGrammar::lift(true));
    afterEach(fn() => CreditGrammar::lift(false));

    test('a multi-line bat step exits with its last command; in an sh step every command can fail the step', function () {
        $steps = CiConfigs::jenkinsSteps("pipeline {\n agent any\n stages { stage('a') { steps {\n bat \"\"\"\nvendor/bin/phpunit\nvendor/bin/phpcs\n\"\"\"\n sh \"\"\"\nvendor/bin/phpunit\nvendor/bin/phpcs\n\"\"\"\n } } }\n}\n");
        expect(array_map(static fn(string $text): array => Shell::recognizeChecks($text), array_column($steps['commands'], 'text')))->toBe([[], ['lint'], ['test'], ['lint']]);
    });

    test('credits a check that `if ($LASTEXITCODE -ne 0) { exit 1 }` follows in powershell and pwsh, not in bat', function () {
        $read = static function (string $step): bool {
            $text = "pipeline {\n  agent any\n  stages {\n    stage('x') {\n      steps {\n        {$step} '''\nphp vendor/bin/phpunit\nif (\$LASTEXITCODE -ne 0) { exit 1 }\nWrite-Output done\n'''\n      }\n    }\n  }\n}\n";
            foreach (JenkinsSteps::read($text)['commands'] as $command) {
                if (ShellSegments::candidates($command['text']) !== []) {
                    return true;
                }
            }

            return false;
        };
        expect($read('powershell'))->toBeTrue()->and($read('pwsh'))->toBeTrue()->and($read('bat'))->toBeFalse();
    });
});
