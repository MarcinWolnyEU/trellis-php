<?php

declare(strict_types=1);

use Trellis\Safeguards\Context;
use Trellis\Safeguards\PestRuns;
use Trellis\Tests\Safeguards\Support\SafeguardFixtures as F;
use Trellis\Tests\Support\TempDir;

// No upstream test: PestRuns has no upstream file. Which Pest invocations run a test file: only those whose every argument
// selects no tests, with a configuration that holds the file; and when a composer script's Pest run may get arguments.

beforeEach(function () {
    $this->repo = TempDir::create('trellis-safeguards-');
    F::put($this->repo, 'phpunit.xml.dist', "<phpunit>\n  <testsuites>\n    <testsuite name=\"all\"><directory>tests</directory></testsuite>\n  </testsuites>\n</phpunit>\n");
    F::put($this->repo, 'phpunit.unit.xml', "<phpunit>\n  <testsuites>\n    <testsuite name=\"unit\"><directory>tests/Unit</directory></testsuite>\n  </testsuites>\n</phpunit>\n");
    $this->runs = fn(string $command): bool => PestRuns::runs(Context::loadSafeguardContext($this->repo), $command, 'tests/ArchTest.php');
});

afterEach(function () {
    TempDir::remove($this->repo);
});

describe('runs', function () {
    test('reads a Pest run whose arguments select no tests', function () {
        foreach ([
            'vendor/bin/pest',
            './vendor/bin/pest --ci --parallel --processes=4 --compact',
            'php -d memory_limit=1G vendor/bin/pest --coverage --min=80 --log-junit build/junit.xml 2>&1',
            'XDEBUG_MODE=coverage vendor/bin/pest --coverage-clover=coverage/clover.xml --colors=always > out.txt',
            'vendor/bin/pest --bail --stop-on-failure --fail-on-risky -d error_reporting=-1 -dmemory_limit=2G',
            'vendor/bin/pest --arch',
            'vendor/bin/pest "--ci" \'--compact\'',
            'pest',
            'vendor/pestphp/pest/bin/pest',
            'vendor/bin/pest -c phpunit.xml.dist',
            'vendor/bin/pest --configuration=phpunit.xml.dist',
            'composer install && vendor/bin/pest',
        ] as $command) {
            expect(($this->runs)($command))->toBeTrue($command);
        }
    });

    test('reads no run that may leave the file out or that it cannot read', function () {
        foreach ([
            'vendor/bin/pest --filter=Arch', 'vendor/bin/pest --filter Arch', 'vendor/bin/pest --testsuite=all',
            'vendor/bin/pest --testsuite all', 'vendor/bin/pest --group=arch', 'vendor/bin/pest --exclude-group=arch',
            'vendor/bin/pest --exclude-group arch', 'vendor/bin/pest --exclude-arch', 'vendor/bin/pest --exclude-filter=x',
            'vendor/bin/pest --dirty', 'vendor/bin/pest --shard=1/2', 'vendor/bin/pest --todos', 'vendor/bin/pest --notes',
            'vendor/bin/pest --flaky', 'vendor/bin/pest --retry', 'vendor/bin/pest --mutate', 'vendor/bin/pest --covers=App',
            'vendor/bin/pest --stop-on-skipped', 'vendor/bin/pest --stop-on-defect', 'vendor/bin/pest --stop-on-risky',
            'vendor/bin/pest --stop-on-warning', 'vendor/bin/pest --enforce-time-limit', 'vendor/bin/pest --enforce-time-limit --fail-on-risky',
            'vendor/bin/pest --list-tests', 'vendor/bin/pest --init',
            'vendor/bin/pest --no-configuration', 'vendor/bin/pest --test-directory=other', 'vendor/bin/pest --test-suffix=.php',
            'vendor/bin/pest tests/Unit', 'vendor/bin/pest tests/ArchTest.php', 'vendor/bin/pest -- --ci',
            'vendor/bin/pest $PEST_ARGS', 'vendor/bin/pest "--filter=x"', 'vendor/bin/pest --log-junit',
            'vendor/bin/pest --min 80', 'vendor/bin/pest -c phpunit.unit.xml', 'vendor/bin/pest -c', 'vendor/bin/pest -c --ci',
            'vendor/bin/pest --configuration missing.xml', 'cd packages/app && vendor/bin/pest', 'pushd app; vendor/bin/pest',
            'vendor/bin/phpunit', 'php artisan test', 'vendor/bin/paratest', 'echo vendor/bin/pest',
        ] as $command) {
            expect(($this->runs)($command))->toBeFalse($command);
        }
    });
});

describe('scriptArguments', function () {
    test('is null when no CI step or script hands a composer script arguments', function () {
        F::put($this->repo, 'composer.json', F::manifest(['test' => 'pest', 'ci' => ['@test', '@composer validate']]));
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['composer install --no-interaction', 'composer ci', 'composer run-script test']));
        expect(PestRuns::scriptArguments(Context::loadSafeguardContext($this->repo)))->toBeNull();
    });

    test('names the CI step or the script that does', function () {
        F::put($this->repo, 'composer.json', F::manifest(['test' => 'pest', 'ci' => ['@test']]));
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['composer test -- --filter=Arch']));
        expect(PestRuns::scriptArguments(Context::loadSafeguardContext($this->repo)))->toBe('.github/workflows/ci.yml line 7');
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['composer run test --exclude-group=arch']));
        expect(PestRuns::scriptArguments(Context::loadSafeguardContext($this->repo)))->toBe('.github/workflows/ci.yml line 7');
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['composer ci']));
        F::put($this->repo, 'composer.json', F::manifest(['test' => 'pest', 'ci' => ['@test --group=unit']]));
        expect(PestRuns::scriptArguments(Context::loadSafeguardContext($this->repo)))->toBe("script 'ci'");
        F::put($this->repo, 'composer.json', F::manifest(['test' => 'pest', 'ci' => ['@composer test -- --filter=x']]));
        expect(PestRuns::scriptArguments(Context::loadSafeguardContext($this->repo)))->toBe("script 'ci'");
    });
});
