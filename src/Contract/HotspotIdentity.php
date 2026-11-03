<?php

declare(strict_types=1);

namespace Trellis\Contract;

use Trellis\Contract\Schema\DiscriminatedUnionSchema;
use Trellis\Contract\Schema\EnumSchema;
use Trellis\Contract\Schema\ObjectSchema;
use Trellis\Contract\Schema\SchemaCache;
use Trellis\Contract\Schema\Z;

/**
 * Port of src/contract/hotspot-identity.ts — scoped native function identity
 * v1 (SPEC §6.2; docs/hotspot-identity.md).
 *
 * The vocabulary is upstream's, unchanged. PHP forms map onto it as fixed in
 * the porting conventions (§6.2): named function → `function-declaration`,
 * closure → `function-expression`, `fn` → `arrow-function`, method →
 * `method`, `__construct` → `constructor`, property hooks →
 * `get-accessor`/`set-accessor`; namespaces → `namespace` scopes,
 * class/interface/trait/enum → `class` scopes. The `object` scope kind has no
 * PHP producer but stays readable.
 */
final class HotspotIdentity
{
    public const HOTSPOT_IDENTITY_VERSION = '1.0.0';

    public const FUNCTION_KINDS = [
        'function-declaration',
        'function-expression',
        'arrow-function',
        'method',
        'constructor',
        'get-accessor',
        'set-accessor',
    ];

    /** Scope kinds: the named containers plus every function kind. */
    public const SCOPE_KINDS = ['class', 'object', 'namespace', ...self::FUNCTION_KINDS];

    public const MEMBER_KINDS = ['none', 'static', 'instance'];

    public const AMBIGUITY_REASONS = ['anonymous', 'computed-name', 'unnamed-scope', 'block-scope', 'duplicate'];

    public static function identityFunctionKind(): EnumSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): EnumSchema => Z::enum(self::FUNCTION_KINDS));
    }

    /** Named ancestry only; unnamed/block ancestry makes the whole identity ambiguous. */
    public static function identityScope(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([
            'kind' => Z::enum(['class', 'object', 'namespace', ...self::identityFunctionKind()->options()]),
            'name' => Z::string()->min(1),
            'member' => Z::enum(self::MEMBER_KINDS),
        ]));
    }

    public static function hotspotIdentity(): DiscriminatedUnionSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): DiscriminatedUnionSchema => Z::discriminatedUnion('state', [
            Z::strictObject([
                'version' => Z::literal(self::HOTSPOT_IDENTITY_VERSION),
                'state' => Z::literal('identified'),
                'sourceSet' => Z::enum(Coverage::SOURCE_SETS),
                'scopes' => Z::array(self::identityScope()),
                'function' => Z::strictObject([
                    'kind' => self::identityFunctionKind(),
                    'name' => Z::string()->min(1),
                    'member' => Z::enum(self::MEMBER_KINDS),
                ]),
            ]),
            Z::strictObject([
                'version' => Z::literal(self::HOTSPOT_IDENTITY_VERSION),
                'state' => Z::literal('ambiguous'),
                'reason' => Z::enum(self::AMBIGUITY_REASONS),
            ]),
        ]));
    }
}
