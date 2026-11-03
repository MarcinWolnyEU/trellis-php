<?php

declare(strict_types=1);

use Trellis\Safeguards\ConfigText;
use Trellis\Safeguards\CreditGrammar;
use Trellis\Safeguards\PhpstanIncludes;
use Trellis\Tests\Safeguards\Support\SafeguardFixtures as F;
use Trellis\Tests\Support\TempDir;

// No upstream test: PhpstanIncludes has no upstream file. A phpstan run wires PHPat only when it loads the configuration
// that registers PHPat: the default PHPStan finds, or the file `-c` names, and the files those include inside the repository.

beforeEach(function () {
    $this->repo = TempDir::create('trellis-safeguards-');
    $this->result = fn(string $id): array => F::result($this->repo, $id);
    // a configuration that registers PHPat
    $this->phpat = "includes:\n    - vendor/phpat/phpat/extension.neon\n";
    // the level of the architecture check when a composer script and a CI step both run `$command`
    $this->levelWith = function (string $command): string {
        F::put($this->repo, 'composer.json', F::manifest(['stan' => $command]));
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow([$command]));

        return ($this->result)('architecture-check')['evidence'];
    };
    ConfigText::resetBudget();
});

afterEach(function () {
    TempDir::remove($this->repo);
});

describe('the configuration PHPStan loads and the files it includes', function () {
    test('the first of phpstan.neon, phpstan.neon.dist, phpstan.dist.neon that exists is the one loaded', function () {
        expect(PhpstanIncludes::DEFAULTS)->toBe(['phpstan.neon', 'phpstan.neon.dist', 'phpstan.dist.neon']);
        F::put($this->repo, 'phpstan.neon.dist', $this->phpat);
        expect(($this->levelWith)('vendor/bin/phpstan analyse'))->toBe('structurally-wired');
        F::put($this->repo, 'phpstan.neon', "parameters:\n    level: 5\n");
        expect(($this->levelWith)('vendor/bin/phpstan analyse'))->toBe('configured');
        expect(($this->levelWith)('vendor/bin/phpstan analyse -c phpstan.neon.dist'))->toBe('structurally-wired');
        F::put($this->repo, 'phpstan.neon', "includes:\n    - phpstan.neon.dist\n");
        expect(($this->levelWith)('vendor/bin/phpstan analyse'))->toBe('structurally-wired');
    });

    test('-c names a file whose includes: name the one that declares PHPat, inside the repository only', function () {
        F::put($this->repo, 'phpstan.neon.dist', $this->phpat);
        F::put($this->repo, 'phpstan.neon', "parameters:\n    level: 5\n");
        F::put($this->repo, 'config/stan.neon', "includes:\n    - ../phpstan.neon.dist\n    - %rootDir%/../../x.neon\n");
        expect(($this->levelWith)('vendor/bin/phpstan analyse -c config/stan.neon'))->toBe('structurally-wired')
            ->and(($this->levelWith)('vendor/bin/phpstan analyse -c phpstan.neon'))->toBe('configured');
        // a path that leaves the root is not followed, also when a file of that name is in the root
        F::put($this->repo, 'outside.neon', "includes:\n    - phpstan.neon.dist\n");
        F::put($this->repo, 'config/stan.neon', "includes:\n    - ../../outside.neon\n");
        expect(($this->levelWith)('vendor/bin/phpstan analyse -c config/stan.neon'))->toBe('configured');
    });

    test('includes are followed through four files and no further, and a cycle of includes ends', function () {
        for ($i = 0; $i < 6; $i++) {
            F::put($this->repo, "c{$i}.neon", "includes:\n    - c" . ($i + 1) . ".neon\n");
        }
        F::put($this->repo, 'c6.neon', "includes:\n    - phpstan.neon.dist\n");
        F::put($this->repo, 'phpstan.neon.dist', $this->phpat);
        // c0 -> c1 -> c2 -> c3 -> c4 -> c5 -> c6: six hops, past the depth; the .dist is not loaded by it either
        expect(($this->levelWith)('vendor/bin/phpstan analyse -c c0.neon'))->toBe('configured');
        F::put($this->repo, 'c3.neon', "includes:\n    - phpstan.neon.dist\n");
        expect(($this->result)('architecture-check')['evidence'])->toBe('structurally-wired');
        F::put($this->repo, 'c3.neon', "includes:\n    - c0.neon\n");
        expect(($this->result)('architecture-check')['evidence'])->toBe('configured');
    });
});

describe('-c is a path inside the repository, by the status model alone', function () {
    // Read with the credit gate lifted: what is pinned is the file a run names, on the status model alone.
    beforeEach(fn() => CreditGrammar::lift(true));
    afterEach(fn() => CreditGrammar::lift(false));

    test('phpstan analyse -c another.neon does not wire phpat', function () {
        F::put($this->repo, 'phpstan.neon', "includes:\n  - vendor/phpat/phpat/extension.neon\n");
        F::put($this->repo, 'phpstan-ci.neon', "parameters:\n  level: 9\n");
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['vendor/bin/phpstan analyse -c phpstan-ci.neon']));
        $named = ($this->result)('architecture-check');
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['vendor/bin/phpstan analyse -c phpstan.neon']));
        $same = ($this->result)('architecture-check');
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['vendor/bin/phpstan analyse']));
        $default = ($this->result)('architecture-check');
        expect($named['evidence'])->toBe('configured')
            ->and($same['evidence'])->toBe('structurally-wired')
            ->and($default['evidence'])->toBe('structurally-wired');
    });

    test('./ segments and .. are resolved; a name that only ends alike, or is outside the root, is another file', function () {
        F::put($this->repo, 'phpstan.neon', $this->phpat);
        $level = fn(string $path): string => ($this->levelWith)("vendor/bin/phpstan analyse -c {$path}");
        $same = ['phpstan.neon', './phpstan.neon', 'config/../phpstan.neon', '"./phpstan.neon"'];
        $other = ['.phpstan.neon', '../phpstan.neon', '../../phpstan.neon', '/phpstan.neon', '...phpstan.neon'];
        expect(array_map($level, array_combine($same, $same)))->toBe(array_fill_keys($same, 'structurally-wired'))
            ->and(array_map($level, array_combine($other, $other)))->toBe(array_fill_keys($other, 'configured'));
    });

    test('PhpstanIncludes::resolve gives the path inside the repository, and null for one that leaves it, is absolute, or holds a parameter or a backslash', function () {
        expect(PhpstanIncludes::resolve('phpstan.neon', './a/../b.neon'))->toBe('b.neon')
            ->and(PhpstanIncludes::resolve('phpstan.neon', '.b.neon'))->toBe('.b.neon')
            ->and(PhpstanIncludes::resolve('phpstan.neon', '../b.neon'))->toBeNull()
            ->and(PhpstanIncludes::resolve('phpstan.neon', '/b.neon'))->toBeNull()
            ->and(PhpstanIncludes::resolve('phpstan.neon', 'a\\b'))->toBeNull()
            ->and(PhpstanIncludes::resolve('phpstan.neon', '%rootDir%/b'))->toBeNull()
            ->and(PhpstanIncludes::resolve('config/a.neon', '../b.neon'))->toBe('b.neon')
            ->and(PhpstanIncludes::resolve('config/a.neon', '../../b.neon'))->toBeNull();
    });
});
