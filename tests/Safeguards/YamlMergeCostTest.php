<?php

declare(strict_types=1);

use Symfony\Component\Yaml\Yaml;
use Trellis\Safeguards\ConfigText;
use Trellis\Safeguards\YamlAnchors;
use Trellis\Safeguards\YamlCost;
use Trellis\Tests\Safeguards\Support\YamlShapes;

// No upstream test: the merge term of the YAML cost model. A merge of one alias is priced at the largest anchored
// block, not at the whole file, but only for a text in which the extent of a block is a fact about indentation; every other
// text keeps the whole-file price. The rows below are the shapes of the adversarial grid of docs/parity/safeguards.md:
// what is narrowed, what falls back and why, and, in a child PHP at memory_limit=128M, that the estimate stays above the
// memory the parser takes.

/** `$k` mapping entries `<prefix><i>: 1` at `$pad`. */
function mergeKeys(int $k, string $pad = '  ', string $prefix = 'k'): string
{
    return implode('', array_map(static fn(int $i): string => "{$pad}{$prefix}{$i}: 1\n", range(0, $k - 1)));
}

/** `$n` jobs that merge `$merge`. */
function mergeJobs(int $n, string $merge = '<<: *d'): string
{
    return implode('', array_map(static fn(int $i): string => "job{$i}:\n  {$merge}\n  stage: test\n", range(0, $n - 1)));
}

/**
 * Parse `$text` in a child PHP at memory_limit=128M, the call `ConfigText` makes.
 *
 * @return array{exit: int, bytes: int, status: string}
 */
function mergeChildParse(string $text): array
{
    $file = tempnam(sys_get_temp_dir(), 'yml');
    file_put_contents($file, $text);
    $code = 'require $argv[1] . "/vendor/autoload.php"; $t = (string) file_get_contents($argv[2]); $before = memory_get_usage(); '
        . 'try { Symfony\Component\Yaml\Yaml::parse($t, Symfony\Component\Yaml\Yaml::PARSE_CUSTOM_TAGS, 128, 5000); echo "ok "; } catch (Throwable $e) { echo get_class($e), " "; } '
        . 'echo memory_get_peak_usage(false) - $before;';
    $proc = proc_open([PHP_BINARY, '-d', 'memory_limit=128M', '-r', $code, dirname(__DIR__, 2), $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if ($proc === false) {
        throw new RuntimeException('cannot start php');
    }
    $out = (string) stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    $exit = proc_close($proc);
    unlink($file);
    [$status, $bytes] = array_pad(explode(' ', trim($out)), 2, '0');

    return ['exit' => $exit, 'bytes' => (int) $bytes, 'status' => $status];
}

describe('anchors a merge of one alias is priced at', function () {
    test('the three-key `&defaults` of 300 GitLab jobs is parsed, not refused', function () {
        $text = ".defaults: &defaults\n  image: node:20\n  before_script:\n    - npm ci\n  variables:\n    A: \"1\"\n\n" . implode('', array_map(static fn(int $i): string => "job-{$i}:\n  <<: *defaults\n  stage: test\n  script:\n    - npm run build-{$i}\n\n", range(0, 299)));
        $profile = YamlCost::profile($text);
        expect($profile['merges'])->toBe(300)
            ->and($profile['aliasMerges'])->toBe(300)
            ->and($profile['anchorEntries'])->toBeLessThan(20)
            ->and(YamlCost::refusal($profile))->toBeNull()
            ->and(ConfigText::parseYaml($text)['ok'])->toBeTrue();
        // the whole-file price of the same text, which is what refused it
        $whole = $profile;
        unset($whole['anchorEntries'], $whole['aliasMerges']);
        expect(YamlCost::price($whole)['memory'])->toBeGreaterThan(YamlCost::price($profile)['memory'] * 10);
    });

    test('the block is the lines indented more than the anchor line, blank and comment lines inside', function () {
        // 3 keys: 3 colons and 3 lines, and the anchor line (a colon and a line): 8 entries
        expect((new YamlAnchors(".d: &d\n  a: 1\n  b: 2\n  c: 3\nx: 1\n", 99))->measure()['anchorEntries'])->toBe(8)
            ->and((new YamlAnchors(".d: &d # c\n\n  a: 1\n# c\n  b: 2\n  c: 3\nx: 1\n", 99))->measure()['anchorEntries'])->toBe(10) // 2 + 1 (blank) + 2 + 1 (comment) + 2 + 2
            ->and((new YamlAnchors("- &d\n  a: 1\n- <<: *d\n", 99))->measure())->toBe(['aliasMerges' => 1, 'anchorEntries' => 4])
            ->and((new YamlAnchors("a:\n  b: &d\n    c: 1\n    e: 2\n  f: 1\n<<: *d\n", 99))->measure())->toBe(['aliasMerges' => 1, 'anchorEntries' => 6]);
    });

    test('a block that is itself a flow collection on one line counts its elements, with or without commas', function () {
        $with = (new YamlAnchors("b: &b\n  [1, 2, 3]\n<<: *b\n", 99))->measure()['anchorEntries'];
        $without = (new YamlAnchors("b: &b\n  [[x][x][x]]\n<<: *b\n", 99))->measure()['anchorEntries'];
        // the anchor line (a colon and a line), then the line of the sequence: 2 commas and a bracket and a line, or 4 brackets and a line
        expect($with)->toBe(2 + 4)
            ->and($without)->toBe(2 + 5);
    });

    test('names are not resolved: the largest block is the price of every merge, so a name redefined later is covered', function () {
        $text = "x: &x\n" . mergeKeys(1000) . "y: &x\n" . mergeKeys(3) . mergeJobs(5, '<<: *x');
        expect((new YamlAnchors($text, 99_999))->measure()['anchorEntries'])->toBeGreaterThan(2000);
    });
});

describe('the entries a merge copies never exceed anchorEntries, measured on the parser', function () {
    test('a block that merges two anchors holds the entries of both, more than any block of its own: priced at the whole text', function () {
        $text = "a: &a
" . mergeKeys(10, '  ', 'p') . "b: &b
" . mergeKeys(10, '  ', 'q') . "c: &c
  <<: [*a, *b]
probe:
  <<: *c
";
        $profile = YamlCost::profile($text);
        $copied = count(Yaml::parse($text)['probe']);
        expect($copied)->toBe(20)
            ->and($profile['anchorEntries'])->toBeGreaterThanOrEqual($copied);
    });

    test('an anchor followed by a sequence at its own column holds its items, which the indentation does not show', function () {
        $text = "a: &a
" . str_repeat("- x
", 30) . "probe:
  <<: *a
";
        $profile = YamlCost::profile($text);
        expect(count(Yaml::parse($text)['probe']))->toBe(30)
            ->and($profile['anchorEntries'])->toBeGreaterThanOrEqual(30);
    });

    test('a flow collection that goes on past its line, with an anchor in it, is priced at the whole text', function () {
        $text = "a: [
  &x
  [" . implode(', ', range(1, 40)) . "],
  tail]
probe:
  <<: *x
";
        $profile = YamlCost::profile($text);
        expect(count(Yaml::parse($text)['probe']))->toBe(40)
            ->and($profile['anchorEntries'])->toBeGreaterThanOrEqual(40);
    });
});

describe('texts that keep the whole-file price', function () {
    $whole = [
        'a flow anchor' => 'b: &b {' . implode(', ', array_map(static fn(int $i): string => "k{$i}: 1", range(0, 99))) . "}\n",
        'a value after the anchor name' => "b: &b {a: 1}\n",
        'an anchor of a quoted key' => "\"b\": &b\n  a: 1\n",
        'a tag in front of the anchor' => "b: !!map &b\n  a: 1\n",
        'an unindented sequence' => "b: &b\n- x\n- y\n",
        'an unindented sequence after a comment' => "b: &b\n# c\n\n- x\n",
        'a sequence item with no value' => "- &b\n- x\n",
        'an alias in the block' => "a: &a\n  x: 1\nb: &b\n  y: *a\n",
        'a merge in the block' => "a: &a\n  x: 1\nb: &b\n  <<: *a\n  y: 1\n",
        'a star in a script of the block' => "b: &b\n  script: ls *.php\n",
        'an anchor of an odd name' => "b: &b,c\n  a: 1\n",
        'a trailing tab' => "b: &b\t\n  a: 1\n",
        'an anchor at the start of a flow sequence' => "a: [&x 1, &y 2]\n",
        'an anchor inside a flow collection that goes on' => "a: [\n  &x\n  {k: 1},\n  z]\n",
        'a flow collection that a quote can keep open' => "a: [\"]\", \n  &x\n  [1]]\n",
        'an anchor that is a value start after a non-breaking space' => "- \u{a0}&d\n  a: 1\n",
        'a document marker in front of the anchor' => "--- &d\na: 1\n",
        'an anchor after a double ampersand' => "b: &&z\n  a: 1\n",
    ];
    foreach ($whole as $name => $text) {
        test("{$name}: anchorEntries is the whole text", function () use ($text) {
            $text .= "j:\n  <<: *b\n";
            $profile = YamlCost::profile($text);
            expect($profile['anchorEntries'])->toBe($profile['entries']);
        });
    }

    test('a `<<` that is not a line `<<: *name` is priced at the whole text', function () {
        foreach (["j:\n  <<: [*a, *b]\n", "j:\n  <<:\n    - *a\n", "j:\n  <<:\n    a: 1\n", "j: {<<: *a}\n", "j:\n  \"<<\": *a\n", "- cat <<EOF\n"] as $text) {
            expect(YamlCost::profile("a: &a\n  x: 1\n" . $text)['aliasMerges'])->toBe(0, $text);
        }
    });

    test('an `&` that cannot start an anchor does not make a text fall back', function () {
        $text = ".d: &d\n  a: 1\nx:\n  script:\n    - a && b\n    - c &> d\n    - e &\n    - 'f&g'\n    - R&D\n" . mergeJobs(3);
        $profile = YamlCost::profile($text);
        expect($profile['aliasMerges'])->toBe(3)
            ->and($profile['anchorEntries'])->toBeLessThan($profile['entries']);
    });

    test('a flow collection that starts a value must close on its line, without a quote or a comment, or the text falls back', function () {
        $closed = ".d: &d\n  a: 1\nx: [a, b]\ny: {a: [b], c: d}\nz: \"[\"\nw: echo \${V}\n" . mergeJobs(2);
        $open = ".d: &d\n  a: 1\nx: [a,\n  b]\n" . mergeJobs(2);
        $quoted = ".d: &d\n  a: 1\nx: [\"a\", b]\n" . mergeJobs(2);
        $commented = ".d: &d\n  a: 1\nx: [a, b] # c\n" . mergeJobs(2);
        $profile = YamlCost::profile($closed);
        expect($profile['anchorEntries'])->toBeLessThan($profile['entries']);
        foreach ([$open, $quoted, $commented] as $text) {
            $profile = YamlCost::profile($text);
            expect($profile['anchorEntries'])->toBe($profile['entries']);
        }
    });

    test('the price is never above the whole-file price', function () {
        foreach ([".d: &d\n  a: 1\n" . mergeJobs(10), "b: &b\n" . mergeKeys(50) . mergeJobs(10), "a: &a\n  <<: *b\n" . mergeJobs(3)] as $text) {
            $profile = YamlCost::profile($text);
            $whole = $profile;
            unset($whole['anchorEntries'], $whole['aliasMerges']);
            expect(YamlCost::price($profile)['memory'])->toBeLessThanOrEqual(YamlCost::price($whole)['memory']);
        }
    });
});

describe('entries: the bound of the entries of any collection', function () {
    test('a flow sequence needs no comma between bracketed elements, so a bracket is an entry too', function () {
        $profile = YamlCost::profile('a: [' . str_repeat('[x]', 100) . "]\n");
        expect($profile['entries'])->toBe($profile['tokens'] + 101)
            ->and($profile['entries'])->toBeGreaterThanOrEqual(100);
    });

    test('200 merges of a one-line flow anchor of 20,000 bracketed elements, a fatal at 128M if parsed, are refused', function () {
        $text = 'b: &b [' . str_repeat('[x]', 20000) . "]\n" . mergeJobs(200, '<<: *b');
        expect(YamlCost::refusal(YamlCost::profile($text)))->toBe(YamlCost::TOO_COMPLEX)
            ->and(ConfigText::parseYaml($text))->toBe(['ok' => false, 'error' => YamlCost::TOO_COMPLEX]);
    });
});

describe('the estimate stays above what the parser takes, in a child PHP at 128M', function () {
    // each text is the largest of its shape that the model lets through, up to 4,900 jobs (under the 5,000 aliases the parser accepts)
    $shapes = [
        'defaults of 3 keys, 4,900 jobs' => static fn(int $n): string => ".d: &d\n" . mergeKeys(3) . mergeJobs($n),
        'defaults of 300 keys' => static fn(int $n): string => ".d: &d\n" . mergeKeys(300) . mergeJobs($n),
        'a block mapping of 257 entries (a power of two and one)' => static fn(int $n): string => "d: &d\n" . mergeKeys(257) . mergeJobs($n),
        'a one-line flow sequence of 1,025 elements' => static fn(int $n): string => "d: &d\n  [" . implode(', ', range(0, 1024)) . "]\n" . mergeJobs($n),
        'a one-line flow sequence of 4,097 bracketed elements, no comma' => static fn(int $n): string => "d: &d\n  [" . str_repeat('[x]', 4097) . "]\n" . mergeJobs($n),
        'a block sequence of 1,025 items' => static fn(int $n): string => "d: &d\n" . str_repeat("  - x\n", 1025) . mergeJobs($n),
        'a flow anchor of bracketed elements, priced at the whole text' => static fn(int $n): string => 'd: &d [' . str_repeat('[x]', 5000) . "]\n" . mergeJobs($n),
    ];
    foreach ($shapes as $name => $shape) {
        test($name, function () use ($shape) {
            $text = $shape(min(4900, YamlShapes::largest($shape)));
            $estimate = YamlCost::price(YamlCost::profile($text))['memory'];
            $run = mergeChildParse($text);
            expect($run['exit'])->toBe(0)
                ->and($run['status'])->toBe('ok')
                ->and($run['bytes'])->toBeLessThanOrEqual($estimate);
        });
    }
});
