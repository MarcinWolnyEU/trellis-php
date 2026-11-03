<?php

declare(strict_types=1);

namespace Trellis\Contract\Schema;

use Closure;

/**
 * Memoizes contract schemas (upstream builds each zod schema once, at module
 * load). Schemas are immutable, so one shared instance per contract method is
 * safe: `return SchemaCache::get(__METHOD__, static fn () => Z::…);`.
 */
final class SchemaCache
{
    /** @var array<string, Schema> */
    private static array $schemas = [];

    /**
     * @template T of Schema
     * @param Closure(): T $build
     * @return T
     */
    public static function get(string $key, Closure $build): Schema
    {
        /** @var T one key (the calling contract method) always memoizes the same schema */
        return self::$schemas[$key] ??= $build();
    }
}
