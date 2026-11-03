<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

use PhpToken;

/**
 * Pest architecture tests in a test file (no upstream file; the Pest arch entry of {@see ToolCatalog}).
 *
 * A Pest arch test is a call of Pest's `arch()` function. {@see self::read()} counts the live calls (in code, not in a comment
 * or a string; not a method or a declaration named `arch`) and the ones it credits: a call that is a statement at the top
 * level of a file every top-level statement of which is `declare`, `namespace`, `use`, `const`, a function or class-like
 * declaration, or a call of `arch`, `test`, `it`, `describe`, `dataset`, `covers` or `mutates`; whose chained methods are
 * expectations (`to…`, `not`, `each`, `and`, `expect`, `preset` and its presets, `ignoring`, the class selectors) or labels
 * (`group`, `note`, `issue`, …), never `skip`, `todo`, `only`, `throws`, `with` or anything else; whose own arguments and
 * chain hold no `return` and no name with `skip`, `incomplete` or `todo` in it (`markTestSkipped`, `SkippedWithMessageException`,
 * `markTestIncomplete`); and which has a closure or an `expect` / `preset` to check. In a file that declares a namespace, an
 * unqualified `arch(` may call a function of that namespace (PHP looks there first): it is credited only when the file
 * imports `function Pest\arch`, and `\arch(` always is. A file with `->only(`, a method called by a name that is not read
 * (`->{…}`, `->$name`) or `exit` anywhere, or a `beforeEach`, `uses`, `pest()` or any other statement at the top level
 * (which may skip, filter or end its tests), credits none. The bodies of the closures are otherwise not read, as the rule
 * classes of PHPat and the layers of deptrac are not: `structurally-wired` says a run executes the arch tests, never that
 * they check anything in particular.
 *
 * {@see self::loadedProblem()} reads a file every run loads ({@see PestBoot}: `tests/Pest.php`, the helpers, the
 * expectations and the datasets): such a name or an `only` in it, an `exit`, or a method called by a name that is not read
 * credits no file. What a `TestCase` class, an extension, the `bootstrap` file or another test file does (another file's
 * `->only()` filters a run without `--ci`, its `exit` ends the run) is not read.
 */
final class PestArch
{
    /**
     * Where real projects keep Pest arch tests, most frequent first (a public code search, 2026-11-27: the paths of the files
     * that call `arch(`; `docs/parity/safeguards.md`).
     */
    public const PATHS = [
        'tests/ArchTest.php', 'tests/Unit/ArchTest.php', 'tests/Arch/ArchTest.php', 'tests/Feature/ArchTest.php',
        'tests/ArchitectureTest.php', 'tests/Architecture/ArchTest.php', 'tests/Architecture/ArchitectureTest.php',
        'tests/Arch.php', 'tests/Unit/ArchitectureTest.php', 'tests/Feature/ArchitectureTest.php', 'tests/Arch/ArchitectureTest.php',
    ];
    /** The largest file whose tokens are read (real arch files are a few KB; 64 KiB is about 9 MB of tokens). */
    public const MAX_BYTES = 65536;
    /** A cheap first look: no `arch(` anywhere, no Pest arch file. */
    public const CALL_RE = '~(?<![\w>:$])\\\\?arch\s*\(~i';

    private const TOP_CALLS = ['arch', 'test', 'it', 'describe', 'dataset', 'covers', 'mutates'];
    /** A name that may skip, defer or filter a test: `skip…`, `markTestSkipped`, `SkippedWithMessageException`, `markTestIncomplete`, `todo`, `only`. */
    private const SKIP_RE = '~skip|incomplete|todo|^only$~i';
    private const NAMES = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE];
    /** What may end the run or bring in code that is not read (`exit`, `die`, an include). */
    private const UNREAD = [T_EXIT, T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE, T_EVAL];
    private const CHAIN = [
        'expect', 'not', 'each', 'and', 'preset', 'php', 'security', 'laravel', 'strict', 'relaxed', 'custom', 'ignoring',
        'ignoringglobalfunctions', 'classes', 'interfaces', 'traits', 'enums', 'extending', 'implementing', 'group', 'note',
        'issue', 'ticket', 'pr', 'pullrequest', 'assignee', 'coversclass', 'coversfunction', 'coversnothing',
    ];
    private const DECLARATIONS = [T_FUNCTION, T_CLASS, T_FINAL, T_ABSTRACT, T_READONLY, T_INTERFACE, T_TRAIT, T_ENUM, T_ATTRIBUTE];
    private const OPENERS = ['(', '[', '{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES, T_ATTRIBUTE];

    /**
     * The live `arch()` calls of a PHP text, the ones credited as tests that run, and why none is credited (`null` when one is).
     *
     * @return array{calls: int, credited: int, why: string|null}
     */
    public static function read(string $text): array
    {
        $tokens = self::code($text);
        $calls = self::calls($tokens);
        if ($calls === 0) {
            return ['calls' => 0, 'credited' => 0, 'why' => null];
        }
        $statements = self::statements($tokens);
        if (is_string($statements)) {
            return ['calls' => $calls, 'credited' => 0, 'why' => $statements];
        }
        $scoped = self::scoped($tokens, $statements);
        $credited = 0;
        $why = 'no arch() call at the top level is read as one that runs';
        foreach ($statements as [$start, $end]) {
            if (self::isArchCall($tokens, $start)) {
                $problem = self::callProblem($tokens, $start, $end, $scoped);
                $credited += $problem === null ? 1 : 0;
                $why = $problem ?? $why;
            }
        }

        return ['calls' => $calls, 'credited' => $credited, 'why' => $credited > 0 ? null : $why];
    }

    /**
     * Why a file that every run loads ({@see PestBoot}) keeps any arch file from being credited, as a clause after its path,
     * or `null`: a name that may skip, defer or filter a test, an `exit`, an include or `eval`, or a method called by a name
     * that is not read.
     */
    public static function loadedProblem(string $text): ?string
    {
        $tokens = self::code($text);
        foreach ($tokens as $at => $token) {
            if ($token->is(self::UNREAD) || self::skips($token)) {
                return "has '{$token->text}', which may skip, filter or end the tests";
            }
            if (self::isDynamicCall($tokens, $at)) {
                return "calls a method by a name that is not read ('{$token->text}{$tokens[$at + 1]->text}')";
            }
        }

        return null;
    }

    /**
     * The tokens of a PHP text that are not whitespace or comments.
     *
     * @return list<PhpToken>
     */
    private static function code(string $text): array
    {
        return array_values(array_filter(PhpToken::tokenize($text), static fn(PhpToken $token): bool => !$token->isIgnorable()));
    }

    /**
     * `->{…}` or `->$name` at `$at` (or `?->`): a method or property whose name is a value, which may be `only` or `skip`.
     *
     * @param list<PhpToken> $tokens
     */
    private static function isDynamicCall(array $tokens, int $at): bool
    {
        $next = $tokens[$at + 1] ?? null;

        return $next !== null && $tokens[$at]->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR]) && $next->is(['{', '$', T_VARIABLE]);
    }

    /**
     * Whether the file declares a namespace and does not import Pest's `arch`: there an unqualified `arch(` calls the
     * namespace's own `arch` when one is defined anywhere (a composer `files` autoload, a helper), not Pest's.
     *
     * @param list<PhpToken> $tokens
     * @param list<array{int, int}> $statements
     */
    private static function scoped(array $tokens, array $statements): bool
    {
        $namespaced = false;
        $imported = false;
        foreach ($statements as [$start]) {
            $namespaced = $namespaced || $tokens[$start]->is(T_NAMESPACE);
            $imported = $imported || ($tokens[$start]->is(T_USE) && self::archImport($tokens, $start) === 'pest');
        }

        return $namespaced && !$imported;
    }

    /**
     * Why the top-level `arch(…)…;` statement `[$start, $end]` is not credited, or `null` when it is: an unqualified call in
     * a `$scoped` file ({@see self::scoped()}), or what {@see self::archProblem()} finds.
     *
     * @param list<PhpToken> $tokens
     */
    private static function callProblem(array $tokens, int $start, int $end, bool $scoped): ?string
    {
        if ($scoped && $tokens[$start]->is(T_STRING)) {
            return 'an unqualified arch() call in a namespace may call a function of that namespace (use function Pest\\arch, or call \\arch())';
        }

        return self::archProblem($tokens, $start, $end);
    }

    /** Whether `$token` is a name that may skip, defer or filter a test ({@see self::SKIP_RE}). */
    private static function skips(PhpToken $token): bool
    {
        return $token->is(self::NAMES) && preg_match(self::SKIP_RE, $token->text) === 1;
    }

    /** @param list<PhpToken> $tokens */
    private static function calls(array $tokens): int
    {
        $calls = 0;
        foreach ($tokens as $at => $token) {
            $calls += self::isArchCall($tokens, $at) ? 1 : 0;
        }

        return $calls;
    }

    /**
     * A call of the global `arch()` at `$at`: `arch(` or `\arch(`, not `->arch(`, `::arch(`, `function arch(` or `new arch(`.
     *
     * @param list<PhpToken> $tokens
     */
    private static function isArchCall(array $tokens, int $at): bool
    {
        $token = $tokens[$at];
        $name = $token->is(T_NAME_FULLY_QUALIFIED) ? substr($token->text, 1) : ($token->is(T_STRING) ? $token->text : '');
        $before = $tokens[$at - 1] ?? null;

        return strtolower($name) === 'arch'
            && ($tokens[$at + 1] ?? null)?->text === '('
            && ($before === null || !$before->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW, T_CONST]));
    }

    /**
     * The `[first, last]` token indexes of each top-level statement, or why the file is not read: a statement outside the
     * forms of the class docblock, a function or class it declares that holds a name that may skip a test (an arch closure
     * may call it), what {@see self::fileProblem()} finds, or brackets that do not balance.
     *
     * @param list<PhpToken> $tokens
     * @return list<array{int, int}>|string
     */
    private static function statements(array $tokens): array|string
    {
        $statements = [];
        $at = 0;
        while ($at < count($tokens)) {
            $problem = self::topLevelProblem($tokens, $at);
            $end = $problem === null ? self::statementEnd($tokens, $at) : null;
            if ($end === null) {
                return $problem ?? 'its brackets do not balance';
            }
            $skip = self::isDeclaration($tokens, $at) ? self::skipIn($tokens, $at, $end) : null;
            if ($skip !== null) {
                return "a function or class it declares holds '{$skip}', which may skip a test";
            }
            $statements[] = [$at, $end];
            $at = $end + 1;
        }

        return self::fileProblem($tokens) ?? $statements;
    }

    /**
     * Why a file credits nothing whatever its statements: an `exit`, an include or `eval` anywhere (it may end the run or
     * bring in code that is not read), a `->only(` (it filters the run to the `only` tests), or a method called by a name
     * that is not read (`->{'only'}()`).
     *
     * @param list<PhpToken> $tokens
     */
    private static function fileProblem(array $tokens): ?string
    {
        foreach ($tokens as $at => $token) {
            if ($token->is(self::UNREAD)) {
                return "it has '{$token->text}', which may end the run or bring in code that is not read";
            }
            if ($token->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR]) && strtolower($tokens[$at + 1]->text ?? '') === 'only') {
                return 'it calls ->only(), which filters the run';
            }
            if (self::isDynamicCall($tokens, $at)) {
                return "it calls a method by a name that is not read ('{$token->text}{$tokens[$at + 1]->text}'), which may filter or skip the tests";
            }
        }

        return null;
    }

    /**
     * The first name in `[$from, $to]` that may skip, defer or filter a test, or `null`.
     *
     * @param list<PhpToken> $tokens
     */
    private static function skipIn(array $tokens, int $from, int $to): ?string
    {
        for ($i = $from; $i <= $to; $i++) {
            if (self::skips($tokens[$i])) {
                return $tokens[$i]->text;
            }
        }

        return null;
    }

    /**
     * Why the top-level statement at `$at` is outside the forms read, or `null`.
     *
     * @param list<PhpToken> $tokens
     */
    private static function topLevelProblem(array $tokens, int $at): ?string
    {
        $first = $tokens[$at];
        if (!self::isKnownStatement($tokens, $at)) {
            return "its top-level statement '{$first->text}' may skip, filter or end its tests";
        }
        if ($first->is(T_DECLARE) && self::isDeclareBlock($tokens, $at)) {
            return 'it has a declare block';
        }

        return $first->is(T_USE) && self::archImport($tokens, $at) === 'other' ? 'it imports a function named arch' : null;
    }

    /**
     * A top-level statement of the forms read: `declare`, `namespace`, `use`, `const`, a declaration, or a call of
     * {@see self::TOP_CALLS}.
     *
     * @param list<PhpToken> $tokens
     */
    private static function isKnownStatement(array $tokens, int $at): bool
    {
        $first = $tokens[$at];
        $call = $first->is([T_STRING, T_NAME_FULLY_QUALIFIED]) && ($tokens[$at + 1] ?? null)?->text === '('
            && in_array(strtolower(ltrim($first->text, '\\')), self::TOP_CALLS, true);

        return $call || $first->is([T_DECLARE, T_NAMESPACE, T_USE, T_CONST]) || self::isDeclaration($tokens, $at);
    }

    /**
     * `declare(…) { … }` at `$at`: its block runs at the top level, where no statement of it is read.
     *
     * @param list<PhpToken> $tokens
     */
    private static function isDeclareBlock(array $tokens, int $at): bool
    {
        $close = self::closing($tokens, $at + 1);

        return $close === null || ($tokens[$close + 1] ?? null)?->text !== ';';
    }

    /**
     * A function or class-like declaration (with modifiers or attributes), not a closure.
     *
     * @param list<PhpToken> $tokens
     */
    private static function isDeclaration(array $tokens, int $at): bool
    {
        return $tokens[$at]->is(self::DECLARATIONS)
            && !($tokens[$at]->is(T_FUNCTION) && (($tokens[$at + 1] ?? null)?->text === '(' || strtolower($tokens[$at + 1]->text ?? '') === 'arch'));
    }

    /**
     * What a `use` statement imports as a function named `arch` (or a group that names one): `'pest'` Pest's own and nothing
     * else (`use function Pest\arch;`, `… as arch;`), `'other'` any other import of that name, or `null` none.
     *
     * @param list<PhpToken> $tokens
     */
    private static function archImport(array $tokens, int $at): ?string
    {
        $words = [];
        for ($i = $at + 1; $i < count($tokens) && $tokens[$i]->text !== ';'; $i++) {
            $words[] = strtolower(ltrim($tokens[$i]->text, '\\'));
        }
        $named = preg_grep('~(?:^|\\\\)arch$~', $words);
        if (!in_array('function', $words, true) || $named === false || $named === []) {
            return null;
        }

        return in_array($words, [['function', 'pest\\arch'], ['function', 'pest\\arch', 'as', 'arch']], true) ? 'pest' : 'other';
    }

    /**
     * The index of the last token of the statement at `$at`: its `;` at depth 0, or for a declaration the `}` that closes
     * it; `null` when the brackets do not balance.
     *
     * @param list<PhpToken> $tokens
     */
    private static function statementEnd(array $tokens, int $at): ?int
    {
        $block = self::isDeclaration($tokens, $at) || $tokens[$at]->is(T_NAMESPACE);
        $depth = 0;
        for ($i = $at, $count = count($tokens); $i < $count; $i++) {
            $token = $tokens[$i];
            $depth += $token->is(self::OPENERS) ? 1 : ($token->is([')', ']', '}']) ? -1 : 0);
            if ($depth < 0) {
                return null;
            }
            if ($depth === 0 && ($token->text === ';' || ($block && $token->text === '}'))) {
                return $i;
            }
        }

        return null;
    }

    /**
     * Why the top-level `arch(…)…;` statement `[$start, $end]` is not credited, or `null` when it is.
     *
     * @param list<PhpToken> $tokens
     */
    private static function archProblem(array $tokens, int $start, int $end): ?string
    {
        $checks = false;
        for ($i = $start + 1; $i < $end; $i++) {
            $token = $tokens[$i];
            if ($token->is(T_RETURN) || self::skips($token)) {
                return "an arch() call holds '{$token->text}', which may skip or end the test";
            }
            $checks = $checks || $token->is([T_FUNCTION, T_FN]) || ($token->is(T_STRING) && in_array(strtolower($token->text), ['expect', 'preset'], true));
        }
        $chain = self::chainProblem($tokens, self::closing($tokens, $start + 1), $end);

        return $chain ?? ($checks ? null : 'an arch() call has no closure, expect() or preset() to check');
    }

    /**
     * Why the method chain after the `)` at `$close` up to the `;` at `$end` is not credited, or `null`.
     *
     * @param list<PhpToken> $tokens
     */
    private static function chainProblem(array $tokens, ?int $close, int $end): ?string
    {
        if ($close === null) {
            return 'an arch() call does not close';
        }
        for ($i = $close + 1; $i < $end; $i++) {
            if (!self::isLink($tokens, $i)) {
                return "an arch() call chains '" . ($tokens[$i + 1]->text ?? $tokens[$i]->text) . "', which is not read as part of a test that runs";
            }
            $i++;
            if (($tokens[$i + 1] ?? null)?->text === '(') {
                $i = self::closing($tokens, $i + 1) ?? $end;
            }
        }

        return null;
    }

    /**
     * Whether `$at` starts a link of a chain that is read: `->` and a name of {@see self::CHAIN} or `to…` (not `todo`).
     *
     * @param list<PhpToken> $tokens
     */
    private static function isLink(array $tokens, int $at): bool
    {
        $name = strtolower($tokens[$at + 1]->text ?? '');

        return $tokens[$at]->is(T_OBJECT_OPERATOR) && ($tokens[$at + 1] ?? null)?->is(T_STRING) === true
            && (in_array($name, self::CHAIN, true) || ($name !== 'todo' && preg_match('~^to[a-z]~', $name) === 1));
    }

    /**
     * The index of the `)` that closes the `(` at `$open`, or `null`.
     *
     * @param list<PhpToken> $tokens
     */
    private static function closing(array $tokens, int $open): ?int
    {
        $depth = 0;
        for ($i = $open, $count = count($tokens); $i < $count; $i++) {
            $depth += $tokens[$i]->is(self::OPENERS) ? 1 : ($tokens[$i]->is([')', ']', '}']) ? -1 : 0);
            if ($depth === 0) {
                return $i;
            }
        }

        return null;
    }
}
