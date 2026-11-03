<?php

declare(strict_types=1);

namespace Trellis\Metrics;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Identifier;
use PhpParser\Node\IntersectionType;
use PhpParser\Node\Name;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\NullableType;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PhpParser\Node\UnionType;
use Trellis\Syntax\Ast;
use Trellis\Syntax\Parse;
use Trellis\Syntax\SourceFile;

/**
 * Port of src/metrics/graph-imports.ts — AST reference-site extraction for
 * the dependency graph (SPEC §5.4, trellis-d214; conventions §6.5).
 *
 * PHP has no import statements, so the upstream "import site" becomes a
 * **reference site**. {@see self::collectImportSites()} reads sites from the
 * shared parse (the AST after `NameResolver`) — never from text — so
 * **comments, docblocks and string contents cannot forge references**: a
 * commented-out `new Foo`, a `@param Foo` tag, or the string `'App\Foo'`
 * produce no site.
 *
 * Recognized sites (see {@see GraphTypes} for the binding edge rules):
 *
 * - class-like names — kind `class`. **Runtime**: `new`, static call,
 *   static property fetch, class constant fetch (incl. enum cases),
 *   `extends`, `implements`, trait `use` (and trait adaptations).
 *   **Type-only**: parameter/return/property/class-constant types,
 *   `instanceof`, `catch` types, `Foo::class`, attribute names. `self`,
 *   `static` and `parent` are not names to resolve (a parent class is
 *   already its own `extends` site).
 * - function calls — kind `function`; constant fetches — kind `const`; both
 *   runtime. An unqualified name inside a namespace carries the namespaced
 *   candidate as `specifier` and the global name as `fallback` (PHP tries
 *   the namespace first, then the global space). `true`/`false`/`null` are
 *   literals, never sites.
 * - `include`/`require`/`include_once`/`require_once` — kind `include`,
 *   runtime. A literal argument (a string, `__DIR__`, `__FILE__`,
 *   `dirname(__DIR__|__FILE__[, levels])`, optionally followed by `.`
 *   concatenated string literals) carries its evaluated `path`
 *   (`['base' => ?int, 'text' => string]`: `base` null = plain path, `-1` =
 *   the file itself, `n >= 0` = the file's directory `n` levels up; `text`
 *   is concatenated after it). Any other argument yields `specifier: null`
 *   (an unresolved `non-literal-include` edge downstream).
 * - `use` import statements are compile-time aliases that load nothing:
 *   they are not sites — the usages they alias are (already fully qualified
 *   by `NameResolver`). An unused import therefore produces no site.
 *
 * Site shape: `['kind', 'typeOnly', 'specifier', 'range']` plus `fallback`
 * (unqualified function/constant) or `path` (literal include). `specifier`
 * is the fully-qualified symbol without a leading `\`, the literal include
 * path (string value, or the argument's source text when it is built from
 * `__DIR__`-style parts), or `null`. `range` is the name's range, or the
 * include argument's (without the quotes of a plain string literal).
 *
 * Sites are returned in source order (sorted by node position), so the graph
 * is stable regardless of walk strategy. The walk uses an explicit stack, so
 * deeply nested ASTs cannot overflow the call stack.
 *
 * @phpstan-type ImportSite array{kind: string, typeOnly: bool, specifier: ?string, range: array{start: array{line: int, column: int}, end: array{line: int, column: int}}, fallback?: string, path?: array{base: ?int, text: string}}
 */
final class GraphImports
{
    /**
     * Collect every reference site of one parsed file, in source order. Pure:
     * the shared parse is walked, never re-read, never re-parsed.
     *
     * @return list<ImportSite>
     */
    public static function collectImportSites(SourceFile $sourceFile): array
    {
        /** @var list<array{int, ImportSite}> $sites */
        $sites = [];
        $stack = array_reverse($sourceFile->statements);
        while ($stack !== []) {
            $node = array_pop($stack);
            if ($node instanceof Stmt\Use_ || $node instanceof Stmt\GroupUse) {
                continue; // aliases, not references
            }
            foreach (self::sitesOf($sourceFile, $node) as $site) {
                $sites[] = $site;
            }
            $children = Ast::children($node);
            for ($i = count($children) - 1; $i >= 0; $i--) {
                $stack[] = $children[$i][1];
            }
        }
        usort($sites, static fn(array $a, array $b): int => $a[0] <=> $b[0]);

        return array_map(static fn(array $located): array => $located[1], $sites);
    }

    /**
     * Sites contributed by the name-bearing sub-nodes of `$node`: its class
     * references, else its declared type, else its runtime function,
     * constant or include site (no node kind belongs to two of these).
     *
     * @return list<array{int, ImportSite}>
     */
    private static function sitesOf(SourceFile $sf, Node $node): array
    {
        $sites = [];
        $references = self::classReferences($node);
        if ($references !== null) {
            [$names, $typeOnly] = $references;
            foreach ($names as $name) {
                self::classSite($sf, $name, $typeOnly, $sites);
            }

            return $sites;
        }
        $type = self::declaredType($node);
        if ($type !== null) {
            self::typeSites($sf, $type, $sites);

            return $sites;
        }
        self::runtimeSymbolSites($sf, $node, $sites);

        return $sites;
    }

    /**
     * The class-name sub-nodes a reference-bearing node carries, with
     * whether they are type-only; null when `$node` carries none. Each name
     * may still be an expression or a special name, which
     * {@see self::classSite()} skips.
     *
     * @return array{array<mixed>, bool}|null
     */
    private static function classReferences(Node $node): ?array
    {
        if ($node instanceof Expr\New_ || $node instanceof Expr\StaticCall || $node instanceof Expr\StaticPropertyFetch) {
            return [[$node->class], false];
        }
        if ($node instanceof Expr\ClassConstFetch) {
            // `Foo::class` names the class without loading it.
            return [[$node->class], $node->name instanceof Identifier && $node->name->toLowerString() === 'class'];
        }
        if ($node instanceof Expr\Instanceof_) {
            return [[$node->class], true];
        }
        if ($node instanceof Stmt\Catch_) {
            return [$node->types, true];
        }
        if ($node instanceof Node\Attribute) {
            return [[$node->name], true];
        }

        return self::inheritanceReferences($node);
    }

    /**
     * The runtime class names of a declaration's inheritance: `extends` and
     * `implements` of a class-like, the traits of a trait `use` and of its
     * adaptations (`insteadof` included); null for any other node.
     *
     * @return array{array<mixed>, bool}|null
     */
    private static function inheritanceReferences(Node $node): ?array
    {
        if ($node instanceof Stmt\Class_) {
            return [[$node->extends, ...$node->implements], false];
        }
        if ($node instanceof Stmt\Interface_) {
            return [$node->extends, false];
        }
        if ($node instanceof Stmt\Enum_) {
            return [$node->implements, false];
        }
        if ($node instanceof Stmt\TraitUse) {
            return [$node->traits, false];
        }
        if ($node instanceof Stmt\TraitUseAdaptation\Precedence) {
            return [[$node->trait, ...$node->insteadof], false];
        }
        if ($node instanceof Stmt\TraitUseAdaptation) {
            return [[$node->trait], false];
        }

        return null;
    }

    /**
     * The type declaration of a parameter, property or class constant, or a
     * function-like's return type; null when absent or not a typed node.
     */
    private static function declaredType(Node $node): ?Node
    {
        if ($node instanceof Node\Param || $node instanceof Stmt\Property || $node instanceof Stmt\ClassConst) {
            return $node->type;
        }

        return $node instanceof FunctionLike ? $node->getReturnType() : null;
    }

    /**
     * The runtime function-call, constant-fetch (literals `true`/`false`/
     * `null` excluded) or include site of `$node`, if it is one.
     *
     * @param list<array{int, ImportSite}> $sites
     */
    private static function runtimeSymbolSites(SourceFile $sf, Node $node, array &$sites): void
    {
        if ($node instanceof Expr\FuncCall) {
            self::symbolSite($sf, 'function', $node->name, $sites);
        } elseif ($node instanceof Expr\ConstFetch && !in_array($node->name->toLowerString(), ['true', 'false', 'null'], true)) {
            self::symbolSite($sf, 'const', $node->name, $sites);
        } elseif ($node instanceof Expr\Include_) {
            $sites[] = self::includeSite($sf, $node->expr);
        }
    }

    /**
     * A class-like site for a resolved name; special names and dynamic
     * expressions (`new $class`) are not sites.
     *
     * @param list<array{int, ImportSite}> $sites
     */
    private static function classSite(SourceFile $sf, mixed $name, bool $typeOnly, array &$sites): void
    {
        if (!$name instanceof FullyQualified) {
            return; // null, an expression, or self/static/parent (left unresolved by NameResolver)
        }
        $sites[] = [$name->getStartFilePos(), [
            'kind' => 'class',
            'typeOnly' => $typeOnly,
            'specifier' => $name->toString(),
            'range' => Parse::nodeRange($sf, $name),
        ]];
    }

    /**
     * Type-only class sites for every class name inside a type declaration.
     *
     * @param list<array{int, ImportSite}> $sites
     */
    private static function typeSites(SourceFile $sf, ?Node $type, array &$sites): void
    {
        if ($type instanceof NullableType) {
            self::typeSites($sf, $type->type, $sites);
        } elseif ($type instanceof UnionType || $type instanceof IntersectionType) {
            foreach ($type->types as $member) {
                self::typeSites($sf, $member, $sites);
            }
        } elseif ($type instanceof Name) {
            self::classSite($sf, $type, true, $sites);
        }
    }

    /**
     * A runtime function/constant site. A fully-qualified name (also
     * `use function` aliases and every name in global code) is exact; an
     * unqualified name inside a namespace carries its global `fallback`.
     *
     * @param list<array{int, ImportSite}> $sites
     */
    private static function symbolSite(SourceFile $sf, string $kind, mixed $name, array &$sites): void
    {
        if (!$name instanceof Name) {
            return; // dynamic call `$fn()` / `($expr)()`
        }
        $namespaced = $name->getAttribute('namespacedName');
        $site = [
            'kind' => $kind,
            'typeOnly' => false,
            'specifier' => !$name instanceof FullyQualified && $namespaced instanceof Name
                ? $namespaced->toString()
                : $name->toString(),
            'range' => Parse::nodeRange($sf, $name),
        ];
        if (!$name instanceof FullyQualified && $namespaced instanceof Name) {
            $site['fallback'] = $name->toString();
        }
        $sites[] = [$name->getStartFilePos(), $site];
    }

    /**
     * The site of one `include`/`require` expression.
     *
     * @return array{int, ImportSite}
     */
    private static function includeSite(SourceFile $sf, Expr $argument): array
    {
        $path = self::literalPath($argument);
        $quoted = $argument instanceof Scalar\String_
            && in_array($argument->getAttribute('kind'), [Scalar\String_::KIND_SINGLE_QUOTED, Scalar\String_::KIND_DOUBLE_QUOTED], true);
        $start = $argument->getStartFilePos();
        $end = $argument->getEndFilePos() + 1;
        $range = $quoted ? Parse::rangeAt($sf, $start + 1, $end - 1) : Parse::rangeAt($sf, $start, $end);
        $specifier = null;
        if ($path !== null) {
            $specifier = $argument instanceof Scalar\String_ ? $argument->value : substr($sf->text, $start, $end - $start);
        }
        $site = ['kind' => 'include', 'typeOnly' => false, 'specifier' => $specifier, 'range' => $range];
        if ($path !== null) {
            $site['path'] = $path;
        }

        return [$start, $site];
    }

    /**
     * Evaluate a literal include path (see the class docblock), or null.
     *
     * @return array{base: ?int, text: string}|null
     */
    private static function literalPath(Expr $expr): ?array
    {
        if ($expr instanceof Scalar\String_) {
            return ['base' => null, 'text' => $expr->value];
        }
        if ($expr instanceof Scalar\MagicConst\Dir) {
            return ['base' => 0, 'text' => ''];
        }
        if ($expr instanceof Scalar\MagicConst\File) {
            return ['base' => -1, 'text' => ''];
        }
        if ($expr instanceof Expr\BinaryOp\Concat) {
            $left = self::literalPath($expr->left);
            $right = self::literalPath($expr->right);
            if ($left === null || $right === null || $right['base'] !== null) {
                return null;
            }

            return ['base' => $left['base'], 'text' => $left['text'] . $right['text']];
        }
        if ($expr instanceof Expr\FuncCall) {
            return self::dirnamePath($expr);
        }

        return null;
    }

    /**
     * `dirname(__DIR__ | __FILE__ | dirname(…) [, int levels])` as a base, or null.
     *
     * @return array{base: int, text: string}|null
     */
    private static function dirnamePath(Expr\FuncCall $call): ?array
    {
        if (!$call->name instanceof Name || $call->name->toLowerString() !== 'dirname') {
            return null;
        }
        $values = self::plainArgumentValues($call);
        if ($values === null) {
            return null;
        }
        $inner = self::literalPath($values[0]);
        if ($inner === null || $inner['base'] === null || $inner['text'] !== '') {
            return null;
        }
        $levels = self::dirnameLevels($values);

        return $levels === null ? null : ['base' => $inner['base'] + $levels, 'text' => ''];
    }

    /**
     * The values of a `dirname()` call's one or two plain positional
     * arguments (no unpacking, by-reference or named argument), or null.
     *
     * @return non-empty-list<Expr>|null
     */
    private static function plainArgumentValues(Expr\FuncCall $call): ?array
    {
        $args = $call->args;
        if (count($args) < 1 || count($args) > 2) {
            return null;
        }
        $values = [];
        foreach ($args as $arg) {
            if (!$arg instanceof Arg || $arg->unpack || $arg->byRef || $arg->name !== null) {
                return null;
            }
            $values[] = $arg->value;
        }

        return $values;
    }

    /**
     * The `levels` of a `dirname()` call: 1 when omitted, a positive integer
     * literal otherwise; null for any other second argument.
     *
     * @param non-empty-list<Expr> $values
     */
    private static function dirnameLevels(array $values): ?int
    {
        if (!isset($values[1])) {
            return 1;
        }
        $value = $values[1];

        return $value instanceof Scalar\Int_ && $value->value >= 1 ? $value->value : null;
    }
}
