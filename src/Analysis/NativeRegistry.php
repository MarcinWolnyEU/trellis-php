<?php

declare(strict_types=1);

namespace Trellis\Analysis;

use LogicException;

/**
 * Port of the `NativeRegistry` interface of src/analysis/registry.ts — a
 * validated set of native analyzers addressable by supported id. Built only
 * by {@see Registry::buildNativeRegistry()}, which rejects every invalid
 * declaration set before an instance exists.
 *
 * A registration (`NativeAnalyzerRegistration`, upstream's interface; also
 * the validated `NativeAnalyzer`) is the plain array
 * `{identity: ProviderIdentity, capabilities: list<string>, metrics:
 * list<string>, requires: list<string>}`.
 */
final readonly class NativeRegistry
{
    /**
     * @param list<array{identity: array<string, mixed>, capabilities: list<string>, metrics: list<string>, requires: list<string>}> $analyzers
     *        every registered analyzer, sorted by id
     * @param array<string, array{identity: array<string, mixed>, capabilities: list<string>, metrics: list<string>, requires: list<string>}> $byId
     */
    public function __construct(
        public array $analyzers,
        private array $byId,
    ) {}

    /**
     * Look up one analyzer by its supported id; `null` when unregistered
     * (upstream `undefined`).
     *
     * @return array{identity: array<string, mixed>, capabilities: list<string>, metrics: list<string>, requires: list<string>}|null
     */
    public function get(string $id): ?array
    {
        return $this->byId[$id] ?? null;
    }

    /** Whether `$id` names a registered analyzer. */
    public function has(string $id): bool
    {
        return isset($this->byId[$id]);
    }

    /**
     * Deterministic topological order: prerequisites first, ties broken by id
     * ascending — the order a consumer may run the analyzers in (Kahn's
     * algorithm over the already-sorted analyzer list).
     *
     * @return list<array{identity: array<string, mixed>, capabilities: list<string>, metrics: list<string>, requires: list<string>}>
     */
    public function ordered(): array
    {
        $remaining = [];
        foreach ($this->analyzers as $analyzer) {
            $remaining[$analyzer['identity']['id']] = $analyzer;
        }
        $ordered = [];
        while ($remaining !== []) {
            $next = null;
            foreach ($remaining as $id => $analyzer) {
                foreach ($analyzer['requires'] as $prerequisite) {
                    if (isset($remaining[$prerequisite])) {
                        continue 2;
                    }
                }
                if ($next === null || strcmp((string) $id, $next['identity']['id']) < 0) {
                    $next = $analyzer;
                }
            }
            if ($next === null) {
                // Unreachable: buildNativeRegistry rejects cycles before ordering.
                throw new LogicException('analyzer dependency cycle detected while ordering the registry');
            }
            unset($remaining[$next['identity']['id']]);
            $ordered[] = $next;
        }

        return $ordered;
    }
}
