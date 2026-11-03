<?php

declare(strict_types=1);

use Trellis\Safeguards\ConfigText;
use Trellis\Safeguards\CreditGrammar;
use Trellis\Safeguards\Hooks;
use Trellis\Safeguards\Shell;
use Trellis\Safeguards\ShellSegments;
use Trellis\Tests\Safeguards\Support\Recognition;
use Trellis\Tests\Safeguards\Support\Steps;

// No upstream test: ShellSegments has no upstream file. Pins what a command is read behind:
// prefix wrappers and interpreters, container and dev-environment commands, the body of a
// shell `-c`, a quoted word as a command line, and the package runners.

beforeEach(fn() => ConfigText::resetBudget());
afterEach(fn() => ConfigText::resetBudget());

describe('candidates behind a wrapper', function () {
    test('strip assignments, keywords and prefix wrappers', function () {
        $wrapped = [
            'FOO=1 BAR="a b" vendor/bin/phpunit',
            'sudo vendor/bin/phpunit', 'sudo -u ci -E vendor/bin/phpunit', 'env FOO=1 vendor/bin/phpunit', 'env -i vendor/bin/phpunit',
            'time vendor/bin/phpunit', 'nice -n 10 vendor/bin/phpunit', 'nohup vendor/bin/phpunit', 'exec vendor/bin/phpunit',
            'command vendor/bin/phpunit', 'timeout 60 vendor/bin/phpunit', 'timeout -s KILL 60 vendor/bin/phpunit',
            'echo x | xargs -n1 vendor/bin/phpunit', '"vendor/bin/phpunit" --colors',
        ];
        expect(Recognition::kinds($wrapped))->toBe(array_fill_keys($wrapped, 'test'));
        // the keywords are stripped, but a condition (and a negation) is a place where a failure does not fail the script
        $conditions = ['if vendor/bin/phpunit; then echo ok; fi', 'while ! vendor/bin/phpunit; do :; done', 'elif vendor/bin/phpunit; then :'];
        expect(Recognition::kinds($conditions))->toBe(array_fill_keys($conditions, null));
        expect(Shell::recognizeCheck('command -v phpunit'))->toBeNull();
    });

    test('phpdbg, travis_wait, xvfb-run, gosu and the other prefix wrappers keep their checks', function () {
        expect(Shell::hasCoverageMinimum('phpdbg -qrr vendor/bin/infection --min-msi=80'))->toBeTrue()
            ->and(Shell::recognizeChecks('phpdbg -qrr vendor/bin/phpunit'))->toBe(['test']);
        $wrapped = [
            'travis_wait vendor/bin/phpunit', 'travis_wait 30 vendor/bin/phpunit', 'travis_retry vendor/bin/phpunit',
            'xvfb-run -a vendor/bin/phpunit', 'xvfb-run -s "-screen 0" vendor/bin/phpunit', 'gosu www vendor/bin/phpunit',
            'su-exec www vendor/bin/phpunit', 'npx --yes vendor/bin/phpunit',
        ];
        expect(Recognition::kinds($wrapped))->toBe(array_fill_keys($wrapped, 'test'));
        expect(Shell::recognizeChecks('parallel -j4 php -l {}'))->toBe(['lint'])
            ->and(Shell::recognizeChecks('parallel -j 4 vendor/bin/phpcs ::: a b'))->toBe(['lint']);
    });

    test('see through php and a bare variable as an interpreter', function () {
        $php = [
            'php vendor/bin/pest', 'php -d x=1 vendor/bin/pest', 'php -dmemory_limit=-1 vendor/bin/pest', '@php vendor/bin/pest',
            'php8.3 vendor/bin/pest', 'php83 vendor/bin/pest', '/usr/bin/php vendor/bin/pest', 'php${V} vendor/bin/pest',
            '$PHP_BIN vendor/bin/pest', '"$PHP" vendor/bin/pest', '${PHP} vendor/bin/pest', 'php -c php.ini vendor/bin/pest',
        ];
        expect(Recognition::kinds($php))->toBe(array_fill_keys($php, 'test'));
        expect(Shell::recognizeCheck('php -dmemory_limit=-1 vendor/bin/phpstan analyse'))->toBe('typecheck')
            ->and(Shell::recognizeCheck('php -l src/a.php'))->toBe('lint')
            ->and(Shell::recognizeCheck('php8.3 -l src/a.php'))->toBe('lint');
    });

    test('python wraps only a .py script, and php only reads the options it knows', function () {
        expect(Recognition::byTool('sqlmap', 'python sqlmap.py -u url'))->toBeTrue()
            ->and(Recognition::byTool('sqlmap', 'python3 sqlmap/sqlmap.py --batch -r req'))->toBeTrue()
            ->and(Shell::recognizeChecks('php -l phpunit'))->toBe(['lint'])
            ->and(Shell::recognizeChecks('php -r "echo 1;" vendor/bin/phpunit'))->toBe([])
            ->and(Shell::recognizeChecks('php -n -q -d x=y -dmemory_limit=-1 -c php.ini vendor/bin/phpunit'))->toBe(['test'])
            ->and(Shell::recognizeChecks('php -f vendor/bin/phpunit'))->toBe(['test'])
            ->and(Shell::recognizeChecks('php -i vendor/bin/phpunit'))->toBe([])
            ->and(Shell::recognizeChecks('hhvm vendor/bin/phpunit'))->toBe(['test']);
    });

    test('a php script is not its own candidate, but php -l still lints and php x.php still runs x.php', function () {
        expect(ShellSegments::analyse('php artisan test')['gating'])->toBe(['artisan test'])
            ->and(Shell::recognizeChecks('php -l src/a.php'))->toBe(['lint'])
            ->and(Shell::recognizeChecks('php -d memory_limit=-1 -l src'))->toBe(['lint'])
            ->and(Shell::recognizeChecks('@php vendor/bin/phpunit'))->toBe(['test'])
            ->and(Shell::isExecutableRunner('php scripts/check.php'))->toBeTrue();
    });

    test('see through composer exec, find -exec and shell -c', function () {
        $wrapped = [
            'composer exec phpunit' => 'test', 'composer exec -- phpunit' => 'test', 'composer --no-interaction exec -- pint --test' => 'lint',
            'find src -name "*.php" -exec php -l {} +' => 'lint', 'find . -exec vendor/bin/phpcs {} +' => 'lint',
            'find src -name "*.php" -exec php -l {} \;' => null, "find src -name '*.php' -exec php -l {} ';'" => null,
            'find src -name "*.php" -ok php -l {} \;' => null,
            'sh -c "vendor/bin/phpunit"' => 'test', "bash -lc 'composer lint && vendor/bin/phpcs'" => 'lint',
            'bash -c "echo vendor/bin/phpunit"' => null,
        ];
        expect(Recognition::kinds(array_keys($wrapped)))->toBe($wrapped);
    });
});

describe('wrappers that pass a failure on, and a detached container, by the status model alone', function () {
    beforeEach(fn() => CreditGrammar::lift(true));
    afterEach(fn() => CreditGrammar::lift(false));

    test('xargs, timeout, env, sudo, nice, docker run and docker exec pass a failure on; a detached container does not', function () {
        $c = Steps::CHECK;
        foreach (["echo a | xargs {$c}", "timeout 5 {$c}", "env A=1 {$c}", "sudo {$c}", "docker run --rm img {$c}", "docker exec -t box {$c}", "nice {$c}"] as $command) {
            expect(Shell::recognizeChecks($command))->toBe(['typecheck'], $command);
        }
        foreach (["docker run -d img {$c}", "docker run --detach img {$c}", "docker exec -d box {$c}"] as $command) {
            expect(Shell::recognizeChecks($command))->toBe([], $command)
                ->and(Shell::recognizeMaskedChecks($command))->toBe(['typecheck'], $command);
        }
    });
});

describe('container and dev-environment wrappers', function () {
    test('subcommands that do not run a command wrap nothing', function () {
        $none = [
            'docker build -t phpunit .', 'docker build -t app .', 'docker pull phpunit', 'docker tag phpunit x',
            'docker run --name phpunit img echo hi', 'docker compose build phpunit', 'docker-compose logs phpunit',
            'docker volume create phpunit', 'ddev describe phpunit', 'lando info phpunit', 'symfony server:start phpunit',
            'python phpunit', 'python -m phpunit',
        ];
        expect(Recognition::kinds($none))->toBe(array_fill_keys($none, null));
    });

    test('run and exec walk the options to the image and read the command after it', function () {
        $wrapped = [
            'docker run --rm -v "$PWD":/app img vendor/bin/phpunit', 'docker compose exec -T app vendor/bin/phpunit',
            'docker run -h host img vendor/bin/phpunit', 'docker run --rm img phpunit', 'docker container exec app vendor/bin/phpunit',
            'docker-compose run --rm php vendor/bin/phpunit', 'podman exec c vendor/bin/phpunit', 'podman-compose run app phpunit',
            'docker compose -f ci.yml run --rm app phpunit', 'docker run --env=A=b img vendor/bin/phpunit',
            'docker run img bash -c "vendor/bin/phpunit"', 'docker run img php -d memory_limit=-1 vendor/bin/phpunit',
            'docker exec app php -d x=1 vendor/bin/phpunit', 'sudo docker exec app php vendor/bin/phpunit',
        ];
        expect(Recognition::kinds($wrapped))->toBe(array_fill_keys($wrapped, 'test'));
        expect(Recognition::byTool('composer audit', 'docker compose exec -T app composer audit'))->toBeTrue();
    });

    test('dev environments read only position 1 as the command', function () {
        $wrapped = [
            'ddev exec vendor/bin/phpunit', 'ddev php vendor/bin/phpunit', 'fin exec vendor/bin/phpunit', 'symfony php vendor/bin/phpunit',
            'symfony run vendor/bin/phpunit', 'lando phpunit', 'sail phpunit', 'sail artisan test', 'lando ssh -c "vendor/bin/phpunit"',
        ];
        expect(Recognition::kinds($wrapped))->toBe(array_fill_keys($wrapped, 'test'));
        expect(Recognition::byTool('composer validate', 'ddev composer validate'))->toBeTrue()
            ->and(Recognition::byTool('composer audit', 'lando composer audit'))->toBeTrue()
            ->and(Recognition::byTool('composer validate', 'sail composer validate'))->toBeTrue();
    });

    test('wp-env run wraps the command like a container, optionally behind npx', function () {
        expect(Shell::recognizeChecks('npx wp-env run tests-cli vendor/bin/phpunit'))->toBe(['test'])
            ->and(Shell::recognizeChecks('wp-env run tests-cli --env-cwd=wp-content/plugins/x vendor/bin/phpunit'))->toBe(['test'])
            ->and(Shell::recognizeChecks('wp-env run tests-cli --env-cwd wp-content/plugins/x -- vendor/bin/phpcs'))->toBe(['lint'])
            ->and(Shell::extractRunReferences('wp-env run cli --env-cwd=x composer test'))->toBe(['test'])
            ->and(Shell::recognizeChecks('wp-env start'))->toBe([])
            ->and(Shell::recognizeChecks('wp-env run cli'))->toBe([])
            ->and(Shell::recognizeChecks('wp-env run tests-cli echo vendor/bin/phpunit'))->toBe([]);
    });

    test('every value-less container flag leaves the image and command in place', function () {
        foreach (['--rm', '-t', '-i', '-it', '-ti', '-T', '--init', '--privileged', '--no-deps', '--service-ports', '--tty', '--interactive'] as $flag) {
            expect(Shell::recognizeChecks("docker run {$flag} img vendor/bin/phpunit"))->toBe(['test'], $flag);
        }
        // a detached container returns at once, whatever the command in it does: it runs, and does not gate
        foreach (['-d', '--detach'] as $flag) {
            expect(Shell::recognizeChecks("docker run {$flag} img vendor/bin/phpunit"))->toBe([], $flag)
                ->and(Shell::recognizeMaskedChecks("docker run {$flag} img vendor/bin/phpunit"))->toBe(['test'], $flag);
        }
        expect(Shell::recognizeChecks('docker run --name n img vendor/bin/phpunit'))->toBe(['test'])
            ->and(Shell::recognizeChecks('docker run --unknown-flag img'))->toBe([]);
    });

    test('the info-flag drop applies per candidate, from its own start', function () {
        expect(Shell::recognizeChecks('docker run -h host img vendor/bin/phpunit'))->toBe(['test'])
            ->and(Shell::recognizeChecks('docker run img vendor/bin/phpunit --help'))->toBe([]);
    });
});

describe('the body of a shell -c: the token and its lines', function () {
    test('the token after -c is the body, whatever follows it', function () {
        expect(Shell::recognizeChecks('docker exec app sh -c "vendor/bin/phpunit --version" 2>&1'))->toBe([])
            ->and(Shell::recognizeChecks('docker exec app sh -c "vendor/bin/phpunit" 2>&1'))->toBe(['test'])
            ->and(Shell::recognizeChecks('bash -c "cd x && vendor/bin/phpunit" 2>&1'))->toBe(['test'])
            ->and(Shell::recognizeChecks("sh -c 'vendor/bin/phpcs src' > out.log"))->toBe(['lint'])
            ->and(Shell::recognizeChecks('sh -c vendor/bin/phpunit'))->toBe(['test'])
            ->and(Shell::recognizeMaskedChecks('bash -c "vendor/bin/phpunit" 2>&1 || true'))->toBe(['test']);
    });

    test('a quoted multi-line script after bash -c is read line by line', function () {
        $command = "docker run --rm img bash -c \"\ncomposer install\nvendor/bin/phpunit\n\"";
        expect(Shell::recognizeChecks($command))->toBe(['test'])
            ->and(Shell::extractRunReferences("docker run img sh -c 'echo a\ncomposer lint'"))->toBe(['lint']);
    });

    test('su -c wraps like bash -c, with or without a user', function () {
        expect(Shell::recognizeChecks("su -c 'vendor/bin/phpunit'"))->toBe(['test'])
            ->and(Shell::recognizeChecks("su www-data -c 'vendor/bin/phpunit'"))->toBe(['test']);
    });
});

describe('the body of a shell -c: nested bodies, by the status model alone', function () {
    beforeEach(fn() => CreditGrammar::lift(true));
    afterEach(fn() => CreditGrammar::lift(false));

    test('nested sh -c bodies are read to the third level and not beyond', function () {
        $nest = static function (int $depth): string {
            $command = 'vendor/bin/phpunit';
            for ($d = 1; $d <= $depth; $d++) {
                $quote = $d % 2 === 1 ? '"' : "'";
                $inner = $quote === '"' ? addcslashes($command, '"\\$`') : str_replace("'", "'\\''", $command);
                $command = 'sh -c ' . $quote . $inner . $quote;
            }

            return $command;
        };
        expect(Shell::recognizeChecks($nest(3)))->toBe(['test'])
            ->and(Shell::recognizeChecks($nest(4)))->toBe([]);
    });
});

describe('a quoted word is a command line only when it is the last word', function () {
    test('a quoted word that ends the command is a command line', function () {
        expect(ShellSegments::candidates("wp-env run cli 'vendor/bin/phpunit --testsuite a'"))->toBe(['vendor/bin/phpunit --testsuite a']);
    });

    test('a quoted word followed by more words is an argument', function () {
        expect(ShellSegments::candidates('wp-env run cli "vendor/bin/phpstan analyse" --version'))->toBe([])
            ->and(Shell::recognizeChecks('wp-env run cli "vendor/bin/phpstan analyse" --version'))->toBe([]);
    });

    test('a quoted path to the interpreter is a program, not a command line', function () {
        expect(ShellSegments::candidates('"C:\Program Files\PHP\php.exe" vendor/bin/phpunit'))->toBe(['vendor/bin/phpunit'])
            ->and(Shell::recognizeChecks('"C:\Program Files\PHP\php.exe" vendor/bin/phpunit'))->not->toBe([]);
    });

    test('a quoted command line with an info flag is not a check; a quoted argument that holds one does not drop the check', function () {
        expect(Shell::recognizeChecks("wp-env run cli 'phpunit --version'"))->toBe([])
            ->and(Shell::recognizeChecks('"vendor/bin/phpunit --help"'))->toBe([])
            ->and(Shell::recognizeChecks("wp-env run cli 'phpunit --filter x'"))->toBe(['test'])
            ->and(Shell::recognizeChecks('wp-env run cli "phpunit --version && phpunit"'))->toBe(['test'])
            ->and(Shell::recognizeChecks('phpunit --filter "foo --help"'))->toBe(['test']);
    });
});

describe('package runners', function () {
    test('read the binary behind npx, pnpm, yarn, npm, pipx and bundle', function () {
        expect(Shell::invokesJscpd('npx jscpd src'))->toBeTrue()
            ->and(Shell::invokesJscpd('pnpm dlx jscpd src'))->toBeTrue()
            ->and(Shell::invokesJscpd('pnpm exec jscpd src'))->toBeTrue()
            ->and(Shell::invokesJscpd('bunx jscpd src'))->toBeTrue()
            ->and(Shell::invokesJscpd('yarn jscpd src'))->toBeTrue()
            ->and(Shell::invokesJscpd('npm exec -- jscpd src'))->toBeTrue()
            ->and(Shell::invokesJscpd('node_modules/.bin/jscpd src'))->toBeTrue()
            ->and(Shell::invokesJscpd('npm install -g jscpd'))->toBeFalse()
            ->and(Shell::invokesJscpd('yarn add jscpd'))->toBeFalse()
            ->and(Shell::invokesJscpd('echo jscpd'))->toBeFalse();
        expect(Hooks::runsHooks('pipx run pre-commit run --all-files'))->toBeTrue()
            ->and(Hooks::runsHooks('python -m pre_commit run'))->toBeTrue()
            ->and(Hooks::runsHooks('bundle exec lefthook run pre-commit'))->toBeTrue()
            ->and(Hooks::runsHooks('pnpm exec lefthook run'))->toBeTrue()
            ->and(Hooks::runsHooks('python -m pip install pre-commit'))->toBeFalse();
    });

    test('read a versioned tool word behind a JS runner, and the hook runner behind uv and bare pnpm', function () {
        expect(Shell::invokesJscpd('npx jscpd@3 src'))->toBeTrue()
            ->and(Shell::invokesJscpd('pnpm dlx jscpd@latest src'))->toBeTrue()
            ->and(Shell::invokesJscpd('bunx jscpd@^3.5 src'))->toBeTrue()
            ->and(Shell::invokesJscpd('npm run jscpd'))->toBeFalse()
            ->and(Shell::invokesJscpd('npm install jscpd@3'))->toBeFalse()
            ->and(Hooks::runsHooks('uv run pre-commit run --all-files'))->toBeTrue()
            ->and(Hooks::runsHooks('uvx pre-commit run'))->toBeTrue()
            ->and(Hooks::runsHooks('pnpm lefthook run pre-commit'))->toBeTrue()
            ->and(Hooks::runsHooks('uv pip install pre-commit'))->toBeFalse();
    });
});
