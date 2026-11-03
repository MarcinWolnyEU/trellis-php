<?php

declare(strict_types=1);

use Trellis\Contract\Schema\Issues;
use Trellis\Contract\Schema\JsRegex;
use Trellis\Contract\Schema\RefinementContext;
use Trellis\Contract\Schema\SchemaError;
use Trellis\Contract\Schema\Undefined;
use Trellis\Contract\Schema\Z;
use Trellis\Support\Json;

/** The single message of a failed parse. */
function schemaMessages(\Trellis\Contract\Schema\Schema $schema, mixed $value): array
{
    return array_column($schema->safeParse($value)->issues(), 'message');
}

describe('zod 4.4.3 English messages', function () {
    test('reports type mismatches with the received JSON type', function () {
        expect(schemaMessages(Z::string(), 3))->toBe(['Invalid input: expected string, received number'])
            ->and(schemaMessages(Z::number(), 'x'))->toBe(['Invalid input: expected number, received string'])
            ->and(schemaMessages(Z::number(), NAN))->toBe(['Invalid input: expected number, received NaN'])
            ->and(schemaMessages(Z::boolean(), null))->toBe(['Invalid input: expected boolean, received null'])
            ->and(schemaMessages(Z::array(Z::string()), ['a' => 1]))->toBe(['Invalid input: expected array, received object'])
            ->and(schemaMessages(Z::strictObject([]), [1, 2]))->toBe(['Invalid input: expected object, received array'])
            ->and(schemaMessages(Z::record(Z::string(), Z::number()), 'x'))->toBe(['Invalid input: expected record, received string'])
            ->and(schemaMessages(Z::number()->int(), 1.5))->toBe(['Invalid input: expected int, received number']);
    });

    test('reports sizes and bounds', function () {
        expect(schemaMessages(Z::string()->min(1), ''))->toBe(['Too small: expected string to have >=1 characters'])
            ->and(schemaMessages(Z::string()->max(2), 'abc'))->toBe(['Too big: expected string to have <=2 characters'])
            ->and(schemaMessages(Z::array(Z::string())->min(2), ['a']))->toBe(['Too small: expected array to have >=2 items'])
            ->and(schemaMessages(Z::array(Z::string())->max(1), ['a', 'b']))->toBe(['Too big: expected array to have <=1 items'])
            ->and(schemaMessages(Z::number()->min(0)->max(100), 101))->toBe(['Too big: expected number to be <=100'])
            ->and(schemaMessages(Z::number()->nonnegative(), -0.5))->toBe(['Too small: expected number to be >=0'])
            ->and(schemaMessages(Z::number()->positive(), 0))->toBe(['Too small: expected number to be >0'])
            ->and(schemaMessages(Z::number()->gt(0)->lte(1), 1.5))->toBe(['Too big: expected number to be <=1']);
    });

    test('reports enums, literals, patterns and formats', function () {
        expect(schemaMessages(Z::enum(['a', 'b']), 'c'))->toBe(['Invalid option: expected one of "a"|"b"'])
            ->and(schemaMessages(Z::literal('x'), 'y'))->toBe(['Invalid input: expected "x"'])
            ->and(schemaMessages(Z::literal(true), false))->toBe(['Invalid input: expected true'])
            ->and(schemaMessages(Z::literal(1), 2))->toBe(['Invalid input: expected 1'])
            ->and(schemaMessages(Z::string()->regex('^a/b$'), 'x'))->toBe(['Invalid string: must match pattern /^a\/b$/'])
            ->and(schemaMessages(Z::string()->regex('^a$', 'must be a'), 'x'))->toBe(['must be a'])
            ->and(schemaMessages(Z::isoDatetime(), '2026-01-01'))->toBe(['Invalid ISO datetime']);
    });

    test('reports unrecognized keys once per object, after the field issues', function () {
        $schema = Z::strictObject(['a' => Z::string()]);
        expect($schema->safeParse(['a' => 1, 'x' => 1, 'y' => 2])->issues())->toBe([
            ['path' => ['a'], 'message' => 'Invalid input: expected string, received number', 'code' => 'invalid_type'],
            ['path' => [], 'message' => 'Unrecognized keys: "x", "y"', 'code' => 'unrecognized_keys'],
        ])
            ->and(schemaMessages($schema, ['a' => 'ok', 'x' => 1]))->toBe(['Unrecognized key: "x"']);
    });

    test('reports a missing required key as received undefined', function () {
        expect(Z::strictObject(['a' => Z::string()])->safeParse([])->issues())->toBe([
            ['path' => ['a'], 'message' => 'Invalid input: expected string, received undefined', 'code' => 'invalid_type'],
        ]);
    });

    test('reports an unmatched discriminator at the discriminator key, naming the options', function () {
        $schema = Z::discriminatedUnion('kind', [
            Z::strictObject(['kind' => Z::literal('a')]),
            Z::strictObject(['kind' => Z::enum(['b', 'c'])]),
        ]);
        expect($schema->safeParse(['kind' => 'z'])->issues())->toBe([[
            'path' => ['kind'],
            'message' => "Invalid discriminator value. Expected 'a' | 'b' | 'c'",
            'code' => 'invalid_union',
        ]])
            ->and($schema->parse(['kind' => 'c']))->toBe(['kind' => 'c'])
            ->and(schemaMessages($schema, 'x'))->toBe(['Invalid input: expected object, received string']);
    });

    test('reports invalid record keys at the key path', function () {
        expect(Z::record(Z::string()->regex('^[a-z]+$'), Z::number())->safeParse(['Bad' => 1])->issues())->toBe([
            ['path' => ['Bad'], 'message' => 'Invalid key in record', 'code' => 'invalid_key'],
        ]);
    });
});

describe('abort semantics (zod continue rule)', function () {
    test('runs object refinements after non-aborting field check failures', function () {
        $schema = Z::strictObject(['name' => Z::string()->min(1)])
            ->superRefine(static fn(array $value, RefinementContext $ctx) => $ctx->addIssue('refined', ['name']));
        expect(schemaMessages($schema, ['name' => '']))->toBe(['Too small: expected string to have >=1 characters', 'refined']);
    });

    test('skips object refinements after a type failure or unknown key', function () {
        $schema = Z::strictObject(['name' => Z::string()])
            ->superRefine(static fn(array $value, RefinementContext $ctx) => $ctx->addIssue('refined'));
        expect(schemaMessages($schema, ['name' => 1]))->toBe(['Invalid input: expected string, received number'])
            ->and(schemaMessages($schema, ['name' => 'x', 'y' => 1]))->toBe(['Unrecognized key: "y"']);
    });

    test('reports every failing string check, and an explicit abort stops later checks', function () {
        expect(schemaMessages(Z::string()->min(3)->regex('^[a-z]+$', 'lowercase'), 'A'))
            ->toBe(['Too small: expected string to have >=3 characters', 'lowercase'])
            ->and(schemaMessages(Z::number()->int()->min(5), 1.5))->toBe(['Invalid input: expected int, received number'])
            ->and(schemaMessages(Z::string()->refine(static fn() => false, ['message' => 'first', 'abort' => true])->refine(static fn() => false, 'second'), 'x'))
            ->toBe(['first']);
    });

    test('keeps length checks running on lengthable values after a type failure', function () {
        expect(schemaMessages(Z::string()->min(1), []))->toBe([
            'Invalid input: expected string, received array',
            'Too small: expected array to have >=1 items',
        ]);
    });

    test('locates refine and superRefine issues relative to the refined value', function () {
        $schema = Z::strictObject([
            'items' => Z::array(Z::number())->superRefine(static function (array $items, RefinementContext $ctx): void {
                $ctx->addIssue('second item must be even', [1]);
            }),
            'tag' => Z::string()->refine(static fn(string $tag): bool => $tag !== 'x', ['message' => 'no x', 'path' => ['inner']]),
        ]);
        expect($schema->safeParse(['items' => [1, 3], 'tag' => 'x'])->issues())->toBe([
            ['path' => ['items', 1], 'message' => 'second item must be even', 'code' => 'custom'],
            ['path' => ['tag', 'inner'], 'message' => 'no x', 'code' => 'custom'],
        ]);
    });
});

describe('normalization', function () {
    test('rebuilds objects in shape order, dropping absent optionals and filling defaults', function () {
        $schema = Z::strictObject([
            'a' => Z::string(),
            'b' => Z::number()->optional(),
            'c' => Z::array(Z::string())->default([]),
            'd' => Z::strictObject(['e' => Z::boolean()->default(true)])->prefault([]),
        ]);
        expect($schema->parse(['c' => ['x'], 'a' => 'y']))->toBe(['a' => 'y', 'c' => ['x'], 'd' => ['e' => true]]);
    });

    test('keeps explicit null distinct from an absent key', function () {
        $schema = Z::strictObject(['a' => Z::string()->optional(), 'b' => Z::string()->nullable()]);
        expect($schema->parse(['b' => null]))->toBe(['b' => null])
            ->and($schema->accepts(['a' => null, 'b' => null]))->toBeFalse()
            ->and($schema->accepts([]))->toBeFalse();
    });

    test('strips, rejects or passes through unknown keys by object mode', function () {
        $shape = ['a' => Z::number()];
        expect(Z::object($shape)->parse(['a' => 1, 'b' => 2]))->toBe(['a' => 1])
            ->and(Z::strictObject($shape)->accepts(['a' => 1, 'b' => 2]))->toBeFalse()
            ->and(Z::looseObject($shape)->parse(['b' => 2, 'a' => 1]))->toBe(['a' => 1, 'b' => 2]);
    });

    test('accepts stdClass objects and empty arrays as JSON objects', function () {
        $schema = Z::strictObject(['a' => Z::record(Z::string(), Z::number())->optional()]);
        expect($schema->parse((object) ['a' => new stdClass()]))->toBe(['a' => []])
            ->and($schema->parse([]))->toBe([])
            ->and(Z::array(Z::number())->accepts(new stdClass()))->toBeFalse();
    });

    test('normalizes integral floats under int() and accepts them as JS numbers', function () {
        expect(Z::number()->int()->parse(3.0))->toBe(3)
            ->and(Z::number()->parse(3.0))->toBe(3.0)
            ->and(Z::number()->accepts('3'))->toBeFalse()
            ->and(Z::number()->int()->accepts(9007199254740992))->toBeFalse()
            ->and(Z::literal(1)->accepts(1.0))->toBeTrue();
    });

    test('rejects booleans and numeric strings where numbers are expected', function () {
        expect(Z::number()->accepts(true))->toBeFalse()
            ->and(Z::boolean()->accepts(1))->toBeFalse()
            ->and(Z::string()->accepts(1))->toBeFalse();
    });

    test('treats records over enum keys as exhaustive and partial records as open', function () {
        $exhaustive = Z::record(Z::enum(['a', 'b']), Z::number());
        $partial = Z::partialRecord(Z::enum(['a', 'b']), Z::number());
        expect($exhaustive->accepts(['a' => 1]))->toBeFalse()
            ->and($exhaustive->parse(['b' => 2, 'a' => 1]))->toBe(['a' => 1, 'b' => 2])
            ->and(schemaMessages($exhaustive, ['a' => 1, 'b' => 2, 'c' => 3]))->toBe(['Unrecognized key: "c"'])
            ->and($partial->parse(['b' => 2]))->toBe(['b' => 2])
            ->and(schemaMessages($partial, ['c' => 1]))->toBe(['Invalid key in record']);
    });

    test('resolves unions to the first clean option', function () {
        $schema = Z::union([Z::string()->min(1), Z::number(), Z::boolean()]);
        expect($schema->parse(false))->toBeFalse()
            ->and($schema->parse(2))->toBe(2)
            ->and(schemaMessages($schema, []))->toBe(['Invalid input'])
            // Exactly one non-aborted option: its issues are reported.
            ->and(schemaMessages($schema, ''))->toBe(['Too small: expected string to have >=1 characters']);
    });

    test('checks tuple length and positions', function () {
        $schema = Z::tuple([Z::string(), Z::number()]);
        expect($schema->parse(['a', 1]))->toBe(['a', 1])
            ->and(schemaMessages($schema, ['a']))->toBe(['Too small: expected array to have >=2 items'])
            ->and($schema->safeParse(['a', 1, 2])->issues()[0]['message'])->toBe('Too big: expected array to have <=2 items')
            ->and($schema->safeParse([1, 1])->issues()[0]['path'])->toBe([0]);
    });

    test('derives enums with exclude, extract and options', function () {
        $modes = Z::enum(['exact', 'normalized', 'near']);
        expect($modes->exclude(['near'])->options())->toBe(['exact', 'normalized'])
            ->and($modes->extract(['near'])->accepts('exact'))->toBeFalse()
            ->and(fn() => $modes->exclude(['missing']))->toThrow(InvalidArgumentException::class);
    });

    test('extends objects keeping their refinements and appending new keys', function () {
        $base = Z::strictObject(['a' => Z::number()])
            ->refine(static fn(array $value): bool => $value['a'] > 0, 'a must be positive');
        $extended = $base->extend(['b' => Z::string()]);
        expect($extended->keys())->toBe(['a', 'b'])
            ->and(schemaMessages($extended, ['a' => 0, 'b' => 'x']))->toBe(['a must be positive'])
            ->and(fn() => $base->extend(['a' => Z::string()]))->toThrow(LogicException::class);
    });

    test('never leaks the absent sentinel into output', function () {
        $schema = Z::strictObject(['a' => Z::unknown()->optional(), 'b' => Z::array(Z::unknown())]);
        expect($schema->parse(['b' => [null]]))->toBe(['b' => [null]])
            ->and(Z::string()->optional()->parse(Undefined::Value))->toBe(Undefined::Value);
    });
});

describe('dump', function () {
    test('prints empty records and objects as {} while lists stay []', function () {
        $schema = Z::strictObject([
            'options' => Z::record(Z::string(), Z::number()),
            'nested' => Z::strictObject(['inner' => Z::record(Z::string(), Z::number())->optional()]),
            'list' => Z::array(Z::strictObject([])),
        ]);
        $value = $schema->parse(['options' => [], 'nested' => [], 'list' => [[]]]);
        expect(Json::encode($schema->dump($value)))->toBe('{"options":{},"nested":{},"list":[{}]}');
    });

    test('preserves key order and leaves non-empty maps as arrays', function () {
        $schema = Z::record(Z::string(), Z::strictObject(['max' => Z::number()]));
        $dumped = $schema->dump(['z.metric' => ['max' => 1], 'a.metric' => ['max' => 2]]);
        expect($dumped)->toBe(['z.metric' => ['max' => 1], 'a.metric' => ['max' => 2]])
            ->and(Json::encode($schema->dump(['0' => ['max' => 1]])))->toBe('{"0":{"max":1}}');
    });

    test('follows unions, discriminated unions, optionals and defaults', function () {
        $schema = Z::strictObject([
            'pick' => Z::discriminatedUnion('kind', [
                Z::strictObject(['kind' => Z::literal('a'), 'map' => Z::record(Z::string(), Z::number())]),
                Z::strictObject(['kind' => Z::literal('b'), 'list' => Z::array(Z::number())]),
            ]),
            'either' => Z::union([Z::string(), Z::record(Z::string(), Z::number())])->optional(),
            'defaulted' => Z::record(Z::string(), Z::number())->default([]),
        ]);
        $dumped = $schema->dump(['pick' => ['kind' => 'a', 'map' => []], 'either' => [], 'defaulted' => []]);
        expect(Json::encode($dumped))->toBe('{"pick":{"kind":"a","map":{}},"either":{},"defaulted":{}}')
            ->and(Json::encode($schema->dump(['pick' => ['kind' => 'b', 'list' => []]])))->toBe('{"pick":{"kind":"b","list":[]}}');
    });
});

describe('Issues formatter', function () {
    test('renders issues as upstream does: dotted path or <root>, joined by "; "', function () {
        $result = Z::strictObject(['policy' => Z::strictObject(['maxIndex' => Z::number()->max(100)])])
            ->safeParse(['policy' => ['maxIndex' => 400], 'hooks' => 1]);
        expect(Issues::format($result->issues()))
            ->toBe('policy.maxIndex: Too big: expected number to be <=100; <root>: Unrecognized key: "hooks"')
            ->and($result->error?->getMessage())->toBe(Issues::format($result->issues()))
            ->and(Issues::path(['a', 0, 'b']))->toBe('a.0.b');
    });

    test('throws SchemaError from parse with the issues attached', function () {
        try {
            Z::number()->parse('x');
            $this->fail('expected a SchemaError');
        } catch (SchemaError $error) {
            expect($error->issues())->toHaveCount(1)
                ->and($error->getMessage())->toBe('<root>: Invalid input: expected number, received string');
        }
    });
});

describe('JsRegex', function () {
    test('anchors $ at the very end like JavaScript', function () {
        $pattern = (string) JsRegex::compile('^abc$');
        expect(JsRegex::test($pattern, 'abc'))->toBeTrue()
            ->and(JsRegex::test($pattern, "abc\n"))->toBeFalse();
    });

    test('rejects uncompileable sources and displays sources as JS literals', function () {
        expect(JsRegex::compile('^src/('))->toBeNull()
            ->and(JsRegex::display('^src/[/]x'))->toBe('/^src\/[/]x/')
            ->and(fn() => Z::string()->regex('('))->toThrow(InvalidArgumentException::class);
    });
});
