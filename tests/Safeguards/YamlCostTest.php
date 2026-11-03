<?php

declare(strict_types=1);

use Trellis\Safeguards\ConfigText;
use Trellis\Safeguards\Inspect;
use Trellis\Safeguards\YamlCost;
use Trellis\Tests\Safeguards\Support\SafeguardFixtures as F;
use Trellis\Tests\Safeguards\Support\YamlShapes;
use Trellis\Tests\Support\TempDir;

// No upstream test: the cost model that decides, before symfony/yaml starts, whether a YAML text is parsed. One test per
// count and per dimension of the model, so that a count or a term that is removed, or a coefficient or limit that is
// changed, fails here. Then what ConfigText::parseYaml makes of the model: the refusal of one text, the budget of an inspection.

/** A profile with the given dimensions and zero for the others. */
function profileOf(array $dimensions): array
{
    return [...['bytes' => 0, 'lines' => 0, 'flow' => 0, 'tokens' => 0, 'merges' => 0, 'stars' => 0, 'tags' => 0, 'maxDepth' => 0, 'depthLines' => 0, 'depthBytes' => 0, 'runWork' => 0], ...$dimensions];
}

describe('profile: raw counts of the bytes of the text', function () {
    test('bytes, lines (blank and comment lines included), flow bytes and tokens', function () {
        $profile = YamlCost::profile("a: [1, 2,\n 3]\n\n# c\nb: x\n- y\n");
        expect($profile['bytes'])->toBe(28)
            ->and($profile['lines'])->toBe(6)
            ->and($profile['flow'])->toBe(3)
            ->and($profile['tokens'])->toBe(2 + 2 + 1 + 6)
            ->and($profile['merges'])->toBe(0)
            ->and($profile['stars'])->toBe(0)
            ->and($profile['tags'])->toBe(0);
    });

    test('flow counts commas, opening brackets and opening braces, whatever the quotes make of them', function () {
        expect(YamlCost::profile("a: [x',\"x\",\"x\"]\n")['flow'])->toBe(3)
            ->and(YamlCost::profile("a: [[\"x\"][\"x\"]]\n")['flow'])->toBe(3)
            ->and(YamlCost::profile("a: [\"]\", '[[', {b: c}]\n")['flow'])->toBe(4 + 1 + 1)
            ->and(YamlCost::profile("a: ']]]}}}'\n")['flow'])->toBe(0);
    });

    test('merges count the literal `<<`, stars every `*`, tags every `!`, wherever they are', function () {
        $profile = YamlCost::profile("m:\n  <<: *b\n  \"<<\": [*b, *b]\nrun: phpcs src *.php\nand: !a x && !! y\n");
        expect($profile['merges'])->toBe(2)
            ->and($profile['stars'])->toBe(4)
            ->and($profile['tags'])->toBe(3);
    });

    test('tokens count colons, commas, dashes and lines', function () {
        expect(YamlCost::profile("a: b\n")['tokens'])->toBe(2)
            ->and(YamlCost::profile("- a\n- b-c\n")['tokens'])->toBe(3 + 2)
            ->and(YamlCost::profile("x: [1, 2, 3]\n")['tokens'])->toBe(1 + 2 + 1);
    });

    test('CRLF and lone CR count lines like LF', function () {
        $lf = YamlCost::profile("a:\n  b: 1\n  c: 2\n");
        foreach (["\r\n", "\r"] as $eol) {
            $other = YamlCost::profile(str_replace("\n", $eol, "a:\n  b: 1\n  c: 2\n"));
            expect([$other['lines'], $other['depthLines'], $other['maxDepth']])->toBe([$lf['lines'], $lf['depthLines'], $lf['maxDepth']]);
        }
    });

    test('the levels a line is cut out of: blocks, `- ` chains, and the comments and blanks between them', function () {
        expect(YamlCost::profile("a:\n  b:\n    c: 1\n")['maxDepth'])->toBe(3)
            ->and(YamlCost::profile("- - - x\n")['maxDepth'])->toBe(4)
            ->and(YamlCost::profile("- a: 1\n  b: 2\n")['maxDepth'])->toBe(2)
            ->and(YamlCost::profile("a:\n  b: 1\nc:\n  d:\n    e: 1\n")['maxDepth'])->toBe(3);
        $nested = YamlCost::profile("a:\n  b:\n    c: 1\n# comment\n\nd: 1\n");
        // the comment and the blank line follow the deepest line, so they are in its three levels
        expect($nested['depthLines'])->toBe(1 + 2 + 3 + 3 + 3 + 1)
            ->and($nested['depthBytes'])->toBe(1 * 3 + 2 * 5 + 3 * 9 + 3 * 10 + 3 * 1 + 1 * 5);
    });

    test('every byte of whitespace, control or non-ASCII after a dash is a separator (`\s` under /u reads them all)', function () {
        foreach ([' ', "\t", "\f", "\v", "\x01", "\x7F", "\u{A0}", "\u{2003}", "\u{3000}", "\u{85}"] as $separator) {
            expect(YamlCost::profile(str_repeat('-' . $separator, 5) . "x\n")['maxDepth'])->toBe(6, bin2hex($separator));
        }
        expect(YamlCost::profile("-x\n")['maxDepth'])->toBe(1)
            ->and(YamlCost::profile("--- x\n")['maxDepth'])->toBe(1)
            ->and(YamlCost::profile("-\n")['maxDepth'])->toBe(1)
            ->and(YamlCost::profile("- \n")['maxDepth'])->toBe(1)
            ->and(YamlCost::profile("-\f-\v-\u{A0}-\t- x\n")['maxDepth'])->toBe(6);
    });

    test('a `- ` chain opens its levels at the columns of its dashes, counted from the start of the line', function () {
        // the dashes of line 2 are at columns 0 and 2, so its content is at column 4: a line at column 3 is in the second level only
        $profile = YamlCost::profile("k: 1
- - a: 1
   b: 2
");
        expect($profile['depthLines'])->toBe(1 + 3 + 3)
            ->and(YamlCost::profile("k: 1
- - a: 1
 b: 2
")['depthLines'])->toBe(1 + 3 + 2);
    });

    test('a run of blanks costs its square, once per level', function () {
        expect(YamlCost::profile('a' . str_repeat(' ', 100) . "b\n")['runWork'])->toBe(100 * 100)
            ->and(YamlCost::profile("a:\n  b" . str_repeat(' ', 100) . "c\n")['runWork'])->toBe(2 * 100 * 100)
            ->and(YamlCost::profile('a' . str_repeat("\t", 50) . "b\n")['runWork'])->toBe(50 * 50)
            ->and(YamlCost::profile('a' . str_repeat(" \t", 30) . "b\n")['runWork'])->toBe(60 * 60)
            ->and(YamlCost::profile("a:  b\n")['runWork'])->toBe(4)
            ->and(YamlCost::profile("a: b\n")['runWork'])->toBe(0)
            ->and(YamlCost::profile("a: b   \n")['runWork'])->toBe(9);
    });
});

describe('price: the coefficients of the model, pinned', function () {
    test('seconds per unit', function () {
        $seconds = static fn(array $dimensions): float => round(YamlCost::price(profileOf($dimensions))['seconds'], 9);
        expect($seconds(['bytes' => 1_000_000]))->toBe(1.0)
            ->and($seconds(['lines' => 1_000_000]))->toBe(20.0)
            ->and($seconds(['depthBytes' => 1_000_000]))->toBe(0.02)
            ->and($seconds(['depthLines' => 1_000_000]))->toBe(6.5)
            ->and($seconds(['flow' => 1_000_000, 'bytes' => 1_000_000]) - $seconds(['bytes' => 1_000_000]))->toBe(700.0)
            ->and($seconds(['runWork' => 1_000_000_000]))->toBe(0.6)
            ->and($seconds(['tags' => 1_000_000]))->toBe(30.0)
            ->and($seconds(['stars' => 1_000_000, 'tokens' => 1_000_000]))->toBe(10_000.0)
            ->and($seconds(['merges' => 1_000_000, 'tokens' => 1_000_000]))->toBe(0.0)
            ->and($seconds(['maxDepth' => 1_000_000]))->toBe(0.0);
    });

    test('bytes of memory per unit', function () {
        $memory = static fn(array $dimensions): int => YamlCost::price(profileOf($dimensions))['memory'];
        expect($memory(['bytes' => 1000]))->toBe(36_000)
            ->and($memory(['lines' => 1000]))->toBe(36_000)
            ->and($memory(['depthBytes' => 1000]))->toBe(6500)
            ->and($memory(['depthLines' => 1000]))->toBe(70_000)
            ->and($memory(['merges' => 10, 'tokens' => 100]))->toBe(96_000)
            ->and($memory(['merges' => 10]))->toBe(0)
            ->and($memory(['tokens' => 100]))->toBe(0)
            ->and($memory(['flow' => 1000, 'stars' => 1000, 'tags' => 1000, 'runWork' => 1000]))->toBe(0);
    });
});

describe('refusal: every dimension has a shape that refuses it', function () {
    foreach (YamlShapes::TERMS as $term) {
        test("{$term}: the shape at the limit is parsed and one step more is refused", function () use ($term) {
            expect(YamlCost::refusal(YamlCost::profile(YamlShapes::atLimit($term))))->toBeNull()
                ->and(YamlCost::refusal(YamlCost::profile(YamlShapes::overLimit($term))))->toBe(YamlCost::TOO_COMPLEX);
        });
    }

    test('the limits of one file: 512 KiB, 3.5 seconds, 64 MiB; of an inspection, 20 seconds', function () {
        $passes = static fn(array $dimensions): bool => YamlCost::refusal(profileOf($dimensions)) === null;
        expect(YamlCost::MAX_BYTES)->toBe(512 * 1024)
            ->and(YamlCost::MAX_SECONDS)->toBe(3.5)
            ->and(YamlCost::MAX_MEMORY)->toBe(64 * 1048576)
            ->and(YamlCost::MAX_SECONDS_TOTAL)->toBe(20.0)
            ->and($passes(['bytes' => 524_288]))->toBeTrue()
            ->and($passes(['bytes' => 524_289]))->toBeFalse()
            ->and($passes(['lines' => 174_000]))->toBeTrue()
            ->and($passes(['lines' => 176_000]))->toBeFalse()
            ->and($passes(['depthLines' => 538_000]))->toBeTrue()
            ->and($passes(['depthLines' => 539_000]))->toBeFalse()
            ->and($passes(['depthBytes' => 10_300_000]))->toBeTrue()
            ->and($passes(['depthBytes' => 10_400_000]))->toBeFalse()
            ->and($passes(['merges' => 1, 'tokens' => 699_000]))->toBeTrue()
            ->and($passes(['merges' => 1, 'tokens' => 700_000]))->toBeFalse()
            ->and($passes(['stars' => 1000, 'tokens' => 348_000]))->toBeTrue()
            ->and($passes(['stars' => 1000, 'tokens' => 352_000]))->toBeFalse()
            ->and($passes(['tags' => 116_000]))->toBeTrue()
            ->and($passes(['tags' => 117_000]))->toBeFalse()
            ->and($passes(['runWork' => 5_800_000_000]))->toBeTrue()
            ->and($passes(['runWork' => 5_900_000_000]))->toBeFalse()
            ->and($passes(['flow' => 48_000, 'bytes' => 100_000]))->toBeTrue()
            ->and($passes(['flow' => 49_000, 'bytes' => 100_000]))->toBeFalse();
    });
});

describe('a text over the limits is refused before the parser starts', function () {
    beforeEach(function () {
        $this->repo = TempDir::create('trellis-safeguards-');
        ConfigText::resetBudget();
    });

    afterEach(function () {
        TempDir::remove($this->repo);
        ConfigText::resetBudget();
    });

    /** A one-line flow sequence of `$commas + 1` quoted strings. */
    $flow = static fn(int $commas): string => 'a: [' . implode(',', array_fill(0, $commas + 1, '"x"')) . "]\n";

    test('a file below the limit parses', function () use ($flow) {
        $parsed = ConfigText::parseYaml($flow(10000));
        expect($parsed['ok'])->toBeTrue();
    });

    test('a text of exactly 512 KiB is parsed, one byte more is not', function () {
        $at = "a: 1\n#" . str_repeat('x', 524_288 - 7) . "\n";
        expect(strlen($at))->toBe(524_288)
            ->and(ConfigText::parseYaml($at))->toBe(['ok' => true, 'value' => ['a' => 1]])
            ->and(ConfigText::parseYaml($at . 'x'))->toBe(['ok' => false, 'error' => YamlCost::TOO_COMPLEX]);
    });

    test('a refused text is never handed to the parser: a run of 1,000,000 blanks and a 512 KB one-line flow sequence are refused at once, with a fixed message', function () use ($flow) {
        foreach (['a' . str_repeat(' ', 1_000_000) . "b\n", $flow(131000)] as $text) {
            $started = microtime(true);
            $parsed = ConfigText::parseYaml($text);
            expect(microtime(true) - $started)->toBeLessThan(30.0)
                ->and($parsed)->toBe(['ok' => false, 'error' => 'too complex to parse safely (the YAML budget of this inspection is spent or the file is too large)']);
        }
    });

    test('merges of a large block, deep nesting and a long blank run are refused', function () {
        $merges = "b: &b\n" . implode('', array_map(static fn(int $i): string => "  k{$i}: v\n", range(1, 3500))) . implode('', array_map(static fn(int $i): string => "m{$i}:\n  <<: *b\n", range(1, 1600)));
        $deep = '';
        for ($i = 0; $i < 120; $i++) {
            $deep .= str_repeat(' ', $i) . "n{$i}:\n";
        }
        $deep .= implode('', array_map(static fn(int $i): string => str_repeat(' ', 120) . "k{$i}: v\n", range(1, 50000)));
        $blank = 'a' . str_repeat(' ', 524_288) . "b\n";
        foreach ([$merges, $deep, $blank, '- a' . str_repeat(' ', 524_288) . "b\n"] as $text) {
            expect(ConfigText::parseYaml($text))->toBe(['ok' => false, 'error' => YamlCost::TOO_COMPLEX]);
        }
    });

    test('multi-line, nested and flow-mapping shapes are charged the same way', function () {
        $multiline = "a: [\n" . str_repeat("  \"xxxxxxxxxxxxxxxx\",\n", 60000) . "]\n";
        $nested = 'a: ' . str_repeat('[', 100) . implode(',', array_fill(0, 100000, '"x"')) . str_repeat(']', 100) . "\n";
        $map = 'a: {' . implode(',', array_map(static fn(int $i): string => "k{$i}: \"x\"", range(1, 70000))) . "}\n";
        foreach ([$multiline, $nested, $map] as $text) {
            expect(YamlCost::price(YamlCost::profile($text))['seconds'])->toBeGreaterThan(YamlCost::MAX_SECONDS)
                ->and(ConfigText::parseYaml($text)['ok'])->toBeFalse();
        }
    });

    test('a refused deptrac.yaml and a refused CI file are unknown, not absent or wired', function () use ($flow) {
        F::put($this->repo, 'deptrac.yaml', $flow(131000));
        F::put($this->repo, '.gitlab-ci.yml', $flow(131000));
        $inspected = F::results($this->repo);
        expect($inspected['architecture-check']['evidence'])->toBe('unknown')
            ->and($inspected['ci-pipeline']['evidence'])->toBe('unknown')
            ->and($inspected['ci-pipeline']['notes'])->toContain('too complex to parse safely');
    });
});

describe('the YAML budget of an inspection', function () {
    beforeEach(function () {
        $this->repo = TempDir::create('trellis-safeguards-');
        ConfigText::resetBudget();
    });

    afterEach(function () {
        TempDir::remove($this->repo);
        ConfigText::resetBudget();
    });

    test('the estimated time is summed over an inspection and reset by the next one', function () {
        // cheap to parse and dear to the model: a run of 60,000 blanks in a plain scalar, priced about 2 s
        $text = 'a: b' . str_repeat(' ', 60000) . "c#\n";
        $seconds = YamlCost::price(YamlCost::profile($text))['seconds'];
        $parses = (int) floor(YamlCost::MAX_SECONDS_TOTAL / $seconds);
        expect($seconds)->toBeLessThan(YamlCost::MAX_SECONDS)
            ->and($parses * strlen($text))->toBeLessThan(ConfigText::MAX_PARSED_BYTES_TOTAL);
        for ($i = 0; $i < $parses; $i++) {
            expect(ConfigText::parseYaml($text)['ok'])->toBeTrue();
        }
        expect(ConfigText::parseYaml($text))->toBe(['ok' => false, 'error' => YamlCost::TOO_COMPLEX]);
        ConfigText::resetBudget();
        expect(ConfigText::parseYaml($text)['ok'])->toBeTrue();
    });

    test('the YAML bytes of an inspection are limited', function () {
        // one long line: cheap to parse and to price (1.25 s), so the 6 MiB budget is spent before the 20 s one
        $text = 'a: ' . str_repeat('v', 500_000) . "\n";
        $parses = (int) floor(ConfigText::MAX_PARSED_BYTES_TOTAL / strlen($text));
        expect($parses * YamlCost::price(YamlCost::profile($text))['seconds'])->toBeLessThan(YamlCost::MAX_SECONDS_TOTAL);
        for ($i = 0; $i < $parses; $i++) {
            expect(ConfigText::parseYaml($text)['ok'])->toBeTrue();
        }
        expect(ConfigText::parseYaml($text))->toBe(['ok' => false, 'error' => YamlCost::TOO_COMPLEX]);
    });

    test('two inspections in one process each have their own YAML budget', function () {
        // Files that are cheap to parse and dear to the model (a run of 60,000 blanks in a plain scalar, priced about 2 s): the budget of one
        // inspection (20 s) is spent by the ninth. A second inspection must see exactly what the first saw.
        $text = 'a: b' . str_repeat(' ', 60000) . "c#\n";
        $price = YamlCost::price(YamlCost::profile($text))['seconds'];
        $files = ['deptrac.yaml', 'lefthook.yml', 'grumphp.yml', '.gitlab-ci.yml', '.travis.yml', '.circleci/config.yml', '.semaphore/semaphore.yml', '.scrutinizer.yml', '.github/workflows/a.yml', '.github/workflows/b.yml'];
        $needed = (int) floor(YamlCost::MAX_SECONDS_TOTAL / $price) + 1;
        expect($price)->toBeLessThan(YamlCost::MAX_SECONDS)
            ->and($needed)->toBeLessThanOrEqual(count($files))
            ->and($needed * strlen($text))->toBeLessThan(ConfigText::MAX_PARSED_BYTES_TOTAL);
        foreach (array_slice($files, 0, $needed) as $file) {
            F::put($this->repo, $file, $text);
        }
        $first = json_encode(Inspect::inspectSafeguards($this->repo), JSON_THROW_ON_ERROR);
        $second = json_encode(Inspect::inspectSafeguards($this->repo), JSON_THROW_ON_ERROR);
        expect(substr_count($first, 'too complex to parse safely'))->toBeGreaterThan(0)
            ->and(substr_count($first, 'too complex to parse safely'))->toBeLessThan($needed)
            ->and($second)->toBe($first);
    });
});

describe('the pass itself is linear', function () {
    test('a 1 MiB text of each of the worst shapes is profiled in under 30 seconds', function () {
        foreach (["a: x\n", "- - - - - - x\n", 'a:  b' . str_repeat(' ', 40) . "c\n", "k: [a, b, c, \"d\"]\n"] as $unit) {
            $text = str_repeat($unit, intdiv(1_048_576, strlen($unit)));
            $started = microtime(true);
            YamlCost::profile($text);
            expect(microtime(true) - $started)->toBeLessThan(30.0);
        }
    });
});

describe('the floor of symfony/yaml', function () {
    // The first release of each allowed branch whose lexer limits the nesting of flow collections: 7.4.18; 8.0 never got it
    // (8.0.15 is the last 8.0 release, and 8.0.0-8.0.11 even ignore the nesting and alias arguments), 8.1.6 did.
    $floors = ['7.4' => '7.4.18', '8.1' => '8.1.6'];

    test('composer.json allows each branch of symfony/yaml only from the first release whose lexer limits the nesting of flow collections', function () use ($floors) {
        $composer = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        $allowed = [];
        foreach (explode('||', $composer['require']['symfony/yaml']) as $branch) {
            expect(preg_match('/^\s*\^(\d+\.\d+)\.(\d+)\s*$/', $branch, $m))->toBe(1, $branch);
            $allowed[$m[1]] = "{$m[1]}.{$m[2]}";
        }
        expect($allowed)->toBe($floors);
    });

    test('the installed parser is at or above the floor of its branch', function () use ($floors) {
        $version = ltrim((string) \Composer\InstalledVersions::getVersion('symfony/yaml'), 'v');
        $branch = implode('.', array_slice(explode('.', $version), 0, 2));
        // a branch after the last one with a floor (8.2 and up) is held to the last floor; a branch with none (8.0) fails
        $floor = $floors[$branch] ?? (version_compare($branch, (string) array_key_last($floors), '>') ? end($floors) : null);
        expect($floor)->not->toBeNull($version)
            ->and(version_compare($version, (string) $floor, '>='))->toBeTrue($version);
    });
});
