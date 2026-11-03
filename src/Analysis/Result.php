<?php

declare(strict_types=1);

namespace Trellis\Analysis;

/**
 * Port of src/analysis/result.ts — internal analysis interfaces (SPEC §16,
 * trellis-90d6, AC4).
 *
 * The **minimum result interface** is the versioned contract
 * ({@see \Trellis\Contract\AnalysisResult::analysisResult()}): native analyzers
 * and external providers are represented through the same validated shape.
 * This module layers the typed **internal products** on top: a producer may
 * hand downstream native analyzers its graph and clone products (the shared
 * dependency graph, the native clone groups) in-process, beyond what the
 * serialized minimum carries. Internal products are never serialized into the
 * report — use {@see self::toContractResult()} to obtain the contract view.
 *
 * Shapes (plain arrays, upstream key names):
 *
 * - `GraphAnalysisProduct` `{nodes: list<GraphNode>, edges: list<GraphEdge>}`
 *   (native graph, SPEC §5.4);
 * - `CloneAnalysisProduct` `{groups: list<CloneGroup>}` (native clone groups,
 *   SPEC §5.3);
 * - `AnalysisProducts` `{graph?: GraphAnalysisProduct, clones?:
 *   CloneAnalysisProduct}`;
 * - `InternalAnalysisResult` = an `AnalysisResult` plus the optional
 *   `products` key.
 */
final class Result
{
    /**
     * The contract view of an internal result: internal products are stripped
     * so the result validates against the strict minimum schema (which rejects
     * unknown keys). Products are additive in-process, never in the report.
     *
     * @param array<string, mixed> $result an `InternalAnalysisResult`
     * @return array<string, mixed> the `AnalysisResult`
     */
    public static function toContractResult(array $result): array
    {
        unset($result['products']);

        return $result;
    }
}
