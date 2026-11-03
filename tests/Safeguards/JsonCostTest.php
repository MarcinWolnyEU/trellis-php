<?php

declare(strict_types=1);

use Trellis\Safeguards\ConfigText;
use Trellis\Safeguards\CreditGrammar;
use Trellis\Safeguards\JsonCost;
use Trellis\Tests\Safeguards\Support\ChildInspect as C;
use Trellis\Tests\Support\TempDir;

// No upstream test: JSON is priced before `json_decode`, from raw counts of its text; the estimate is an upper bound for the shapes
// that cost most per byte; and the JSON configs of a repository, nested and at the cap, are refused or read in a child PHP at 128M.

describe('JSON is priced before json_decode, from raw counts', function () {
    beforeEach(function () {
        CreditGrammar::lift(true);
        ConfigText::resetBudget();
    });

    afterEach(fn() => CreditGrammar::lift(false));

    test('the estimate is 480 per container, 60 per element, 32 per key and 12 per byte', function () {
        expect(JsonCost::price('[[0],{"a":1},{"b":[2,3]}]'))->toBe(480 * 5 + 60 * 3 + 32 * 2 + 12 * 25)
            ->and(JsonCost::price(''))->toBe(0)
            ->and(JsonCost::MAX_BYTES)->toBe(262_144)
            ->and(JsonCost::MAX_MEMORY)->toBe(24 * 1024 * 1024)
            ->and(JsonCost::MAX_MEMORY_TOTAL)->toBe(64 * 1024 * 1024)
            ->and(ConfigText::MAX_JSON_DEPTH)->toBe(128);
    });

    test('a text at the byte cap is read and one byte more is not', function () {
        $at = '[' . str_repeat(' ', JsonCost::MAX_BYTES - 3) . '0]';
        expect(strlen($at))->toBe(JsonCost::MAX_BYTES)
            ->and(ConfigText::parseJson($at)['ok'])->toBeTrue();
        ConfigText::resetBudget();
        expect(ConfigText::parseJson($at . ' ')['ok'])->toBeFalse();
    });

    test('a text over 256 KiB, over 24 MiB estimated, or past the total of the inspection is refused with one message', function () {
        $small = '[' . str_repeat('0,', 40_000) . '0]';
        $nested = '[' . str_repeat('[0],', 45_000) . '0]';
        expect(ConfigText::parseJson(str_repeat(' ', JsonCost::MAX_BYTES) . '[]')['error'] ?? null)->toBe(JsonCost::TOO_COMPLEX)
            ->and(ConfigText::parseJson($small)['ok'])->toBeTrue()
            ->and(ConfigText::parseJson($nested)['error'] ?? null)->toBe(JsonCost::TOO_COMPLEX);
        expect(strlen($nested))->toBeLessThan(JsonCost::MAX_BYTES);
        ConfigText::resetBudget();
        $chunk = '[' . str_repeat('[0],', 6_000) . '0]';
        $ok = 0;
        while ($ok < 100 && ConfigText::parseJson($chunk)['ok']) {
            $ok++;
        }
        expect($ok)->toBe(intdiv(JsonCost::MAX_MEMORY_TOTAL, JsonCost::price($chunk)));
        ConfigText::resetBudget();
        expect(ConfigText::parseJson($chunk)['ok'])->toBeTrue();
    });

    test('nesting of 128 levels is not decoded, 127 is', function () {
        expect(ConfigText::parseJson(str_repeat('[', 127) . str_repeat(']', 127))['ok'])->toBeTrue()
            ->and(ConfigText::parseJson(str_repeat('[', 128) . str_repeat(']', 128))['ok'])->toBeFalse();
    });
});

describe('the JSON estimate is an upper bound for the shapes that cost most per byte', function () {
    beforeEach(fn() => ConfigText::resetBudget());

    $measure = static function (string $text): array {
        $before = memory_get_usage();
        $value = json_decode($text, true, 128);
        $after = memory_get_usage();
        unset($value);

        return [$after - $before, JsonCost::price($text)];
    };

    test('a flat object of 32,933 unique short keys (262 KB) decodes to under 0.9 of its estimate', function () use ($measure) {
        $keys = [];
        for ($i = 0; $i < 32_933; $i++) {
            $keys[] = '"' . base_convert((string) $i, 10, 36) . '":1';
        }
        $text = '{' . implode(',', $keys) . '}';
        [$measured, $estimate] = $measure($text);
        expect(strlen($text))->toBeLessThan(JsonCost::MAX_BYTES)
            ->and($measured)->toBeLessThan((int) (0.9 * $estimate));
        $past = [];
        for ($i = 0; $i < 32_769; $i++) {
            $past[] = '"' . base_convert((string) $i, 10, 36) . '":1';
        }
        [$measured, $estimate] = $measure('{' . implode(',', $past) . '}');
        expect($measured)->toBeLessThan((int) (0.9 * $estimate));
    });

    test('arrays of one-key objects, of chains of objects, of one-element arrays, of numbers and of short strings decode to under 0.9 of their estimates', function () use ($measure) {
        $shapes = [
            '[' . str_repeat('{"a":0},', 32_000) . '{"a":0}]',
            '[' . str_repeat(str_repeat('{"a":', 20) . '0' . str_repeat('}', 20) . ',', 2_000) . '0]',
            '[' . str_repeat('[0],', 60_000) . '[0]]',
            '[' . str_repeat('0,', 130_000) . '0]',
            '[' . str_repeat('"ab",', 52_000) . '"ab"]',
        ];
        foreach ($shapes as $k => $text) {
            [$measured, $estimate] = $measure($text);
            expect($measured)->toBeLessThan((int) (0.9 * $estimate), "shape {$k}");
        }
    });
});

describe('JSON configs at the cap, nested, in 128M', function () {
    /** `$n` arrays nested 64 deep, each followed by a comma. */
    $nested = static fn(int $n): string => str_repeat(str_repeat('[', 64) . '0' . str_repeat(']', 64) . ',', $n);

    foreach (['captainhook.json', '.claude/settings.json', 'infection.json', 'phpbench.json', 'composer-require-checker.json', 'composer.json'] as $name) {
        test("{$name}: 1 MiB of nested arrays, and a cap-sized text of small objects, are refused or read, never fatal", function () use ($name, $nested) {
            $texts = ['{"a":[' . $nested(intdiv(1_048_576 - 64, 130)) . '0],"scripts":{}}', '{"a":[' . str_repeat('{"k":1},', 32_000) . '0],"scripts":{}}'];
            foreach ($texts as $text) {
                $run = C::run(static fn(string $repo) => TempDir::write($repo, [$name => $text]));
                expect($run['exit'])->toBe(0, $run['raw'])
                    ->and($run['peak'])->toBeLessThan(96 * 1048576)
                    ->and($run['results'])->toHaveCount(14);
            }
        });
    }

    test('two 500 KB workflows of local uses and a nested captainhook.json: not fatal, the hook is unknown', function () use ($nested) {
        $run = C::run(static function (string $repo) use ($nested): void {
            foreach ([0, 1] as $f) {
                TempDir::write($repo, [".github/workflows/w{$f}.yml" => "on: push\njobs:\n  a:\n    steps:\n" . implode('', array_map(static fn(int $i): string => "      - uses: ./x/{$f}/{$i}\n", range(1, 20_000)))]);
            }
            TempDir::write($repo, ['captainhook.json' => '{"a":[' . $nested(8_000) . '0]}']);
        });
        expect($run['exit'])->toBe(0, $run['raw'])
            ->and($run['results']['pre-commit-hook']['evidence'])->toBe('unknown')
            ->and($run['results']['ci-pipeline']['evidence'])->toBe('unknown')
            ->and($run['peak'])->toBeLessThan(96 * 1048576);
    });
});
