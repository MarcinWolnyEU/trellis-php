<?php

declare(strict_types=1);

namespace Trellis\Analysis;

use InvalidArgumentException;
use Trellis\Contract\Provider;
use Trellis\Scoring\Formula;

/**
 * Port of src/analysis/registry.ts — the internal native-analyzer capability
 * registry (SPEC §16, plan `pl-43c5` step 3 — trellis-cb51).
 *
 * The registry makes trellis-php's existing native analyzers addressable
 * through **explicit supported ids and dependency declarations**: every
 * registration pairs a validated native provider identity
 * (`trellis.complexity`, …, the §16.2 contract) with the capabilities it
 * provides, the contract metric ids it emits, and the prerequisite analyzer
 * ids it consumes. {@see self::buildNativeRegistry()} validates the
 * declaration set up front and rejects, with deterministic errors (AC4):
 *
 * - **duplicate analyzer ids** — one id, one analyzer;
 * - **duplicate capability ownership** and **duplicate metric ownership** — a
 *   capability or metric id has exactly one owning analyzer, so a later
 *   dispatcher can never dispatch ambiguously (the same invariant the
 *   versioned capability-declarations schema enforces for providers);
 * - **missing prerequisites** — a dependency on an unregistered id;
 * - **dependency cycles** — reported as a canonical, rotation-normalized
 *   `a -> b -> a` path.
 *
 * The registry performs **no arbitrary module loading**: registrations are
 * explicit typed arrays in trellis-php source, never id→class-name maps or
 * dynamic `require`s (§16.4 — the controlled process runner is the only seam
 * that may start anything).
 *
 * Scoring separation (AC3, §16.5): {@see self::requiredForScoring()} derives
 * the analyzers the **current scoring catalog** (`SCORING_FORMULA` term ids)
 * requires — the owners of catalog metric ids plus their transitive
 * prerequisites. The non-scoring safeguard inspection declares no metrics, so
 * it can never be derived into the scored set.
 *
 * Registration shape (`NativeAnalyzerRegistration`):
 * `{identity: ProviderIdentity, capabilities: list<string>, metrics:
 * list<string>, requires: list<string>}`. Validation failures throw
 * `InvalidArgumentException` with upstream's messages.
 */
final class Registry
{
    /**
     * Validate a registration set and return the registry (throws the
     * deterministic AC4 errors above). Registrations are typed declarations —
     * no module loading, no dynamic dispatch.
     *
     * @param list<array{identity: array<string, mixed>, capabilities: list<string>, metrics: list<string>, requires: list<string>}> $registrations
     */
    public static function buildNativeRegistry(array $registrations): NativeRegistry
    {
        foreach ($registrations as $registration) {
            self::requireValidIdentity($registration);
        }
        self::requireUniqueIds($registrations);
        self::requireSoleOwnership($registrations, 'capabilities', 'capability');
        self::requireSoleOwnership($registrations, 'metrics', 'metric');
        $byId = [];
        foreach ($registrations as $registration) {
            $byId[(string) $registration['identity']['id']] = $registration;
        }
        self::requireRegisteredPrerequisites($byId);
        self::requireAcyclic($byId);
        $analyzers = array_values($byId);
        usort(
            $analyzers,
            static fn(array $a, array $b): int => strcmp($a['identity']['id'], $b['identity']['id']) <=> 0,
        );

        return new NativeRegistry($analyzers, $byId);
    }

    /**
     * The contract metric ids the current scoring catalog consumes
     * (`SCORING_FORMULA` terms), sorted and unique.
     *
     * @return list<string>
     */
    public static function scoringCatalogMetricIds(): array
    {
        $ids = [];
        foreach (Formula::SCORING_FORMULA['dimensions'] as $dimension) {
            foreach ($dimension['terms'] as $term) {
                $ids[$term['metricId']] = true;
            }
        }
        $ids = array_map('strval', array_keys($ids));
        usort($ids, strcmp(...));

        return $ids;
    }

    /**
     * The analyzers the scoring catalog requires (AC3): every owner of a
     * catalog metric id plus its transitive prerequisites — without the graph
     * there are no import-cycle metrics, so prerequisites are required by
     * construction. Analyzers that emit no catalog metrics (the safeguard
     * inspection) are never included.
     *
     * @param list<string>|null $catalog defaults to {@see self::scoringCatalogMetricIds()}
     * @return list<string>
     */
    public static function requiredForScoring(NativeRegistry $registry, ?array $catalog = null): array
    {
        $catalog ??= self::scoringCatalogMetricIds();
        $byMetric = [];
        foreach ($registry->analyzers as $analyzer) {
            foreach ($analyzer['metrics'] as $metric) {
                $byMetric[$metric] = $analyzer['identity']['id'];
            }
        }
        $required = [];
        $addTransitively = static function (string $id) use (&$addTransitively, &$required, $registry): void {
            if (isset($required[$id])) {
                return;
            }
            $required[$id] = true;
            foreach ($registry->get($id)['requires'] ?? [] as $prerequisite) {
                $addTransitively($prerequisite);
            }
        };
        foreach ($catalog as $metric) {
            $owner = $byMetric[$metric] ?? null;
            if ($owner !== null) {
                $addTransitively($owner);
            }
        }
        $ids = array_map('strval', array_keys($required));
        usort($ids, strcmp(...));

        return $ids;
    }

    /**
     * Validate one registration's identity against the versioned contract
     * (deterministic message: the first issue, path-prefixed).
     *
     * @param array<string, mixed> $registration
     */
    private static function requireValidIdentity(array $registration): void
    {
        $parsed = Provider::providerIdentity()->safeParse($registration['identity']);
        if ($parsed->success) {
            return;
        }
        $issue = $parsed->issues()[0] ?? null;
        $path = $issue === null ? '' : implode('.', array_map('strval', $issue['path'])) . ': ';
        $message = $issue === null ? 'invalid provider identity' : $issue['message'];
        $id = (string) ($registration['identity']['id'] ?? '');

        throw new InvalidArgumentException("native analyzer identity \"{$id}\" is invalid: {$path}{$message}");
    }

    /**
     * Reject duplicate analyzer ids (AC4).
     *
     * @param list<array<string, mixed>> $registrations
     */
    private static function requireUniqueIds(array $registrations): void
    {
        $seen = [];
        foreach ($registrations as $registration) {
            $id = (string) $registration['identity']['id'];
            if (isset($seen[$id])) {
                throw new InvalidArgumentException("analyzer \"{$id}\" is registered more than once");
            }
            $seen[$id] = true;
        }
    }

    /**
     * Reject a capability or metric id owned by two analyzers (AC4 — no
     * ambiguous dispatch).
     *
     * @param list<array<string, mixed>> $registrations
     * @param 'capabilities'|'metrics' $field
     */
    private static function requireSoleOwnership(array $registrations, string $field, string $label): void
    {
        $owners = [];
        foreach ($registrations as $registration) {
            foreach ($registration[$field] as $id) {
                $previous = $owners[$id] ?? null;
                if ($previous !== null) {
                    throw new InvalidArgumentException(
                        "{$label} \"{$id}\" is declared by both \"{$previous}\" and \"{$registration['identity']['id']}\"",
                    );
                }
                $owners[$id] = (string) $registration['identity']['id'];
            }
        }
    }

    /**
     * Reject prerequisites that name no registered analyzer (AC4).
     *
     * @param array<string, array<string, mixed>> $byId
     */
    private static function requireRegisteredPrerequisites(array $byId): void
    {
        foreach ($byId as $id => $registration) {
            foreach ($registration['requires'] as $prerequisite) {
                if (!isset($byId[$prerequisite])) {
                    throw new InvalidArgumentException(
                        "analyzer \"{$id}\" requires unregistered analyzer \"{$prerequisite}\"",
                    );
                }
            }
        }
    }

    /**
     * Reject dependency cycles (AC4), reported as a canonical path rotated to
     * its lexicographically smallest member so the same cycle always yields
     * the same message regardless of registration order.
     *
     * @param array<string, array<string, mixed>> $byId
     */
    private static function requireAcyclic(array $byId): void
    {
        $visiting = [];
        $stack = [];
        $walk = static function (string $id) use (&$walk, &$visiting, &$stack, $byId): void {
            if (isset($visiting[$id])) {
                $start = array_search($id, array_reverse($stack, true), true);
                $loop = array_values(array_slice($stack, $start === false ? 0 : (int) $start));
                $sorted = $loop;
                usort($sorted, strcmp(...));
                $smallest = (int) array_search($sorted[0] ?? $id, $loop, true);
                $rotated = [...array_slice($loop, $smallest), ...array_slice($loop, 0, $smallest)];
                $canonical = [...$rotated, $rotated[0] ?? $id];

                throw new InvalidArgumentException('analyzer dependency cycle: ' . implode(
                    ' -> ',
                    array_map(static fn(string $x): string => "\"{$x}\"", $canonical),
                ));
            }
            if (!isset($byId[$id])) {
                return;
            }
            $visiting[$id] = true;
            $stack[] = $id;
            foreach ($byId[$id]['requires'] as $prerequisite) {
                $walk($prerequisite);
            }
            array_pop($stack);
            unset($visiting[$id]);
        };
        $ids = array_map('strval', array_keys($byId));
        usort($ids, strcmp(...));
        foreach ($ids as $id) {
            $walk($id);
        }
    }
}
