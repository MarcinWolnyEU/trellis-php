<?php

declare(strict_types=1);

namespace Trellis\Contract;

use Trellis\Contract\Schema\ArraySchema;
use Trellis\Contract\Schema\DiscriminatedUnionSchema;
use Trellis\Contract\Schema\EnumSchema;
use Trellis\Contract\Schema\JsRegex;
use Trellis\Contract\Schema\ObjectSchema;
use Trellis\Contract\Schema\RefinementContext;
use Trellis\Contract\Schema\SchemaCache;
use Trellis\Contract\Schema\StringSchema;
use Trellis\Contract\Schema\Z;

/**
 * Port of src/contract/architecture-policy.ts — declarative architecture-policy
 * contract (SPEC §16.1/§16.4).
 *
 * Upstream hands this bounded rule subset to dependency-cruiser; trellis-php
 * hands it to **deptrac** (conventions §6.7), so the request schema is
 * {@see self::deptracProviderRequest()}. The subset itself is unchanged:
 * declared module boundaries, cycle checks and unresolved-reference checks
 * expressed as **data** — never an executable `deptrac.yaml`, never a general
 * policy language. Every rule is one of three closed kinds, every scope
 * selector is a start-anchored regular expression over repo-relative POSIX
 * paths, and evaluation requirements are capped (rule count, pattern length,
 * name length), so a declared policy is always finite, deterministic and
 * cheap to evaluate — and always parsable without executing anything.
 *
 * Rule semantics (declared here; the adapter evaluates them):
 *
 * - `boundary` — a `forbidden` boundary is violated when a module matching
 *   `from` depends on a module matching `to` over the declared edge kinds; an
 *   `allowed` boundary is an explicit exception — a dependency that matches
 *   it is exempt from every `forbidden` boundary (allowed wins). Selectors
 *   are always explicit: there is no implicit "anywhere" selector, and no
 *   layering policy is ever inferred from directory names.
 * - `cycle` — a dependency cycle over the declared edge kinds among the
 *   selected modules. `edges` keeps runtime and type-only cycle policies
 *   distinct: the two cycle flavors are reported separately and never merged
 *   into one penalty.
 * - `unresolved` — a reference that could not be resolved is a violation.
 *
 * **Absence is explicit, never coherence:** `rules` is optional — a request
 * without rules declares *no* architecture claims, no default rules are
 * injected, and zero rules can never be read as a clean architecture.
 *
 * Rejections (all actionable at config-load time — operational exit `1`,
 * SPEC §16.3): unknown rule kinds and unknown keys (strict objects and the
 * closed kind union — a pasted executable tool config or a path to a rule
 * file cannot parse), ambiguous rule sets (duplicate names, duplicate
 * semantics, a `forbidden`/`allowed` pair over identical selectors and edge
 * kinds), and invalid patterns (unanchored, absolute, traversal,
 * uncompileable, over-length).
 */
final class ArchitecturePolicy
{
    /**
     * The edge kinds a declared rule can govern (§16.1): runtime and type-only
     * dependency edges are distinct flavors and stay distinct in every
     * declared policy.
     */
    public const DEPENDENCY_EDGE_KINDS = ['runtime', 'type-only'];

    /** Whether a boundary forbids the declared dependency or allows it as an exception. */
    public const ARCHITECTURE_ALLOWANCES = ['forbidden', 'allowed'];

    /**
     * The declarative subset's version — part of the normalized policy
     * identity. Bumping it is a semantics change: compiled identities then
     * differ even for byte-identical rule sets, so evidence never silently
     * continues across a changed rule vocabulary.
     */
    public const ARCHITECTURE_POLICY_VERSION = 1;

    /**
     * Evaluation bounds: a declared policy is always finite and cheap to
     * evaluate. Rule sets, patterns and names are capped at parse time.
     */
    public const MAX_ARCHITECTURE_RULES = 32;
    public const MAX_ARCHITECTURE_PATTERN_LENGTH = 256;
    public const MAX_ARCHITECTURE_RULE_NAME_LENGTH = 64;

    public static function dependencyEdgeKind(): EnumSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): EnumSchema => Z::enum(self::DEPENDENCY_EDGE_KINDS));
    }

    public static function architectureAllowance(): EnumSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): EnumSchema => Z::enum(self::ARCHITECTURE_ALLOWANCES));
    }

    /**
     * Compile a declared selector pattern (a JS-flavoured regex source) for
     * matching repo-relative paths; `null` when it does not compile. The
     * schema validates with this same compilation, so every accepted pattern
     * compiles.
     */
    public static function compilePattern(string $pattern): ?string
    {
        return JsRegex::compile($pattern);
    }

    /**
     * A scope-selector pattern: a start-anchored regular expression matched
     * against repo-relative POSIX paths (`^src/Domain/`). Unanchored patterns
     * are ambiguous (they match a path at any depth), so the anchor is
     * required; absolute paths and `..` traversal never select anything inside
     * the audited root and are rejected as invalid, not silently dead.
     */
    public static function architecturePathPattern(): StringSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): StringSchema => Z::string()
            ->min(2)
            ->max(self::MAX_ARCHITECTURE_PATTERN_LENGTH)
            ->superRefine(static function (string $pattern, RefinementContext $ctx): void {
                if (!str_starts_with($pattern, '^')) {
                    $ctx->addIssue(
                        "must be a start-anchored pattern (begin with '^') — unanchored selectors are ambiguous",
                    );
                }
                if (str_starts_with($pattern, '^/')) {
                    $ctx->addIssue('must match repo-relative POSIX paths, not absolute paths');
                }
                if (str_contains($pattern, '..')) {
                    $ctx->addIssue("must not contain '..' — selectors stay inside the audited root");
                }
                if (self::compilePattern($pattern) === null) {
                    $ctx->addIssue('must be a valid regular expression');
                }
            }));
    }

    /**
     * A scope selector: exactly one key — the path pattern. A strict object so
     * unknown selector vocabulary (deptrac's collectors, dependency-cruiser's
     * `orphan`, `circular`, `reachable`, …) is rejected actionably instead of
     * being reinterpreted.
     */
    public static function architectureScopeSelector(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([
            'path' => self::architecturePathPattern(),
        ]));
    }

    /** Rule names: kebab-case identifiers, unique within one policy (validated below). */
    private static function architectureRuleName(): StringSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): StringSchema => Z::string()
            ->regex('^[a-z][a-z0-9-]*$', 'must be a kebab-case identifier')
            ->max(self::MAX_ARCHITECTURE_RULE_NAME_LENGTH));
    }

    /**
     * The edge kinds one rule governs: explicit (never defaulted — a rule that
     * governs nothing is not declarable), unique and sorted so one declared
     * policy always has one canonical form.
     */
    public static function architectureEdgeKinds(): ArraySchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ArraySchema => Z::array(self::dependencyEdgeKind())
            ->min(1)
            ->superRefine(static function (array $edges, RefinementContext $ctx): void {
                /** @var list<string> $edges the parsed array schema's output */
                if (!Primitives::isSortedUnique($edges)) {
                    $ctx->addIssue(
                        'edge kinds must be unique and sorted (e.g. [runtime] or [runtime, type-only]) — one rule, one canonical edge set',
                    );
                }
            }));
    }

    /**
     * A declared boundary: an explicit `from`/`to` scope-selector pair and the
     * edge kinds it governs. `forbidden` names a violation; `allowed` is an
     * explicit exception that exempts a matching dependency from every
     * `forbidden` boundary.
     */
    public static function architectureBoundaryRule(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([
            'kind' => Z::literal('boundary'),
            'name' => self::architectureRuleName(),
            'allowance' => self::architectureAllowance(),
            'edges' => self::architectureEdgeKinds(),
            'from' => self::architectureScopeSelector(),
            'to' => self::architectureScopeSelector(),
        ]));
    }

    /**
     * A declared cycle check over the named edge kinds. `edges` is what
     * distinguishes a type-only cycle policy from a runtime one — the two are
     * separate rules with separate identities, never one merged penalty.
     */
    public static function architectureCycleRule(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([
            'kind' => Z::literal('cycle'),
            'name' => self::architectureRuleName(),
            'edges' => self::architectureEdgeKinds(),
        ]));
    }

    /** A declared unresolved-reference check: an unresolvable reference is a violation. */
    public static function architectureUnresolvedRule(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([
            'kind' => Z::literal('unresolved'),
            'name' => self::architectureRuleName(),
        ]));
    }

    /** One declared rule — a closed union: boundary, cycle, or unresolved. */
    public static function architectureRule(): DiscriminatedUnionSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): DiscriminatedUnionSchema => Z::discriminatedUnion('kind', [
            self::architectureBoundaryRule(),
            self::architectureCycleRule(),
            self::architectureUnresolvedRule(),
        ]));
    }

    /**
     * The canonical semantics of one rule — the duplicate/ambiguity comparison key.
     *
     * @param array<string, mixed> $rule
     */
    private static function ruleSemanticsKey(array $rule): string
    {
        return match ($rule['kind']) {
            'boundary' => implode('|', [
                'boundary',
                $rule['allowance'],
                implode('+', $rule['edges']),
                $rule['from']['path'],
                $rule['to']['path'],
            ]),
            'cycle' => implode('|', ['cycle', implode('+', $rule['edges'])]),
            default => 'unresolved',
        };
    }

    /**
     * A deptrac provider request (upstream: the dependency-cruiser request): the
     * declared architecture policy, inline. `rules` is optional — an absent (or
     * empty) rule set is valid configuration that declares **no** architecture
     * claims (absence is never coherence, and nothing is inferred from
     * directory names).
     *
     * Cross-rule ambiguity is rejected here: duplicate names, duplicate rule
     * semantics under different names, and a `forbidden`/`allowed` pair over
     * identical selectors and edge kinds (a direct contradiction).
     */
    public static function deptracProviderRequest(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([
            'rules' => Z::array(self::architectureRule())->max(self::MAX_ARCHITECTURE_RULES)->optional(),
        ])->superRefine(static function (array $request, RefinementContext $ctx): void {
            $nameIndex = [];
            $semanticsName = [];
            $selectorAllowance = [];
            foreach ($request['rules'] ?? [] as $index => $rule) {
                $name = $rule['name'];
                if (isset($nameIndex[$name])) {
                    $ctx->addIssue(
                        "rule name \"{$name}\" is declared twice (rules {$nameIndex[$name]} and {$index}) — rule names must be unique",
                        ['rules', $index, 'name'],
                    );
                } else {
                    $nameIndex[$name] = $index;
                }
                $semantics = self::ruleSemanticsKey($rule);
                if (isset($semanticsName[$semantics])) {
                    $ctx->addIssue(
                        "rule \"{$name}\" repeats the semantics of \"{$semanticsName[$semantics]}\" — declare one rule per check",
                        ['rules', $index],
                    );
                } else {
                    $semanticsName[$semantics] = $name;
                }
                if ($rule['kind'] === 'boundary') {
                    $selectorKey = implode('|', [$rule['from']['path'], $rule['to']['path'], implode('+', $rule['edges'])]);
                    $otherAllowance = $selectorAllowance[$selectorKey] ?? null;
                    if ($otherAllowance !== null && $otherAllowance !== $rule['allowance']) {
                        $ctx->addIssue(
                            "rules over the same selectors and edge kinds cannot be both forbidden and allowed — \"{$name}\" contradicts an existing boundary",
                            ['rules', $index, 'allowance'],
                        );
                    } elseif ($otherAllowance === null) {
                        $selectorAllowance[$selectorKey] = $rule['allowance'];
                    }
                }
            }
        }));
    }
}
