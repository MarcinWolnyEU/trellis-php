<?php

declare(strict_types=1);

namespace Trellis\Metrics;

/**
 * Port of src/metrics/duplication-detect.ts — the single native token-stream
 * backend (SPEC §5.3; trellis-e55c). The validated core
 * ({@see DuplicationCandidate}) also owns collection/accounting for workspace
 * audits.
 */
final class DuplicationDetect
{
    /**
     * Detect clone groups in one source set's token streams.
     *
     * @param list<TokenStream> $streams
     * @param array{maxTokens: int, maxMatchWork: int} $budget
     * @return array{groups: list<array<string, mixed>>, tokenCount: int, exhaustion: array{kind: string, limit: int, phase: string}|null}
     */
    public static function detectClones(array $streams, array $budget = Duplication::DEFAULT_DUPLICATION_BUDGET): array
    {
        $result = DuplicationCandidate::detectCandidateClones($streams, $budget);

        return [
            'groups' => $result['groups'],
            'tokenCount' => $result['tokenCount'],
            'exhaustion' => Duplication::locateBudgetExhaustion($result['exhaustion']),
        ];
    }
}
