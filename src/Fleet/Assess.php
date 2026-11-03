<?php

declare(strict_types=1);

namespace Trellis\Fleet;

/**
 * Port of src/fleet/assess.ts — fleet exit-code assessment (SPEC §9, §11,
 * trellis-8366), the multi-repo analogue of the declarative policy gate.
 * There are no fleet-level scoring knobs: each target already carries the §9
 * policy assessment over its own `trellis.yaml` policy block, so the fleet
 * fails exactly when a target could not audit (an unauditable repo is a CI
 * failure) or a target's declarative policy tripped. Canonical drift, a
 * separate capability, never gates here — it has no policy dimension and
 * cannot change the structural score (SPEC §11).
 *
 * `FleetAssessment` = `{failed: bool, reasons: list<string>}` — one human
 * reason per tripped target.
 */
final class Assess
{
    /**
     * Assess a `FleetReport` for the exit-code contract: `failed` iff any
     * target errored or any target's policy assessment failed. Reasons name
     * the target and the tripped policy messages so CI logs are actionable.
     *
     * @param array{entries: list<array<string, mixed>>} $report
     * @return array{failed: bool, reasons: list<string>}
     */
    public static function assessFleet(array $report): array
    {
        $reasons = [];
        foreach ($report['entries'] as $entry) {
            if (!$entry['ok']) {
                $reasons[] = "{$entry['id']}: {$entry['error']}";

                continue;
            }
            if ($entry['policy']['failed']) {
                $messages = [];
                foreach ($entry['policy']['results'] as $result) {
                    if ($result['status'] !== 'fail') {
                        continue;
                    }
                    foreach ($result['reasons'] as $reason) {
                        $messages[] = $reason['message'];
                    }
                }
                $reasons[] = "{$entry['id']}: policy failed — " . implode('; ', $messages);
            }
        }

        return ['failed' => $reasons !== [], 'reasons' => $reasons];
    }
}
