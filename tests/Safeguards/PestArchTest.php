<?php

declare(strict_types=1);

use Trellis\Safeguards\PestArch;

// No upstream test: PestArch has no upstream file. Which arch() calls of a Pest test file are read as tests that run:
// the live calls, the credited ones, and why none is credited.

/** A Pest test file with `$body` after the opening tag and `declare`. */
function pestFile(string $body): string
{
    return "<?php\n\ndeclare(strict_types=1);\n\n{$body}\n";
}

describe('read', function () {
    test('credits the common shapes of a Pest arch file', function () {
        foreach ([
            "arch('app')->expect('App')->not->toUse(['die', 'dd']);",
            'arch()->preset()->php();',
            "arch('models')->expect('App\\Models')->classes()->toExtend('Model')->ignoring('App\\Models\\Legacy');",
            "\\arch('strict')->expect('App')->toUseStrictTypes()->group('arch');",
            "arch('layers', function () {\n    expect('App\\Domain')->not->toUse('App\\Http');\n});",
            "ARCH('upper case')->expect('App')->each->toBeFinal();",
        ] as $body) {
            expect(PestArch::read(pestFile($body)))->toBe(['calls' => 1, 'credited' => 1, 'why' => null]);
        }
    });

    test('reads what may stand around the calls at the top level', function () {
        $text = pestFile(implode("\n", [
            'namespace Tests;',
            'use App\\Models\\User;',
            'use function Pest\\Laravel\\get;',
            'use function Pest\\arch;',
            'const LAYER = "App";',
            'function layer(): string { return LAYER; }',
            '#[Attribute] final class Helper { public function arch(): void {} }',
            "test('a unit', function () { expect(1)->toBe(1); })->skip();",
            "it('works')->todo();",
            "describe('group', function () { arch('nested')->expect('App')->toBeFinal(); });",
            "dataset('names', ['a']);",
            "arch('app')->expect(LAYER)->not->toUse('dd');",
        ]));
        expect(PestArch::read($text))->toBe(['calls' => 2, 'credited' => 1, 'why' => null]);
    });

    test('counts no call in a comment, a string, a method or a declaration', function () {
        foreach ([
            "// arch('x')->expect('App')->toBeFinal();",
            "/* arch('x')->expect('App')->toBeFinal(); */",
            "# arch('x')->expect('App')->toBeFinal();",
            "\$name = 'arch(';",
            "\$this->arch()->ignore = [];",
            'Pest::arch();',
            'function arch2(): void {}',
        ] as $body) {
            expect(PestArch::read(pestFile($body))['calls'])->toBe(0);
        }
    });

    test('credits no call that is skipped, a todo, filtered or has nothing to check', function () {
        foreach ([
            "arch('x')->expect('App')->toBeFinal()->skip();",
            "arch('x')->expect('App')->toBeFinal()->skip(PHP_OS_FAMILY === 'Windows');",
            "arch('x')->todo();",
            "arch('x')->expect('App')->toBeFinal()->skipOnCi();",
            "arch('x')->expect('App')->toBeFinal()->throws(Exception::class);",
            "arch('x')->expect('App')->toBeFinal()->with(['a']);",
            "arch('x', function () { \$this->markTestSkipped(); expect('App')->toBeFinal(); });",
            "arch('x', function () { return; });",
            "arch('x', function () { throw new PHPUnit\\Framework\\SkippedWithMessageException('later'); });",
            "arch('x', function () { \$this->markTestIncomplete(); });",
            "arch('x', function () { test()->skipOnWindows(); expect('App')->toBeFinal(); });",
            "arch('x');",
            "arch('x')->group('arch');",
        ] as $body) {
            $read = PestArch::read(pestFile($body));
            expect($read['calls'])->toBe(1)
                ->and($read['credited'])->toBe(0)
                ->and($read['why'])->toBeString();
        }
    });

    test('credits no call of a file whose top level may skip, filter or end its tests', function () {
        foreach ([
            "beforeEach(fn () => \$this->markTestSkipped());\narch('x')->expect('App')->toBeFinal();" => "'beforeEach'",
            "uses(Tests\\TestCase::class);\narch('x')->expect('App')->toBeFinal();" => "'uses'",
            "pest()->group('slow');\narch('x')->expect('App')->toBeFinal();" => "'pest'",
            "if (PHP_OS_FAMILY === 'Windows') { return; }\narch('x')->expect('App')->toBeFinal();" => "'if'",
            "return;\narch('x')->expect('App')->toBeFinal();" => "'return'",
            "arch('x')->expect('App')->toBeFinal();\ntest('focus', fn () => expect(1)->toBe(1))->only();" => '->only()',
            "arch('x')->expect('App')->toBeFinal();\ntest('focus', fn () => expect(1)->toBe(1))->{'only'}();" => "('->{')",
            "arch('x')->expect('App')->toBeFinal();\ntest('later', function () { \$skip = 'markTestSkipped'; \$this->\$skip(); });" => "('->\$skip')",
            "arch('x')->expect('App')->toBeFinal()?->{\$name}();" => "('?->{')",
            "test('first', fn () => exit(0));\narch('x')->expect('App')->toBeFinal();" => "'exit'",
            "arch('x', fn () => die());" => "'die'",
            "arch('x', function () { require __DIR__ . '/rules.php'; });" => "'require'",
            "function rules(): void { test()->markTestSkipped(); }\narch('x', function () { rules(); });" => "holds 'markTestSkipped'",
            "declare(ticks=1) {\n    beforeEach(fn () => null);\n}\narch('x')->expect('App')->toBeFinal();" => 'declare block',
            "function arch(): void {}\narch('x')->expect('App')->toBeFinal();" => "'function'",
            "use function Acme\\arch;\narch('x')->expect('App')->toBeFinal();" => 'imports a function named arch',
            "use function Acme\\check as arch;\narch('x')->expect('App')->toBeFinal();" => 'imports a function named arch',
            "use Acme\\{Layer, function arch};\narch('x')->expect('App')->toBeFinal();" => 'imports a function named arch',
            "use function Pest\\arch as check;\narch('x')->expect('App')->toBeFinal();" => 'imports a function named arch',
            "arch('x')->expect('App')->toBeFinal();\n?>\n<p>html</p>" => "'?>",
            "arch('x')->expect('App')->toBeFinal()" => 'brackets do not balance',
            "namespace Tests {\n    arch('x')->expect('App')->toBeFinal();\n}" => 'no arch() call at the top level',
        ] as $body => $why) {
            expect(PestArch::read(pestFile($body)))->toMatchArray(['calls' => 1, 'credited' => 0])
                ->and(PestArch::read(pestFile($body))['why'])->toContain($why);
        }
    });

    test('credits the calls that run beside one that does not', function () {
        $text = pestFile("arch('a')->expect('App')->toBeFinal()->skip();\narch('b')->expect('App')->toBeFinal();");
        expect(PestArch::read($text))->toBe(['calls' => 2, 'credited' => 1, 'why' => null]);
    });

    test('credits an unqualified call in a namespace only when the file imports Pest\'s arch', function () {
        $call = "arch('layers')->expect('App')->toBeFinal();";
        $scoped = PestArch::read(pestFile("namespace Tests;\n{$call}"));
        expect($scoped)->toMatchArray(['calls' => 1, 'credited' => 0])
            ->and($scoped['why'])->toContain('an unqualified arch() call in a namespace may call a function of that namespace');
        foreach ([
            "namespace Tests;\n\\{$call}",
            "namespace Tests;\nuse function Pest\\arch;\n{$call}",
            "namespace Tests;\nuse function \\Pest\\arch as arch;\n{$call}",
            $call,
        ] as $body) {
            expect(PestArch::read(pestFile($body)))->toBe(['calls' => 1, 'credited' => 1, 'why' => null], $body);
        }
        expect(PestArch::read(pestFile("namespace Tests;\n\\{$call}\n{$call}")))->toBe(['calls' => 2, 'credited' => 1, 'why' => null]);
    });
});

describe('loadedProblem', function () {
    test('is null for a file that only extends, configures and declares', function () {
        foreach ([
            "pest()->extend(Tests\\TestCase::class)->in('Feature');\nexpect()->extend('toBeOne', function () { return \$this->toBe(1); });",
            "function login(): void { test()->actingAs(User::factory()->create()); }",
            "dataset('emails', ['a@example.com', 'b@example.com']);",
        ] as $body) {
            expect(PestArch::loadedProblem(pestFile($body)))->toBeNull($body);
        }
    });

    test('names what may skip, filter or end every test', function () {
        foreach ([
            "uses()->beforeEach(fn () => \$this->markTestSkipped())->in(__DIR__);" => "has 'markTestSkipped'",
            "pest()->skip();" => "has 'skip'",
            "test('focus', fn () => expect(1)->toBe(1))->only();" => "has 'only'",
            'exit(0);' => "has 'exit'",
            "require_once __DIR__ . '/helpers.php';" => "has 'require_once'",
            "uses()->beforeEach(fn () => \$this->{'markTest' . 'Skipped'}())->in(__DIR__);" => "a name that is not read ('->{')",
            "test()->\$method();" => "a name that is not read ('->\$method')",
        ] as $body => $why) {
            expect(PestArch::loadedProblem(pestFile($body)))->toContain($why);
        }
    });
});
