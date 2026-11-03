<?php

declare(strict_types=1);

use Symfony\Component\Yaml\Tag\TaggedValue;
use Trellis\Safeguards\CiBudget;
use Trellis\Safeguards\CiConfigs;
use Trellis\Safeguards\CiLimitError;
use Trellis\Safeguards\CircleciWalker;
use Trellis\Safeguards\CiRefusal;
use Trellis\Safeguards\GithubWalker;
use Trellis\Safeguards\GitlabWalker;
use Trellis\Safeguards\SemaphoreWalker;
use Trellis\Safeguards\TravisWalker;
use Trellis\Tests\Safeguards\Support\CiDocuments;
use Trellis\Tests\Support\TempDir;

// No upstream test: the CI walkers and the refusals are total over the types a YAML document may hold. Every node of the documents of
// `Support\CiDocuments` is replaced, in turn, by a scalar, null, a list, a map and a tagged value; a walker must return its shape, and
// nothing may raise a warning, notice, deprecation or exception. Seeded, so a failure repeats.

/**
 * The label of the provider of a document of {@see CiDocuments} and its walker, by the first word of the document's name.
 *
 * @return array{0: string, 1: Closure(array<array-key, mixed>, CiBudget): array<string, mixed>}
 */
function fuzzProvider(string $name): array
{
    return match (explode('-', $name)[0]) {
        'github' => [CiConfigs::GITHUB, GithubWalker::walk(...)],
        'gitlab' => ['GitLab CI', GitlabWalker::walk(...)],
        'circleci' => ['CircleCI', CircleciWalker::walk(...)],
        'travis' => ['Travis CI', TravisWalker::walk(...)],
        default => ['Semaphore', SemaphoreWalker::walk(...)],
    };
}

/**
 * The walk of a document of {@see CiDocuments} by the walker of its provider.
 *
 * @param array<array-key, mixed> $document
 * @return array<string, mixed>
 */
function fuzzWalk(string $name, array $document): array
{
    return fuzzProvider($name)[1]($document, new CiBudget());
}

/** @return list<mixed> a value of each kind a YAML node may hold: scalars, null, lists, maps and tagged values */
function fuzzReplacements(): array
{
    return ['text', 42, 1.5, true, false, null, [], ['a', 'b'], [['x']], ['k' => 'v'], ['k' => ['n' => 1]], new TaggedValue('x', 'a'), new TaggedValue('x', ['a'])];
}

/** Run `$run` with every PHP diagnostic turned into an exception, also one that `@` silences. */
function withStrictDiagnostics(Closure $run): mixed
{
    set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
        throw new ErrorException($message, 0, $severity, $file, $line);
    });
    try {
        return $run();
    } finally {
        restore_error_handler();
    }
}

describe('values of every type in every position of a CI file', function () {
    test('every walker returns its shape, and no refusal raises a diagnostic, for every node replaced by a value of any type', function () {
        // the replacements of the sample below, and the values a key is compared with: zero and other numbers, the empty text, an
        // expression, a null in a list or a map, and a `!reference`
        $types = [...fuzzReplacements(), 0, 7, -1, '', '${{ x }}', [null], ['k' => null], new TaggedValue('reference', ['.base', 'script'])];
        $runs = 0;
        withStrictDiagnostics(static function () use ($types, &$runs): void {
            // the rich documents reach the branches of a walker; the complete ones hold every key a walker and a refusal read
            foreach ([CiDocuments::rich(), CiDocuments::complete()] as $documents) {
                foreach ($documents as $name => $document) {
                    foreach (CiDocuments::paths($document) as $path) {
                        foreach ($types as $type) {
                            $mutated = CiDocuments::replace($document, $path, $type);
                            try {
                                CiRefusal::of(fuzzProvider($name)[0], $mutated, '', new CiBudget());
                            } catch (CiLimitError) {
                                // (a limit is a reading too)
                            }
                            expect(array_keys(fuzzWalk($name, $mutated)))->toBe(['commands', 'nonGating', 'uses', 'nonGatingUses', 'externals', 'follow']);
                            $runs++;
                        }
                    }
                }
            }
        });
        expect($runs)->toBeGreaterThan(16_000);
    });

    test('a random sample of two simultaneous replacements is total too', function () {
        mt_srand(20260107);
        $replacements = fuzzReplacements();
        withStrictDiagnostics(static function () use ($replacements): void {
            foreach (CiDocuments::rich() as $name => $document) {
                $paths = CiDocuments::paths($document);
                for ($i = 0; $i < 400; $i++) {
                    $mutated = CiDocuments::replace($document, $paths[mt_rand(0, count($paths) - 1)], $replacements[mt_rand(0, count($replacements) - 1)]);
                    $second = CiDocuments::paths($mutated);
                    $mutated = CiDocuments::replace($mutated, $second[mt_rand(0, count($second) - 1)], $replacements[mt_rand(0, count($replacements) - 1)]);
                    expect(fuzzWalk($name, $mutated))->toHaveKey('commands');
                }
            }
        });
    });

    test('reads an on: list of tagged values or of lists without a diagnostic: the run is non-gating', function () {
        foreach (["on: [!x a, !x b]\njobs:\n  a:\n    steps:\n      - run: vendor/bin/phpunit\n", "on: [[a],[b]]\njobs:\n  a:\n    steps:\n      - run: vendor/bin/phpunit\n"] as $yaml) {
            $entry = withStrictDiagnostics(static fn(): array => CiConfigs::parseYamlFile('.github/workflows/ci.yml', CiConfigs::GITHUB, $yaml)['entry']);
            // (GitHub refuses an `on:` list of tags or of lists, and the run is non-gating with the refusal; what is pinned is that it reads)
            expect($entry)->not->toHaveKey('issue')
                ->and(array_column($entry['nonGating'] ?? [], 'text'))->toBe(['vendor/bin/phpunit']);
        }
    });

    test('a GitLab stage: that is a list gives a refusal, not a warning', function () {
        $entry = withStrictDiagnostics(static fn(): array => CiConfigs::parseYamlFile('.gitlab-ci.yml', 'GitLab CI', "phpstan:\n  stage: [test]\n  script: [vendor/bin/phpstan analyse]\n")['entry']);
        expect($entry['commands'])->toBe([])
            ->and($entry['nonGating'][0]['why'] ?? '')->toStartWith(CiRefusal::PREFIX);
    });

    test('Jenkins: a declarative pipeline of any shape is read without a diagnostic', function () {
        $sections = ['agent any', 'agent { docker { image \'php\' } }', 'zz { }', 'options { timeout(time: 1, unit: \'HOURS\') }', 'when { branch \'main\' }', 'post { always { echo 1 } }',
            'stages { }', 'stages { stage(\'x\') { } }', 'stages { stage { steps { sh \'x\' } } }', 'environment { A = \'1\' }', '}', '{', 'stage(\'a\') { steps { sh \'b\' } }'];
        withStrictDiagnostics(static function () use ($sections): void {
            foreach ($sections as $a) {
                foreach ($sections as $b) {
                    $text = "pipeline {\n  {$a}\n  {$b}\n  stages {\n    stage('t') {\n      steps {\n        sh 'vendor/bin/phpstan analyse'\n      }\n    }\n  }\n}\n";
                    $reason = CiRefusal::jenkins($text, null);
                    expect($reason === null || str_starts_with($reason, CiRefusal::PREFIX))->toBeTrue();
                }
            }
        });
    });

    test('audit --json prints valid JSON and nothing else for repositories with values of the wrong type', function () {
        $repos = [
            ['.gitlab-ci.yml' => "phpstan:\n  stage: [test]\n  script: [vendor/bin/phpstan analyse]\n"],
            ['.github/workflows/ci.yml' => "on: push\njobs:\n  t:\n    runs-on: {zz: 1}\n    steps: {run: x}\n", '.travis.yml' => "if: [1]\nscript: {a: 1}\nos: [[linux]]\n"],
            ['.circleci/config.yml' => "version: [2.1]\njobs: [x]\n", '.semaphore/semaphore.yml' => "version: v1.0\nblocks: {a: 1}\n", 'Jenkinsfile' => "pipeline {\n  stages {\n  }\n}\n"],
        ];
        foreach ($repos as $files) {
            $repo = TempDir::create('trellis-safeguards-');
            try {
                TempDir::write($repo, $files);
                $process = proc_open(
                    [PHP_BINARY, '-d', 'display_errors=stdout', '-d', 'error_reporting=-1', dirname(__DIR__, 2) . '/bin/trellis', 'audit', $repo, '--json'],
                    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                    $pipes,
                );
                expect($process)->not->toBeFalse();
                $stdout = (string) stream_get_contents($pipes[1]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($process);
                expect(json_decode($stdout, true, 512))->toBeArray()
                    ->and(trim($stdout))->toStartWith('{')->toEndWith('}');
            } finally {
                TempDir::remove($repo);
            }
        }
    });
});
