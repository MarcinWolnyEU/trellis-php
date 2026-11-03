<?php

declare(strict_types=1);

use Trellis\Safeguards\CiBudget;
use Trellis\Safeguards\CiPatterns;
use Trellis\Safeguards\CiRe2;
use Trellis\Safeguards\Re2Syntax;
use Trellis\Tests\Safeguards\Support\Levels;

// No upstream test: the patterns of CI conditions and filters. `CiPatterns` reads only the subset that RE2 (GitLab, CircleCI), Ruby (Travis)
// and PCRE read alike; `Re2Syntax` says which patterns RE2 does not compile (after RE2's syntax page and parser), and `CiRe2` finds them
// where GitLab and CircleCI compile one: the CI refuses such a file.

describe('the patterns that are read (CiPatterns)', function () {
    test('reads the patterns that RE2, Ruby and PCRE read alike', function () {
        foreach (['^main$', '(a)+', '(?:a|b)*?', '^v\d+\.\d+$', '[a-z0-9_-]+', '[^/]+', '\bfoo\b', '\bmain\b', 'a{2,3}?', 'x{2,3}', 'a{0}', '[\]\-]', '\/', '[a&b]', '^f[u]ll$', 'a\d+', '\w\s\.',
            '(a|b)+c?', '^release-.*$'] as $pattern) {
            expect(CiPatterns::compile($pattern))->not->toBeNull($pattern);
        }
    });

    test('reads nothing outside the subset: no PCRE-only syntax, back reference, class name, inline flag or property, no second quantifier, no byte outside printable ASCII, no flag but i', function () {
        foreach (['(*ACCEPT)zz', 'a(*F)', '(*NO_JIT)(*LIMIT_MATCH=1000000)^(a|aa)+$', 'a*+', '^ma++in$', 'a{1}{2}', 'a**', '^*', '|*', '[a&&b]', '[\h]', '[\b]',
            'a{01}', 'é', "a\tb", '(?=a)', '\1', '(a)\1', '((a{99}){99})', '\Qa\E', '[[:alpha:]]', '(?i)a', '\p{L}'] as $pattern) {
            expect(CiPatterns::compile($pattern))->toBeNull($pattern);
        }
        expect(CiPatterns::compile('a', 'x'))->toBeNull();
    });

    test('the samples of a pattern match it, and a text that goes on after them is one more when it matches too', function () {
        $samples = static fn(string $pattern): array => CiPatterns::samples($pattern, (string) CiPatterns::compile($pattern));
        expect($samples('^a'))->toBe(['a', 'a~'])
            ->and($samples('^a$'))->toBe(['a'])
            ->and($samples('^(main|dev)$'))->toBe(['main', 'dev'])
            ->and($samples('^v\d+'))->toContain('v1');
    });

    test('a pattern behind a prefix matches the text after it whole, and its ^ is the start of that text', function () {
        $typed = (string) CiPatterns::prefixed('^main$', 's:');
        expect(preg_match($typed, 's:main'))->toBe(1)
            ->and(preg_match($typed, 'main'))->toBe(0)
            ->and(preg_match($typed, 's:xmain'))->toBe(0)
            ->and(preg_match((string) CiPatterns::prefixed('(^a|b)c', 's:'), 's:ac'))->toBe(1)
            ->and(preg_match((string) CiPatterns::prefixed('[^a]c', 's:'), 's:bc'))->toBe(1)
            ->and(preg_match((string) CiPatterns::prefixed('v', 's:'), 's:v0'))->toBe(0)
            ->and(CiPatterns::prefixed('(?=a)', 's:'))->toBeNull();
    });
});

describe('the patterns RE2 does not compile (Re2Syntax)', function () {
    test('accepts what RE2 accepts', function () {
        foreach (['abc', '^main$', 'a*?', 'a{2,3}?', '(?i)abc', '(?i:abc)', '(?P<n>a)', '(?<n>a)', '\d+', '[^\]a]', '[]a]', '\_', '\Q(*\E', '\x41', '\x{263a}', '\012', '\0',
            '[[:alpha:]]', '[[:^digit:]]', '\pL', '\p{Greek}', '\p{^L}', 'a{1000}', '(a{10}){100}', 'a{,3}', '{', 'x{01}', '^*', '\b*', '(a|)', '[\d-z]', '\A\z', '\C',
            '(?-i)a', '[a-b-c]', '[a&&b]', 'é+', '(a+)+', '\Qab'] as $pattern) {
            expect(Re2Syntax::rejects($pattern))->toBeFalse($pattern);
        }
    });

    test('rejects every construct RE2 marks NOT SUPPORTED, and its parse errors', function () {
        foreach (['(*ACCEPT)', '(*FAIL)', '(*UTF)main', '(*NO_JIT)(*LIMIT_MATCH=1000000)^(a|aa)+$', 'a*+', 'a++', 'a?+', 'a{2}+', 'a{2}{3}', 'a**', 'a*??', '*a', 'a|*b',
            '(?=a)', '(?!a)', '(?<=a)', '(?<!a)', '(?>a)', '(?(1)a|b)', '(?#c)', '(?|a)', '(?R)', '(?1)', '(?+1)', '(?-1)', '(?&n)', '(?P=n)', '(?P>n)', '(?C1)',
            "(?'n'a)", '\1', '(a)\1', '\8', '\g1', '\g{1}', '\k<n>', '\K', '\Z', '\G', '\R', '\X', '\h', '\V', '\e', '\cK', '\N{U+41}', '\lx', '\Ux', '\E', '[\b]',
            '[a-\d]', '[z-a]', '[[:foo:]]', '[abc', '(a', 'a)', '\\', 'a{1001}', 'a{3,2}', '(a{100}){11}', '\p{Cn}', '\p{LC}', '\p{L&}', '\pX', '(?<n>a)(?<n>b)',
            '(?i-)', '(?-)', '(?x)a', '\x{110000}', "\xff", '^(?!master).+@'] as $pattern) {
            expect(Re2Syntax::rejects($pattern))->toBeTrue($pattern);
        }
        expect(Re2Syntax::rejects('\C', true))->toBeTrue();
    });
});

describe('where GitLab and CircleCI compile a pattern (CiRe2)', function () {
    test('finds the patterns of a GitLab expression as GitLab lexes it', function () {
        expect(CiRe2::expressionRefused('$X =~ /^(?!a)/'))->toBeTrue()
            ->and(CiRe2::expressionRefused('$X == "/(?!a)/"'))->toBeFalse()
            ->and(CiRe2::expressionRefused('$X =~ /^feature\/[a-z]+$/i && $Y =~ /a(*F)/'))->toBeTrue()
            ->and(CiRe2::expressionRefused('$X =~ /^feature\/[a-z]+$/i'))->toBeFalse()
            ->and(CiRe2::expressionRefused('$X =~ /a/ || $Y'))->toBeFalse();
    });

    test('finds a GitLab ref, variables expression or coverage that RE2 does not compile, and follows a reference', function () {
        $none = static fn(): mixed => null;
        $budget = new CiBudget();
        expect(CiRe2::gitlabJob(['except' => ['/^(?!master).+@/']], $none, $budget))->toBe('except')
            ->and(CiRe2::gitlabJob(['only' => ['main', '/^release-.*/']], $none, $budget))->toBeNull()
            ->and(CiRe2::gitlabJob(['only' => ['variables' => ['$X =~ /a++/']]], $none, $budget))->toBe('only')
            ->and(CiRe2::gitlabJob(['coverage' => '/Lines:\s*(?=\d)(\d+)%/'], $none, $budget))->toBe('coverage')
            ->and(CiRe2::gitlabJob(['coverage' => '/Lines:\s*(\d+)%/'], $none, $budget))->toBeNull()
            ->and(CiRe2::gitlabRoot(['workflow' => ['rules' => [['if' => '$X =~ /\K/']]]], $none, $budget))->toBe('workflow: rules:')
            ->and(CiRe2::gitlabRoot(['include' => [['local' => 'x.yml', 'rules' => [['if' => '$X =~ /(?>a)/']]]]], $none, $budget))->toBe('include: rules:');
    });

    test('finds a CircleCI matches: pattern or /…/ filter that RE2/J does not compile', function () {
        $budget = new CiBudget();
        expect(CiRe2::circleci(['workflows' => ['w' => ['when' => ['matches' => ['pattern' => '(*ACCEPT)', 'value' => 'x']]]]], $budget))->toBeTrue()
            ->and(CiRe2::circleci(['w' => ['jobs' => [['t' => ['filters' => ['tags' => ['only' => '/^v(?=\d)/']]]]]]], $budget))->toBeTrue()
            ->and(CiRe2::circleci(['w' => ['jobs' => [['t' => ['filters' => ['branches' => ['ignore' => ['main', '/^release-.*/']]]]]]]], $budget))->toBeFalse()
            ->and(CiRe2::circleci(['when' => ['matches' => ['pattern' => '^v\++$', 'value' => 'x']]], $budget))->toBeTrue();
    });
});

describe('an except: ref that RE2 does not compile refuses the GitLab file (rollun-lc/rollun-datahandler)', function () {
    $file = static fn(string $except): string => "image: php:7.1\nstages:\n- build\n- test\n- analyse\n- deploy\nphpunit:\n  stage: test\n"
        . "  script: vendor/bin/phpunit --configuration phpunit.xml\nphpcs:\n  stage: analyse\n  script: vendor/bin/phpcs .\nmkdocs:build:\n"
        . "  image: python:2.7\n  stage: build\n  script: mkdocs build\n  only:\n  - tags\n  except:\n  - {$except}\n";

    test('reads lint-script and test-script as configured when the except: ref is a lookahead', function () use ($file) {
        $files = ['.gitlab-ci.yml' => $file('/^(?!master).+@/')];
        expect(Levels::of($files, 'lint-script'))->toBe('configured')
            ->and(Levels::of($files, 'test-script'))->toBe('configured');
    });

    test('keeps both wired when the except: ref is one RE2 compiles', function () use ($file) {
        $files = ['.gitlab-ci.yml' => $file('/^master.+@/')];
        expect(Levels::of($files, 'lint-script'))->toBe('structurally-wired')
            ->and(Levels::of($files, 'test-script'))->toBe('structurally-wired');
    });
});
