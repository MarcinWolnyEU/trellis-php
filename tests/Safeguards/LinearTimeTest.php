<?php

declare(strict_types=1);

use Symfony\Component\Yaml\Yaml;
use Trellis\Safeguards\AgentHooks;
use Trellis\Safeguards\CiBudget;
use Trellis\Safeguards\CiCommands;
use Trellis\Safeguards\CiLimitError;
use Trellis\Safeguards\CiLines;
use Trellis\Safeguards\ConfigText;
use Trellis\Safeguards\Context;
use Trellis\Safeguards\CreditGrammar;
use Trellis\Safeguards\ErrexitContexts;
use Trellis\Safeguards\ExitStatus;
use Trellis\Safeguards\GitlabWalker;
use Trellis\Safeguards\GroovyTokens;
use Trellis\Safeguards\JenkinsBlocks;
use Trellis\Safeguards\ShellMarks;
use Trellis\Safeguards\ShellModes;
use Trellis\Safeguards\StatusEvents;
use Trellis\Safeguards\YamlCost;
use Trellis\Tests\Safeguards\Support\ChildInspect;
use Trellis\Tests\Safeguards\Support\Entries;
use Trellis\Tests\Safeguards\Support\SafeguardFixtures as F;
use Trellis\Tests\Safeguards\Support\Steps;
use Trellis\Tests\Support\TempDir;

// No upstream test: work that must stay linear in its input: the scan of composer.json, the lookup of agent hook lines, the anchors
// of a merge, joining an open quote, the Jenkins reader, the needs of a GitLab DAG and the analysis of a shell script. A pass that
// counts its own work is held to the count; the others to their time, in a child PHP at 128M where the whole inspection runs.

/**
 * The inspection, in a child PHP at 128M, of a workflow whose one step runs `$script`.
 *
 * @return array<string, mixed> what {@see ChildInspect::run()} returns
 */
function linearTimeStep(string $script): array
{
    return ChildInspect::run(static fn(string $repo) => TempDir::write($repo, ['.github/workflows/ci.yml' => Steps::workflowWithKeys(rtrim($script, "\n"))]));
}

describe('the scan of composer.json is linear', function () {
    beforeEach(function () {
        $this->repo = TempDir::create('trellis-safeguards-');
    });

    afterEach(function () {
        TempDir::remove($this->repo);
    });

    test('a 20,000-line script array is located in linear time, with the same entries', function () {
        $lines = array_map(static fn(int $i): string => '      "echo step ' . $i . '"', range(0, 19999));
        $raw = "{\n  \"scripts\": {\n    \"all\": [\n" . implode(",\n", $lines) . "\n    ],\n    \"after\": \"echo done\"\n  }\n}\n";
        $started = microtime(true);
        $scripts = Context::locateScripts($raw);
        expect(microtime(true) - $started)->toBeLessThan(30.0)
            ->and(array_column($scripts, 'name'))->toBe(['all', 'after'])
            ->and(count($scripts[0]['commands']))->toBe(20000)
            ->and($scripts[0]['line'])->toBe(3)
            ->and($scripts[1]["line"])->toBe(20005);
    });

    test('a script array of 5,000 and of 20,000 lines is inspected at 128M in linear time', function () {
        foreach ([5000, 20000] as $count) {
            $run = ChildInspect::result(static function (string $repo) use ($count): void {
                $lines = array_map(static fn(int $i): string => '      "echo step ' . $i . '"', range(0, $count - 1));
                file_put_contents($repo . '/composer.json', "{\n  \"scripts\": {\n    \"all\": [\n" . implode(",\n", $lines) . "\n    ]\n  }\n}\n");
            }, 'test-script');
            ChildInspect::endedWithin($run, 30.0, (string) $count);
        }
    });

    test('many required packages in one line are located once per section', function () {
        $keys = array_map(static fn(int $i): string => "\"v/p{$i}\": \"^1\"", range(0, 9999));
        F::put($this->repo, 'composer.json', "{\n  \"require\": {" . implode(', ', $keys) . "}\n}\n");
        $started = microtime(true);
        $ctx = Context::loadSafeguardContext($this->repo);
        expect(microtime(true) - $started)->toBeLessThan(30.0)
            ->and(count($ctx->manifest["requires"] ?? []))->toBe(10000);
    });
});

describe('the lookup of agent hook lines', function () {
    beforeEach(fn() => ConfigText::resetBudget());

    test('the lookup of hook lines is bounded in bytes scanned, not in hooks', function () {
        $pad = str_repeat('x', 480);
        $commands = array_map(static fn(int $i): array => ['event' => 'Stop', 'command' => "echo {$i} {$pad}"], range(1, 3000));
        $raw = "{\n" . implode("\n", array_map(static fn(array $c): string => '"' . $c['command'] . '"', $commands)) . "\n}";
        $method = new ReflectionMethod(AgentHooks::class, 'withLines');
        $started = microtime(true);
        $located = $method->invoke(null, $commands, $raw);
        // the first command is found at its line; once 64 MiB of the file has been scanned, the rest are at line 1
        expect(microtime(true) - $started)->toBeLessThan(30.0)
            ->and($located[0]['line'])->toBe(2)
            ->and($located[2999]['line'])->toBe(1)
            ->and(array_column($located, 'command'))->toBe(array_column($commands, 'command'));
    });

    test('46,000 agent hooks are located in linear time', function () {
        $hooks = array_map(static fn(int $i): array => ['command' => "echo hook {$i}"], range(1, 46000));
        $run = ChildInspect::run(static function (string $repo) use ($hooks): void {
            mkdir($repo . '/.claude');
            file_put_contents($repo . '/.claude/settings.json', json_encode(['hooks' => ['PreToolUse' => [['hooks' => $hooks]]]], JSON_PRETTY_PRINT));
        });
        expect($run['exit'])->toBe(0, $run['raw'])
            ->and($run['seconds'])->toBeLessThan(30.0);
    });
});

describe('the anchors of a merge are read in linear time', function () {
    beforeEach(fn() => CreditGrammar::lift(true));
    afterEach(fn() => CreditGrammar::lift(false));

    test('a line of anchors in a file with a merge key costs the same per anchor at 16,000 and at 64,000', function () {
        $time = static function (int $n): float {
            $yaml = "a: x\nm: '<<'\nb: x" . str_repeat(' &a', $n) . "\nt:\n  script:\n    - vendor/bin/phpstan analyse\n";
            $best = INF;
            for ($k = 0; $k < 3; $k++) {
                $start = hrtime(true);
                YamlCost::profile($yaml);
                $best = min($best, (hrtime(true) - $start) / 1e9);
            }

            return $best;
        };
        $small = $time(16_000);
        $large = $time(64_000);
        // a quadratic walk takes minutes for the small one; linear is milliseconds, and 4x the size is about 4x the time
        expect($small)->toBeLessThan(5.0)
            ->and($large)->toBeLessThan(max(0.5, $small * 12));
    });

    test('one long word of ampersands, and a long run of blanks, are linear too', function () {
        foreach (["a: x\nm: '<<'\nb: x" . str_repeat('&', 60_000) . "\n", "a: x\nm: '<<'\nb:" . str_repeat(' &', 30_000) . "\n", "m: '<<'\nb: [" . str_repeat('&a ', 20_000) . "]\n"] as $yaml) {
            $start = hrtime(true);
            YamlCost::profile($yaml);
            expect((hrtime(true) - $start) / 1e9)->toBeLessThan(2.0);
        }
    });
});

describe('joining the lines of an open quote is linear', function () {
    beforeEach(function () {
        CreditGrammar::lift(true);
        ConfigText::resetBudget();
    });

    afterEach(fn() => CreditGrammar::lift(false));

    test('a quote left open for 100 lines of 4,500 bytes is scanned once, not once per line', function () {
        $value = "echo'" . str_repeat('a', 4495) . "\n" . implode("\n", array_fill(0, 100, '#' . str_repeat('b', 4499)));
        CiLines::scanned(true);
        $commands = CiCommands::logical($value);
        $scanned = CiLines::scanned(true);
        expect(count($commands))->toBe(1)
            ->and(strlen(ShellMarks::plain($commands[0]['text'])))->toBe(4500)
            ->and($scanned)->toBeLessThanOrEqual(2 * strlen($value))
            ->and($scanned)->toBeGreaterThanOrEqual(strlen($value));
    });

    test('a thousand lines that each open a quote cost a hundred lines each, charged to the budget', function () {
        $value = implode("\n", array_fill(0, 1000, "echo 'x"));
        $budget = new CiBudget();
        CiLines::scanned(true);
        CiCommands::logical($value, $budget);
        // each of the 1,000 lines tries 100 joins (the last ones fewer), each join one line
        expect($budget->spent()['bytes'])->toBeLessThanOrEqual(strlen($value) * 102)
            ->and(CiLines::scanned(true))->toBeLessThanOrEqual(strlen($value) * 102 + 8 * 1000);
    });

    test('the quote scan reads a chunk like the whole text', function () {
        $read = new ReflectionMethod(CiLines::class, 'advance');
        $start = CiLines::START;
        $whole = $read->invoke(null, "echo \"a \\\" b' # c\nd\" 'e", $start);
        $parts = $start;
        foreach (["echo \"a ", "\\", "\" b' # c", "\nd\" 'e"] as $chunk) {
            $parts = $read->invoke(null, $chunk, $parts);
        }
        expect($parts['quote'])->toBe($whole['quote'])->and($whole['quote'])->toBe("'");
    });
});

describe('the Jenkins reader is linear', function () {
    beforeEach(function () {
        CreditGrammar::lift(true);
        ConfigText::resetBudget();
    });

    afterEach(fn() => CreditGrammar::lift(false));

    test('4,000 nested try/catch blocks look at every token twice at most', function () {
        $text = "pipeline {\n  agent any\n  stages { stage('a') { steps { script {\n" . str_repeat("try { sh 'x' } catch (e) {\n", 4000) . str_repeat("}\n", 4000) . "  } } } }\n}\n";
        $tokens = GroovyTokens::tokenize($text);
        JenkinsBlocks::checks(true);
        $status = JenkinsBlocks::status($tokens);
        $checks = JenkinsBlocks::checks(true);
        expect($checks)->toBeLessThanOrEqual(2 * count($tokens))
            ->and($checks)->toBeGreaterThanOrEqual(count($tokens))
            ->and(count($status))->toBeGreaterThan(4000);
    });

    test('${ that never closes costs at most 16 times the size of the file, then the file is not read', function () {
        $ok = GroovyTokens::tokenize('sh "' . str_repeat('${', 100) . '"');
        expect(count($ok))->toBeGreaterThan(1);
        expect(fn() => GroovyTokens::tokenize('sh "' . str_repeat('${', 70_000) . '"'))->toThrow(CiLimitError::class);
        expect(GroovyTokens::tokenize('sh "${a} ${b{c}} ${ d"')[1]['text'])->toBe('${a} ${b{c}} ${ d');
    });
});

describe('the needs of a GitLab DAG are walked once per edge', function () {
    beforeEach(function () {
        CreditGrammar::lift(true);
        ConfigText::resetBudget();
    });

    afterEach(fn() => CreditGrammar::lift(false));

    test('needs: a DAG of 4 stages of 30 jobs, each needing all 30 before it, is walked once per edge', function () {
        // (GitLab refuses a stage that `stages:` does not list)
        $yaml = "stages: [s0, s1, s2, s3]\n";
        for ($stage = 0; $stage < 4; $stage++) {
            for ($i = 0; $i < 30; $i++) {
                $needs = $stage === 0 ? '' : '  needs: [' . implode(', ', array_map(static fn(int $n): string => 's' . ($stage - 1) . "_{$n}", range(0, 29))) . "]\n";
                $yaml .= "s{$stage}_{$i}:\n  stage: s{$stage}\n{$needs}  script: echo {$stage}-{$i}\n";
            }
        }
        expect(strlen($yaml))->toBeGreaterThan(20_000)->toBeLessThan(40_000);
        $budget = new CiBudget();
        $walked = GitlabWalker::walk(Yaml::parse($yaml, Yaml::PARSE_CUSTOM_TAGS), $budget);
        expect(count($walked['commands']))->toBe(120)
            ->and($budget->spent()['nodes'])->toBeLessThan(6_000)->toBeGreaterThan(2_700);
        $manual = str_replace("s0_0:\n  stage: s0\n", "s0_0:\n  stage: s0\n  when: manual\n", $yaml);
        $budget = new CiBudget();
        $walked = GitlabWalker::walk(Yaml::parse($manual, Yaml::PARSE_CUSTOM_TAGS), $budget);
        // (`dependencies:` is read with `needs:`, and every need is charged: about 2.8 nodes an edge, linear: 3,361 nodes at 20 jobs a stage,
        // 7,441 at 30, 16,561 at 45)
        expect(count($walked['commands']))->toBe(29)
            ->and($budget->spent()['nodes'])->toBeLessThan(8_100);
        // and through the whole reader of a file, which prices the same text
        expect(count(Entries::of('GitLab CI', $yaml)['commands']))->toBe(120);
    });
});

describe('the analysis of a shell script is linear in its events, whatever their nesting', function () {
    beforeEach(fn() => CreditGrammar::lift(true));
    afterEach(fn() => CreditGrammar::lift(false));

    $nested = static fn(string $open, string $close, int $depth): array => [...array_fill(0, $depth, $open), 'vendor/bin/phpstan analyse || exit 1', ...array_fill(0, $depth, $close), 'echo done'];

    test('work is a constant per event: it does not grow with the depth', function () use ($nested) {
        foreach ([['(', ')'], ['{', '}'], ['if true; then', 'fi'], ['while true; do', 'done'], ['f() {', '}']] as [$open, $close]) {
            $ratios = [];
            foreach ([10, 100, 250] as $depth) {
                $events = StatusEvents::of($nested($open, $close, $depth), false);
                $ratios[] = StatusEvents::$work / count($events);
            }
            expect(max($ratios))->toBeLessThan(4.0, $open)->and(max($ratios) - min($ratios))->toBeLessThan(0.5, $open);
        }
    });

    test('work is a constant per event: many lines of nested parentheses on a line', function () {
        $deep = str_repeat('( ', 200) . 'vendor/bin/phpstan analyse' . str_repeat(' )', 200);
        $lines = array_fill(0, 40, $deep);
        $events = StatusEvents::of($lines, false);
        expect(count($events))->toBeGreaterThan(40 * 400)->and(StatusEvents::$work / count($events))->toBeLessThan(4.0);
        $events = StatusEvents::of(array_slice($lines, 0, 10), false);
        expect(StatusEvents::$work / count($events))->toBeLessThan(4.0);
    });

    test('ErrexitContexts, ShellMarks, ShellModes and MaskReason are linear or capped', function () {
        $segments = array_fill(0, 5000, ['text' => '( a', 'op' => '&&']);
        $start = microtime(true);
        ErrexitContexts::reasons($segments, false, ShellMarks::FLAG_MID);
        expect(microtime(true) - $start)->toBeLessThan(5.0);
        $text = str_repeat("\x02", 100_000) . 'a';
        $start = microtime(true);
        expect(ShellMarks::plain($text . ShellMarks::NO_PIPEFAIL))->toBe($text)->and(microtime(true) - $start)->toBeLessThan(2.0);
        expect(ShellModes::of(str_repeat('"a b" ', 100_000), true)[1])->not->toBeNull();
        expect(ExitStatus::analyse(['set +e', 'vendor/bin/phpstan analyse', 'echo done'], false)['lifted'])->toBe([]);
    });

    test('a script of 255 nested functions and 10,000 commands runs at 128M, in linear time', function () {
        // the function bodies are found in one pass: a list of the open names kept for each command would be quadratic here
        $open = '';
        $close = '';
        for ($i = 0; $i < 255; $i++) {
            $open .= "f{$i}() {\n";
            $close .= "}\n";
        }
        $run = linearTimeStep($open . str_repeat("echo x\n", 10_000) . Steps::CHECK . "\n" . $close . "f0\n");
        expect($run['exit'])->toBe(0)
            ->and($run['seconds'])->toBeLessThan(20.0)
            ->and($run['results']['typecheck-script']['evidence'])->not->toBe('structurally-wired');
    });

    test('200 nested guarded groups on each of 30 distinct lines run at 128M, and doubling the depth does not square the time', function () {
        $script = static function (int $groups): string {
            $body = '';
            for ($l = 0; $l < 30; $l++) {
                $body .= str_repeat('( ', $groups) . Steps::CHECK . " line{$l}" . str_repeat(' ) || exit 1', $groups) . "\n";
            }

            return $body . "echo done\n";
        };
        $time = static function (int $groups) use ($script): array {
            $best = INF;
            $run = null;
            for ($k = 0; $k < 3; $k++) {
                $run = linearTimeStep($script($groups));
                $best = min($best, $run['seconds']);
            }

            return [$best, $run];
        };
        [$small] = $time(100);
        [$large, $run] = $time(200);
        expect($run['exit'])->toBe(0)
            ->and($run['results']['typecheck-script']['evidence'])->toBe('configured') // a group nested in a list member is not followed
            ->and($large)->toBeLessThan(20.0)
            // the process start and the loading cost the same in both: a quadratic pass would make the large one four times the small one
            ->and($large)->toBeLessThan($small * 3.4 + 0.8);
    });
});
