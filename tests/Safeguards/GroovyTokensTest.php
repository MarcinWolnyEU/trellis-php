<?php

declare(strict_types=1);

use Trellis\Safeguards\GroovyTokens;
use Trellis\Tests\Safeguards\Support\Levels;

// The tokens of a Jenkinsfile: identifiers, punctuation and string literals with their lines, and a backslash that ends a line of a
// string.
// No upstream test: GroovyTokens has no upstream file.

/**
 * @return list<string> "type:text@line"
 */
function groovyRows(string $text): array
{
    return array_map(
        static fn(array $t): string => "{$t['type']}:{$t['text']}@{$t['line']}",
        GroovyTokens::tokenize($text),
    );
}

describe('tokenize', function () {
    test('splits identifiers, punctuation and string literals with their lines', function () {
        expect(groovyRows("sh 'a'\nstage('x') {\n}\n"))->toBe([
            'ident:sh@1', 'string:a@1', 'ident:stage@2', 'punct:(@2', 'string:x@2', 'punct:)@2', 'punct:{@2', 'punct:}@3',
        ]);
    });

    test('skips line comments and block comments while counting their lines', function () {
        expect(groovyRows("// sh 'no'\n/* sh 'no'\n still */ sh 'yes'\n"))->toBe(['ident:sh@3', 'string:yes@3']);
    });

    test('decodes escaped quotes and keeps interpolations as raw text', function () {
        expect(groovyRows("sh 'it\\'s' \"say \\\"hi\\\" \${env.A ?: \"b\"}\""))
            ->toBe(['ident:sh@1', "string:it's@1", 'string:say "hi" ${env.A ?: "b"}@1']);
    });

    test('reads triple-quoted strings across lines and moves the line counter past them', function () {
        $tokens = GroovyTokens::tokenize("sh '''\n  a\n  b\n'''\nnext\n");
        expect($tokens[1]['text'])->toBe("\n  a\n  b\n")
            ->and($tokens[1]['triple'])->toBeTrue()
            ->and($tokens[1]['line'])->toBe(1)
            ->and($tokens[1]['endLine'])->toBe(4)
            ->and($tokens[2]['line'])->toBe(5);
    });

    test('marks the first token on each line', function () {
        $first = array_map(
            static fn(array $t): bool => $t['first'],
            GroovyTokens::tokenize("pipeline {\n  agent any\n}\n"),
        );
        expect($first)->toBe([true, false, true, false, true]);
    });

    test('ends an unterminated string at its line and an unterminated comment at the end', function () {
        expect(groovyRows("sh 'open\nnext /* never closed"))->toBe(['ident:sh@1', 'string:open@1', 'ident:next@2']);
    });

    test('treats a dollar sign as part of an identifier', function () {
        expect(groovyRows('$sh'))->toBe(['ident:$sh@1']);
    });
});

describe('tokenize: a backslash at the end of a line in a string joins the lines', function () {
    $string = static fn(string $literal): string => implode('|', array_map(static fn(array $t): string => $t['type'] === 'string' ? $t['text'] : '', GroovyTokens::tokenize("sh {$literal}\n")));

    test('drops the backslash and the line break of a triple-quoted string, not an escaped backslash or a newline escape', function () use ($string) {
        $b = chr(92);
        expect($string("'''a {$b}\nb'''"))->toBe('|a b')
            ->and($string("\"\"\"a {$b}\nb\"\"\""))->toBe('|a b')
            ->and($string("'''a {$b}\r\nb'''"))->toBe('|a b')
            ->and($string("'''a {$b}{$b}\nb'''"))->toBe("|a {$b}\nb")
            ->and($string("'''a {$b}n b'''"))->toBe("|a \n b");
    });

    test('reads the continued command of a Jenkins sh step as one command', function () {
        $jenkins = static fn(string $body): string => Levels::ofFile('Jenkinsfile', "pipeline {\n  agent any\n  stages {\n    stage('t') {\n      steps {\n        sh '''\n{$body}\n'''\n      }\n    }\n  }\n}\n");
        expect($jenkins("vendor/bin/phpstan analyse \\\n  src || true"))->toBe('configured')
            ->and($jenkins("vendor/bin/phpstan analyse \\\n  src"))->toBe('structurally-wired')
            ->and($jenkins("vendor/bin/phpstan analyse \\\n  --level=5 \\\n  src"))->toBe('structurally-wired');
    });
});
