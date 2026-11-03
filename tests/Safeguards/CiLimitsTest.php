<?php

declare(strict_types=1);

use Trellis\Safeguards\CiFiles;
use Trellis\Safeguards\ConfigText;
use Trellis\Tests\Safeguards\Support\ChildInspect;
use Trellis\Tests\Safeguards\Support\SafeguardFixtures as F;
use Trellis\Tests\Support\TempDir;

// No upstream test: the limits of one file. Reading stays total on a pathological CI file, Jenkinsfile or config file: each input is
// inspected in a child PHP at the default memory_limit of 128M (ChildInspect), with a generous bound on the processor time of the
// child and a bound five times as wide on the clock, which only catches a child that waits. The GitHub workflows are ones GitHub
// accepts (`on:` and `runs-on:`), since a refused workflow gates nothing.

/** A sparse file of `$bytes` bytes under `$repo`: its size is over a cap without the bytes being written. */
function ciLimitsSparse(string $repo, string $name, int $bytes): void
{
    $handle = fopen($repo . '/' . $name, 'w');
    ftruncate($handle, $bytes);
    fclose($handle);
}

describe('file sizes', function () {
    test('a 60 MB CI file is refused by its size before it is read', function () {
        $run = ChildInspect::result(static fn(string $repo) => ciLimitsSparse($repo, '.gitlab-ci.yml', 60 * 1024 * 1024));
        ChildInspect::endedWithin($run, 30.0)
            ->and($run['result']['evidence'])->toBe('unknown')
            ->and($run['result']['notes'])->toContain('exceeds the 1048576-byte limit');
    });

    test('a Jenkinsfile over 1 MiB is unknown and not parsed', function () {
        $run = ChildInspect::resultOfFile('Jenkinsfile', "pipeline {\n" . str_repeat('x', CiFiles::MAX_BYTES) . "\n}\n");
        expect($run['exit'])->toBe(0)
            ->and($run['result']['evidence'])->toBe('unknown')
            ->and($run['result']['notes'])->toContain('byte limit');
    });

    test('a .gitlab-ci.yml of 120000 jobs is over the cap and not parsed', function () {
        $yaml = '';
        for ($i = 0; $i < 120000; $i++) {
            $yaml .= "j{$i}:\n script: x\n";
        }
        $run = ChildInspect::resultOfFile('.gitlab-ci.yml', $yaml);
        ChildInspect::endedWithin($run, 30.0)
            ->and($run['result']['notes'])->toContain('byte limit');
    });

    test('many files that are each under the cap share one aggregate byte budget', function () {
        $run = ChildInspect::result(static function (string $repo): void {
            mkdir($repo . '/.github/workflows', 0777, true);
            $body = "on: push\njobs:\n  a:\n    runs-on: ubuntu-latest\n    steps:\n" . str_repeat("      - run: echo step\n", 40000);
            for ($i = 0; $i < 10; $i++) {
                file_put_contents($repo . "/.github/workflows/w{$i}.yml", $body);
            }
        });
        // nine workflows of 920 KB are within the 8 MiB an inspection reads (each is refused for its own cost), the tenth is not read
        ChildInspect::endedWithin($run, 60.0)
            ->and($run['result']['evidence'])->toBe('unknown')
            ->and($run['result']['notes'])->toContain('w9.yml: not read: the CI files of this repository exceed the 8388608-byte budget');
    });
});

describe('Jenkinsfile', function () {
    test('an unclosed sh( repeated 8000 times is read in bounded time', function () {
        $run = ChildInspect::resultOfFile('Jenkinsfile', "pipeline {\n" . str_repeat('sh(', 8000) . "\n}\n");
        ChildInspect::endedWithin($run, 30.0)
            ->and($run['result']['evidence'])->toBe('configured');
    });

    test('30000 repetitions are over the token budget and unknown', function () {
        $run = ChildInspect::resultOfFile('Jenkinsfile', "pipeline {\n" . str_repeat('sh(', 30000) . "\n}\n");
        ChildInspect::endedWithin($run, 30.0)
            ->and($run['result']['evidence'])->toBe('unknown')
            ->and($run['result']['notes'])->toContain('too large to read');
    });

    test('20000 bare sh words are read in bounded time', function () {
        $run = ChildInspect::resultOfFile('Jenkinsfile', "pipeline {\n" . str_repeat('sh ', 20000) . "\n}\n");
        ChildInspect::endedWithin($run, 30.0);
    });

    test('repeated unterminated interpolations are read in bounded time', function () {
        $run = ChildInspect::resultOfFile('Jenkinsfile', "pipeline {\n" . str_repeat('"${', 30000) . "\n}\n");
        ChildInspect::endedWithin($run, 30.0);
    });

    test('about 1 MB of tokens is unknown without exhausting memory', function () {
        $run = ChildInspect::resultOfFile('Jenkinsfile', "pipeline {\n" . str_repeat('a ', 500000) . "\n}\n");
        expect($run['exit'])->toBe(0)
            ->and($run['result']['evidence'])->toBe('unknown');
    });
});

describe('CI YAML', function () {
    test('a moderate file well under the budget is still read', function () {
        $yaml = "test:\n  script:\n    - vendor/bin/phpunit\n";
        for ($i = 0; $i < 2000; $i++) {
            $yaml .= "job{$i}:\n  script: echo {$i}\n";
        }
        $run = ChildInspect::resultOfFile('.gitlab-ci.yml', $yaml);
        expect($run['result']['evidence'])->toBe('structurally-wired');
    });

    test('a file just under 1 MiB with tens of thousands of jobs is unknown within memory', function () {
        $yaml = '';
        for ($i = 0; $i < 52000; $i++) {
            $yaml .= "j{$i}:\n script: x\n";
        }
        expect(strlen($yaml))->toBeLessThan(CiFiles::MAX_BYTES);
        $run = ChildInspect::resultOfFile('.gitlab-ci.yml', $yaml);
        ChildInspect::endedWithin($run, 30.0)
            ->and($run['result']['evidence'])->toBe('unknown');
    });

    test('nested aliases that describe an exponential tree are over the work budget', function () {
        $yaml = "l0: &l0 [x, x]\n";
        for ($i = 1; $i <= 60; $i++) {
            $yaml .= "l{$i}: &l{$i} [*l" . ($i - 1) . ', *l' . ($i - 1) . "]\n";
        }
        $yaml .= "t:\n  script: *l60\n";
        $run = ChildInspect::resultOfFile('.gitlab-ci.yml', $yaml);
        // symfony/yaml 7.4.24 and 8.1.12 refuse the tree while parsing; earlier releases parse it and the walker's work budget
        // stops it ("too large to read")
        ChildInspect::endedWithin($run, 30.0)
            ->and($run['result']['evidence'])->toBe('unknown')
            ->and($run['result']['notes'])->toContain('YAML aliases expand to too many nodes');
    });
});

describe('config files at and over the read cap', function () {
    beforeEach(function () {
        $this->repo = TempDir::create('trellis-safeguards-');
        $this->result = fn(string $id): array => F::result($this->repo, $id);
        ConfigText::resetBudget();
    });

    afterEach(function () {
        TempDir::remove($this->repo);
        ConfigText::resetBudget();
    });

    test('a file of exactly the cap of 1 MiB is read, one byte more is not, and a missing file is not too large', function () {
        file_put_contents($this->repo . '/a.yml', str_repeat('#', ConfigText::MAX_CONFIG_BYTES));
        ciLimitsSparse($this->repo, '.scrutinizer.yml', ConfigText::MAX_CONFIG_BYTES + 1);
        expect(ConfigText::MAX_CONFIG_BYTES)->toBe(1048576)
            ->and(ConfigText::tooLarge($this->repo, 'a.yml'))->toBeFalse()
            ->and(strlen((string) ConfigText::read($this->repo, 'a.yml')))->toBe(ConfigText::MAX_CONFIG_BYTES)
            ->and(ConfigText::read($this->repo, '.scrutinizer.yml'))->toBeNull()
            ->and(ConfigText::tooLarge($this->repo, '.scrutinizer.yml'))->toBeTrue()
            ->and(ConfigText::tooLarge($this->repo, 'missing.yml'))->toBeFalse();
    });

    test('a catalog config over the cap is unknown with a note naming it, and an absent one is nothing', function () {
        ciLimitsSparse($this->repo, '.scrutinizer.yml', ConfigText::MAX_CONFIG_BYTES + 1);
        $result = ($this->result)('code-quality-check');
        expect($result['evidence'])->toBe('unknown')
            ->and($result['notes'])->toBe('scrutinizer config .scrutinizer.yml is larger than 1048576 bytes; not read, so it is unverified')
            ->and($result['locations'])->toBe([['path' => '.scrutinizer.yml']]);
        unlink($this->repo . '/.scrutinizer.yml');
        expect(($this->result)('code-quality-check')['evidence'])->toBe('absent');
    });

    test('a sparse catalog config is unknown, a sparse composer.json has a parse error, and neither is read', function () {
        foreach (['.scrutinizer.yml', 'phpstan.neon', 'composer.json'] as $name) {
            ciLimitsSparse($this->repo, $name, ConfigText::MAX_CONFIG_BYTES + 1);
        }
        $results = F::results($this->repo);
        expect($results['code-quality-check']['evidence'])->toBe('unknown')
            ->and($results['code-quality-check']['notes'])->toContain('larger than 1048576 bytes; not read')
            ->and($results['test-script']['evidence'])->toBe('unknown')
            ->and($results['test-script']['notes'])->toContain('composer.json is larger than 1048576 bytes');
    });

    test('an oversize hook config, budget file, settings file and package.json are unknown, not absent', function () {
        $big = '{"x":"' . str_repeat('a', ConfigText::MAX_CONFIG_BYTES) . '"}';
        F::put($this->repo, '.claude/settings.json', $big);
        F::put($this->repo, 'lefthook.yml', "x: '" . str_repeat('a', ConfigText::MAX_CONFIG_BYTES) . "'\n");
        F::put($this->repo, 'captainhook.json', $big);
        F::put($this->repo, '.coverage-budget.json', $big);
        F::put($this->repo, 'package.json', $big);
        $inspected = F::results($this->repo);
        expect($inspected['agent-hooks']['evidence'])->toBe('unknown')
            ->and($inspected['agent-hooks']['notes'])->toContain('larger than')
            ->and($inspected['pre-commit-hook']['evidence'])->toBe('unknown');
    });

    test('files one byte over the cap are never read in 128M: unknown for a catalog config, parseError for composer.json', function () {
        $run = ChildInspect::results(static function (string $repo): void {
            foreach (['deptrac.yaml', 'composer.json'] as $name) {
                ciLimitsSparse($repo, $name, ConfigText::MAX_CONFIG_BYTES + 1);
            }
        });
        expect($run['exit'])->toBe(0)
            ->and($run['results']['architecture-check']['evidence'])->toBe('unknown')
            ->and($run['results']['architecture-check']['notes'])->toContain('larger than 1048576 bytes')
            ->and($run['results']['test-script']['evidence'])->toBe('unknown')
            ->and($run['results']['test-script']['notes'])->toContain('composer.json is larger than 1048576 bytes');
    });

    test('YAML configs of exactly the cap are priced and refused within 128M', function () {
        $body = '';
        for ($i = 0; strlen($body) < ConfigText::MAX_CONFIG_BYTES - 40; $i++) {
            $body .= "key{$i}: value{$i}\n";
        }
        $body .= str_repeat('#', ConfigText::MAX_CONFIG_BYTES - strlen($body));
        expect(strlen($body))->toBe(ConfigText::MAX_CONFIG_BYTES);
        $run = ChildInspect::results(static function (string $repo) use ($body): void {
            foreach (['deptrac.yaml', 'grumphp.yml', '.pre-commit-config.yaml', '.scrutinizer.yml'] as $name) {
                file_put_contents($repo . '/' . $name, $body);
            }
        });
        ChildInspect::endedWithin($run, 60.0)
            // a YAML file of 1 MiB is over the cost model's limits: refused before the parser starts, so unknown (not a fatal)
            ->and($run['results']['architecture-check']['evidence'])->toBe('unknown')
            ->and($run['results']['architecture-check']['notes'])->toContain('too complex to parse safely')
            ->and($run['results']['pre-commit-hook']['evidence'])->toBe('unknown');
    });

    test('a composer.json of exactly the cap, with one-line require or scripts keys or one per line, is read within 128M', function () {
        foreach (['require-oneline', 'scripts-oneline', 'require-lines'] as $layout) {
            $run = ChildInspect::results(static function (string $repo) use ($layout): void {
                $keys = [];
                $glue = $layout === 'require-lines' ? ",\n" : ', ';
                $section = $layout === 'scripts-oneline' ? 'scripts' : 'require';
                for ($i = 0, $size = 0; $size < ConfigText::MAX_CONFIG_BYTES - 100; $i++) {
                    $keys[] = $layout === 'scripts-oneline' ? "\"s{$i}\": \"echo {$i}\"" : "\"v/p{$i}\": \"^1\"";
                    $size += strlen($keys[$i]) + strlen($glue);
                }
                $head = $layout === 'require-lines' ? "{\n  \"{$section}\": {\n" : "{\n  \"{$section}\": {";
                $tail = $layout === 'require-lines' ? "\n  }\n}\n" : "}\n}\n";
                file_put_contents($repo . '/composer.json', $head . implode($glue, $keys) . $tail);
            });
            ChildInspect::endedWithin($run, 60.0, $layout)
                ->and($run['results'])->toHaveKey('test-script');
        }
    });
});
