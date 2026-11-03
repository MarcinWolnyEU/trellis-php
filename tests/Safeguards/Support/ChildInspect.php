<?php

declare(strict_types=1);

namespace Trellis\Tests\Safeguards\Support;

use Closure;
use InvalidArgumentException;
use Pest\Expectation;
use Trellis\Safeguards\JsonCost;
use Trellis\Tests\Support\TempDir;

/**
 * Runs a whole safeguards inspection of a prepared repository in a child PHP with `memory_limit=128M`, so that a test can bound the
 * processor time and the memory of the real entry point, and shapes the repositories whose cost is worst: a CI file or the composer
 * scripts of a provider filled with one command shape. The GitHub workflows are ones GitHub accepts (`on:` and `runs-on:`), since a
 * refused workflow gates nothing. No upstream peer.
 */
final class ChildInspect
{
    /** The providers a budget-filling matrix crosses with every command shape. */
    public const PROVIDERS = ['github', 'gitlab', 'circleci', 'travis', 'semaphore', 'jenkins', 'composer', 'composer-array'];

    /** What the child of {@see self::run()} does with the repository in `$argv[1]`: the report and its cost as one JSON object. */
    private const INSPECT = <<<'PHP'
        $r = Trellis\Safeguards\Inspect::inspectSafeguards($argv[1]);
        $u = getrusage() ?: [];
        $cpu = ($u['ru_utime.tv_sec'] ?? 0) + ($u['ru_stime.tv_sec'] ?? 0) + (($u['ru_utime.tv_usec'] ?? 0) + ($u['ru_stime.tv_usec'] ?? 0)) / 1e6;
        echo json_encode(['results' => $r['results'], 'findings' => count($r['findings']), 'reportBytes' => strlen((string) json_encode($r)), 'peak' => memory_get_peak_usage(true), 'cpu' => $cpu]);
        PHP;

    /** What the child of {@see self::parse()} does with the YAML file in `$argv[1]`. */
    private const PARSE = <<<'PHP'
        $t = microtime(true);
        $r = Trellis\Safeguards\ConfigText::parseYaml((string) file_get_contents($argv[1]));
        echo json_encode(['status' => $r['ok'] ? 'parsed' : (str_starts_with($r['error'], 'too ') ? 'refused' : 'invalid'), 'seconds' => microtime(true) - $t, 'peak' => memory_get_peak_usage(true)]);
        PHP;

    /** The CI file of each provider: its path, the text before the commands, the text before each quoted command, the text after them. */
    private const CI_FILES = [
        'github' => ['.github/workflows/ci.yml', "on: push\njobs:\n  a:\n    runs-on: ubuntu-latest\n    steps:\n", '      - run: ', "\n"],
        'gitlab' => ['.gitlab-ci.yml', "job:\n  script:\n", '    - ', "\n"],
        'circleci' => ['.circleci/config.yml', "version: 2.1\njobs:\n  build:\n    steps:\n", '      - run: ', "\nworkflows:\n  w:\n    jobs: [build]\n"],
        'travis' => ['.travis.yml', "language: php\nscript:\n", '  - ', "\n"],
        'semaphore' => ['.semaphore/semaphore.yml', "version: v1.0\nagent:\n  machine:\n    type: e1-standard-2\nblocks:\n  - name: b\n    task:\n      jobs:\n        - name: j\n          commands:\n", '            - ', "\n"],
        'jenkins' => ['Jenkinsfile', "pipeline {\n  agent any\n  stages {\n    stage('a') {\n      steps {\n", '        sh ', "\n      }\n    }\n  }\n}\n"],
    ];

    /**
     * Inspect a repository filled by `$prepare`. `seconds` is the processor time of the child (user and system, by its own `getrusage()`),
     * which is what a bound on the cost of an input is about; `wall` is the time on the clock, which also counts the load of the machine
     * (at 100 % CPU the same work takes several times as long on the clock). A child that dies reports no processor time: `seconds` is
     * then the time on the clock.
     *
     * @param Closure(string): void $prepare
     * @return array{results: array<string, array<string, mixed>>, findings: int, reportBytes: int, seconds: float, wall: float, exit: int, raw: string, peak: int}
     */
    public static function run(Closure $prepare): array
    {
        $repo = TempDir::create('trellis-child-inspect-');
        try {
            $prepare($repo);
            $child = self::child(self::INSPECT, $repo);
            $report = json_decode($child['raw'], true);
            if (!is_array($report)) {
                $report = ['results' => [], 'findings' => 0, 'reportBytes' => 0, 'peak' => 0, 'cpu' => $child['wall']];
            }

            return ['results' => array_column($report['results'], null, 'id'), 'findings' => (int) $report['findings'], 'reportBytes' => (int) $report['reportBytes'],
                'seconds' => (float) $report['cpu'], 'wall' => $child['wall'], 'exit' => $child['exit'], 'raw' => $child['raw'], 'peak' => (int) $report['peak']];
        } finally {
            TempDir::remove($repo);
        }
    }

    /**
     * The result `$id` of the inspection of a repository filled by `$prepare`, with the cost {@see self::run()} measures. A child that
     * died has no result: what it printed is then under `result.raw`.
     *
     * @param Closure(string): void $prepare
     * @return array{result: array<string, mixed>, seconds: float, wall: float, exit: int}
     */
    public static function result(Closure $prepare, string $id = 'ci-pipeline'): array
    {
        $run = self::run($prepare);

        return ['result' => $run['results'][$id] ?? ['raw' => self::reported($run) ? '' : $run['raw']], 'seconds' => $run['seconds'], 'wall' => $run['wall'], 'exit' => $run['exit']];
    }

    /**
     * {@see self::result()} of a repository whose one file is `$file`.
     *
     * @return array{result: array<string, mixed>, seconds: float, wall: float, exit: int}
     */
    public static function resultOfFile(string $file, string $content): array
    {
        return self::result(static function (string $repo) use ($file, $content): void {
            TempDir::write($repo, [$file => $content]);
        });
    }

    /**
     * Every result by id of the inspection of a repository filled by `$prepare`, with the cost {@see self::run()} measures. A child
     * that died has no results: what it printed is then under `results.raw`.
     *
     * @param Closure(string): void $prepare
     * @return array{results: array<string, array<string, mixed>>, seconds: float, wall: float, exit: int}
     */
    public static function results(Closure $prepare): array
    {
        $run = self::run($prepare);

        return ['results' => self::reported($run) ? $run['results'] : ['raw' => $run['raw']], 'seconds' => $run['seconds'], 'wall' => $run['wall'], 'exit' => $run['exit']];
    }

    /**
     * Whether the child of a run printed its report and nothing else (no warning, no fatal error).
     *
     * @param array{raw: string, ...} $run what {@see self::run()} returned
     */
    public static function reported(array $run): bool
    {
        return is_array(json_decode($run['raw'], true));
    }

    /**
     * Expect that the child of a run ended with exit 0 within `$seconds` of processor time, and within five times that on the clock (a
     * bound that only catches a child that waits). `$message` is shown when the exit code is another.
     *
     * @param array{exit: int, seconds: float, wall: float, ...} $run what {@see self::run()}, {@see self::result()} or {@see self::results()} returned
     * @return Expectation<float> the expectation on the clock, for the test to go on from with `->and(…)`
     */
    public static function endedWithin(array $run, float $seconds, string $message = ''): Expectation
    {
        return expect($run['exit'])->toBe(0, $message)
            ->and($run['seconds'])->toBeLessThan($seconds)
            ->and($run['wall'])->toBeLessThan(5 * $seconds);
    }

    /**
     * Parse a YAML text with {@see \Trellis\Safeguards\ConfigText::parseYaml()} in a child PHP with `memory_limit=128M`.
     *
     * @return array{status: string, seconds: float, peak: int, raw: string}
     */
    public static function parse(string $text): array
    {
        $file = tempnam(sys_get_temp_dir(), 'trellis-yaml-');
        try {
            file_put_contents($file, $text);
            $raw = self::child(self::PARSE, $file)['raw'];
            $decoded = json_decode($raw, true);

            return is_array($decoded)
                ? ['status' => (string) $decoded['status'], 'seconds' => (float) $decoded['seconds'], 'peak' => (int) $decoded['peak'], 'raw' => $raw]
                : ['status' => 'FATAL', 'seconds' => 0.0, 'peak' => 0, 'raw' => $raw];
        } finally {
            @unlink($file);
        }
    }

    /**
     * The CI file (or the composer.json) of `$provider` that runs `$commands`: its path and its text.
     *
     * @param list<string> $commands single-line, with no single quote
     * @return array{0: string, 1: string}
     */
    public static function file(string $provider, array $commands): array
    {
        if (isset(self::CI_FILES[$provider])) {
            [$path, $head, $item, $tail] = self::CI_FILES[$provider];

            return [$path, $head . implode("\n", array_map(static fn(string $c): string => "{$item}'{$c}'", $commands)) . $tail];
        }
        $scripts = match ($provider) {
            'composer' => implode(",\n", array_map(static fn(string $c, int $i): string => "    \"s{$i}\": " . json_encode($c), $commands, array_keys($commands))),
            'composer-array' => "    \"all\": [\n" . implode(",\n", array_map(static fn(string $c): string => '      ' . json_encode($c), $commands)) . "\n    ]",
            default => throw new InvalidArgumentException($provider),
        };

        return ['composer.json', "{\n  \"scripts\": {\n{$scripts}\n  }\n}\n"];
    }

    /**
     * Write `$commands` into the CI file (or composer scripts) of `$provider` under `$repo`.
     *
     * @param list<string> $commands single-line, with no single quote
     */
    public static function write(string $repo, string $provider, array $commands): void
    {
        [$path, $text] = self::file($provider, $commands);
        TempDir::write($repo, [$path => $text]);
    }

    /**
     * A GitHub workflow with each command as a quoted run step: the text {@see self::write()} writes for `github`.
     *
     * @param list<string> $commands single-line, with no single quote
     */
    public static function workflow(array $commands): string
    {
        return self::file('github', $commands)[1];
    }

    /**
     * The expensive command shapes: how many commands of each shape fill the 8,000-command budget, and the command text for the `$i`-th.
     *
     * @return array<string, Closure(int): string>
     */
    public static function shapes(): array
    {
        return [
            'four surfaces per command' => static fn(int $i): string => "composer audit;composer validate;rector;deptrac {$i}",
            'non-gating checks' => static fn(int $i): string => "vendor/bin/phpunit --filter T{$i} || true",
            'four checks per command' => static fn(int $i): string => "phpunit {$i};phpcs;phpstan;composer audit",
            'two missing paths' => static fn(int $i): string => "bash scripts/missing-{$i}.sh vendor/missing-{$i}/x.php",
        ];
    }

    /**
     * The repository of the whole-inspection test: every kind of file at its own limit at once. GitHub workflows of about 450 KB (one with
     * 4,000 local `uses:`, one with 1,000 commands of four surfaces), a GitLab file with a 10 KB block aliased 60 times and 2,000 non-gating
     * checks, a CircleCI file, a Travis file with 3,000 piped commands, a Jenkinsfile of 5,000 steps, `composer.json` at the JSON cap,
     * `captainhook.json`, `.claude/settings.json`, `infection.json`, `phpbench.json` and `composer-require-checker.json` at the JSON
     * cap, and the YAML configs and hook configs of the catalog at their limits.
     */
    public static function combined(string $repo): void
    {
        TempDir::write($repo, self::combinedCi() + self::combinedJson() + [
            'deptrac.yaml' => YamlShapes::atLimit('flow'),
            '.pre-commit-config.yaml' => "repos:\n" . str_repeat("  - repo: local\n    hooks:\n      - id: a\n", 6000),
            'lefthook.yml' => "pre-commit:\n  commands:\n" . self::numbered("    c%1\$d:\n      run: vendor/bin/phpcs %1\$d\n", 6000),
        ]);
    }

    /** @return array<string, string> the CI files of {@see self::combined()}, the YAML ones filled to about 450 KB with a comment */
    private static function combinedCi(): array
    {
        $fill = static fn(string $body): string => $body . '# ' . str_repeat('x', max(0, 450_000 - strlen($body) - 3)) . "\n";
        $shapes = self::shapes();
        [$workflow, $surfaces] = self::file('github', array_map($shapes['four surfaces per command'], range(1, 1000)));
        [$config, $paths] = self::file('circleci', array_map($shapes['two missing paths'], range(1, 1000)));
        [$jenkinsfile, $steps] = self::file('jenkins', array_map(static fn(int $i): string => "vendor/bin/phpunit --filter T{$i}", range(1, 5000)));
        $job = self::CI_FILES['github'][1];

        return [
            $workflow => $fill($surfaces),
            '.github/workflows/w2.yml' => $fill($job . self::numbered("      - uses: ./x/%d\n", 4000)),
            '.github/workflows/w3.yml' => $fill($job . "      - run: vendor/bin/phpunit w3\n"),
            '.gitlab-ci.yml' => $fill(".x:\n  script: &a |\n    " . str_repeat('a', 10_000) . "\n" . self::numbered("j%d:\n  script: *a\n", 60)
                . "job:\n  script:\n" . self::numbered("    - 'vendor/bin/phpunit --filter T%d || true'\n", 2000)),
            $config => $fill($paths),
            '.travis.yml' => $fill("language: php\nscript:\n" . self::numbered("  - vendor/bin/phpunit --filter T%d | tee log\n", 3000)),
            $jenkinsfile => $steps,
        ];
    }

    /** @return array<string, string> the JSON files of {@see self::combined()}, each at the JSON cap */
    private static function combinedJson(): array
    {
        $shapes = self::shapes();
        $scripts = [];
        foreach (array_map($shapes['two missing paths'], range(1, 1500)) as $i => $command) {
            $scripts["s{$i}"] = $command;
        }
        $json = ['name' => 'a/b', 'description' => '', 'scripts' => $scripts + ['all' => array_map($shapes['four checks per command'], range(1, 1500))]];
        $json['description'] = str_repeat('d', JsonCost::MAX_BYTES - 12_000 - strlen((string) json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)));
        $phpcs = array_map(static fn(int $i): string => "vendor/bin/phpcs {$i}", range(1, 5000));
        $filler = '{"mutators":{"@default":true},"filler":[' . implode(',', array_fill(0, 27_000, '{"k":1}')) . ']}';

        return [
            'composer.json' => (string) json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            'captainhook.json' => (string) json_encode(['pre-commit' => ['enabled' => true, 'actions' => array_map(static fn(string $c): array => ['action' => $c], $phpcs)]]),
            '.claude/settings.json' => (string) json_encode(['hooks' => ['PreToolUse' => [['hooks' => array_map(static fn(string $c): array => ['command' => $c], $phpcs)]]]]),
            'infection.json' => $filler,
            'phpbench.json' => $filler,
            'composer-require-checker.json' => $filler,
        ];
    }

    /** The text of `$format` (a `sprintf()` format of one number) for each of 1 to `$count`. */
    private static function numbered(string $format, int $count): string
    {
        return implode('', array_map(static fn(int $i): string => sprintf($format, $i), range(1, $count)));
    }

    /**
     * Run PHP statements, after the autoloader, in a child PHP with `memory_limit=128M` and `$argument` as its `$argv[1]`.
     *
     * @return array{raw: string, exit: int, wall: float} what the child printed on both streams, its exit code and the seconds on the clock
     */
    private static function child(string $statements, string $argument): array
    {
        $script = tempnam(sys_get_temp_dir(), 'trellis-child-');
        try {
            file_put_contents($script, "<?php\nrequire " . var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true) . ";\n{$statements}\n");
            $start = microtime(true);
            $output = [];
            exec(escapeshellarg(PHP_BINARY) . ' -d memory_limit=128M ' . escapeshellarg($script) . ' ' . escapeshellarg($argument) . ' 2>&1', $output, $exit);
            $wall = microtime(true) - $start;

            return ['raw' => implode("\n", $output), 'exit' => $exit, 'wall' => $wall];
        } finally {
            @unlink($script);
        }
    }
}
