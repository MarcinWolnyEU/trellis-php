<?php

declare(strict_types=1);

namespace Trellis\Syntax;

use Composer\InstalledVersions;
use PhpParser\Error;
use PhpParser\ErrorHandler\Collecting;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitor\ParentConnectingVisitor;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PhpParser\PhpVersion;
use PhpParser\Token;
use Throwable;

/**
 * Port of src/syntax/parse.ts (SPEC §13 "pinned compiler API"; conventions §6.2).
 *
 * The one shared parse of a single source file. Parsing is **syntax-only**
 * (`nikic/php-parser`, `ParserFactory::createForHostVersion()`): no autoloader,
 * no reflection, no `vendor/` — the audit works on trees with uninstalled
 * dependencies (SPEC §8 offline invariant). The parser package is pinned by
 * `composer.lock` and its version plus the targeted PHP version are recorded
 * as the parser identity ({@see self::compilerVersion()}), so every audit
 * states the grammar it parsed with.
 *
 * Parse problems never throw and never abort the file: the parser runs with a
 * `Collecting` error handler, recovers and still produces a (partial) tree,
 * and every problem is surfaced as a located `ParseDiagnostic` so the audit
 * reports `incomplete` with the exact where (SPEC §3.3). An unrecoverable
 * parse yields an empty statement list plus its diagnostic.
 *
 * After parsing, one traversal runs `NameResolver` (resolution errors are
 * not parse diagnostics — upstream reports parser diagnostics only) and
 * `ParentConnectingVisitor` (the peer of `setParentNodes`).
 */
final class Parse
{
    /** Composer package that provides the shared parser. */
    public const PARSER_PACKAGE = 'nikic/php-parser';

    private static ?Parser $parser = null;

    /**
     * Parse `$text` as the file at repo-relative `$path`.
     */
    public static function parseSource(string $path, string $text): ParsedSource
    {
        $parser = self::$parser ??= (new ParserFactory())->createForHostVersion();
        $errors = new Collecting();
        try {
            /** @var list<Node\Stmt> $statements php-parser builds its statement lists by appending */
            $statements = $parser->parse($text, $errors) ?? [];
        } catch (Error $error) {
            $errors->handleError($error);
            $statements = [];
        }
        /** @var list<Token> $tokens the lexer's token list (`Token::tokenize()` plus the appended sentinel) */
        $tokens = $parser->getTokens();

        $traverser = new NodeTraverser(
            new NameResolver(new Collecting(), ['preserveOriginalNames' => true, 'replaceNodes' => true]),
            new ParentConnectingVisitor(),
        );
        try {
            /** @var list<Node\Stmt> $statements */
            $statements = $traverser->traverse($statements);
        } catch (Throwable) {
            // Name resolution is best effort; the tree stays usable unresolved.
        }

        $sourceFile = new SourceFile($path, $text, $statements, $tokens, SourceFile::computeLineStarts($text));
        $diagnostics = [];
        foreach ($errors->getErrors() as $error) {
            $diagnostics[] = self::toDiagnostic($sourceFile, $path, $error);
        }

        return new ParsedSource($sourceFile, $diagnostics);
    }

    /**
     * 1-based `['line', 'column']` position of byte offset `$pos` in `$sourceFile`.
     *
     * @return array{line: int, column: int}
     */
    public static function positionAt(SourceFile $sourceFile, int $pos): array
    {
        return $sourceFile->positionAt($pos);
    }

    /**
     * 1-based contract `Range` covering byte offsets [`$startPos`, `$endPos`).
     *
     * @return array{start: array{line: int, column: int}, end: array{line: int, column: int}}
     */
    public static function rangeAt(SourceFile $sourceFile, int $startPos, int $endPos): array
    {
        return ['start' => $sourceFile->positionAt($startPos), 'end' => $sourceFile->positionAt($endPos)];
    }

    /**
     * Contract `Range` of a whole node: its first token (attributes and
     * modifiers included; leading comments excluded) through the end of its
     * last token — the peer of `rangeAt(sf, node.getStart(), node.getEnd())`.
     *
     * @return array{start: array{line: int, column: int}, end: array{line: int, column: int}}
     */
    public static function nodeRange(SourceFile $sourceFile, Node $node): array
    {
        return self::rangeAt($sourceFile, $node->getStartFilePos(), $node->getEndFilePos() + 1);
    }

    /** The installed `nikic/php-parser` version (`5.9.0`), `unknown` when Composer metadata is absent. */
    public static function parserVersion(): string
    {
        $version = null;
        if (class_exists(InstalledVersions::class) && InstalledVersions::isInstalled(self::PARSER_PACKAGE)) {
            $version = InstalledVersions::getPrettyVersion(self::PARSER_PACKAGE);
        }

        return $version === null ? 'unknown' : ltrim($version, 'vV');
    }

    /** The PHP version the shared parser targets (`major.minor` of the host, e.g. `8.3`). */
    public static function targetPhpVersion(): string
    {
        $id = PhpVersion::getHostVersion()->id;

        return intdiv($id, 10000) . '.' . intdiv($id % 10000, 100);
    }

    /**
     * The parser identity recorded where upstream records `ts.version`:
     * `<php-parser version>+php<target>` (e.g. `5.9.0+php8.3`, SemVer build
     * metadata form).
     */
    public static function compilerVersion(): string
    {
        return self::parserVersion() . '+php' . self::targetPhpVersion();
    }

    /**
     * Convert one php-parser error to a located `ParseDiagnostic`.
     *
     * @return array{path: string, range: array{start: array{line: int, column: int}, end: array{line: int, column: int}}, code: string, message: string}
     */
    private static function toDiagnostic(SourceFile $sourceFile, string $path, Error $error): array
    {
        $attributes = $error->getAttributes();
        if (is_int($attributes['startFilePos'] ?? null) && is_int($attributes['endFilePos'] ?? null)) {
            $start = $attributes['startFilePos'];
            $range = self::rangeAt($sourceFile, $start, max($start, $attributes['endFilePos'] + 1));
        } else {
            $line = max(1, $error->getStartLine());
            $range = ['start' => ['line' => $line, 'column' => 1], 'end' => ['line' => $line, 'column' => 1]];
        }

        return [
            'path' => $path,
            'range' => $range,
            'code' => Types::PARSE_ERROR_CODE,
            'message' => $error->getRawMessage(),
        ];
    }
}
