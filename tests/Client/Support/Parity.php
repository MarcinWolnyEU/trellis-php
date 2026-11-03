<?php

declare(strict_types=1);

namespace Trellis\Tests\Client\Support;

use RuntimeException;

/**
 * Shared helpers of the SDK ⇄ CLI parity suites (upstream repeats them per
 * test file): strip the wall-clock run metadata so two runs of one workspace
 * compare structurally, and decode CLI JSON.
 */
final class Parity
{
    /**
     * Drop the report-level `run` block (`run.auditedAt`, `run.durationMs`).
     *
     * @param array<string, mixed> $report
     * @return array<string, mixed>
     */
    public static function withoutRun(array $report): array
    {
        unset($report['run']);

        return $report;
    }

    /**
     * Drop every wall-clock field of a fleet report (`auditedAt`,
     * `durationMs`, `run`) at any depth.
     */
    public static function stripFleetClock(mixed $value): mixed
    {
        if (!\is_array($value)) {
            return $value;
        }
        $out = [];
        foreach ($value as $key => $item) {
            if (\in_array($key, ['auditedAt', 'durationMs', 'run'], true)) {
                continue;
            }
            $out[$key] = self::stripFleetClock($item);
        }

        return $out;
    }

    /**
     * A fleet report with every volatile timestamp dropped — upstream's
     * `comparableFleet()`.
     *
     * @param array<string, mixed> $report
     * @return array<string, mixed>
     */
    public static function comparableFleet(array $report): array
    {
        $report['auditedAt'] = '<now>';
        $report['entries'] = array_map(static function (array $entry): array {
            if ($entry['ok']) {
                $entry['report'] = self::withoutRun($entry['report']);
            }

            return $entry;
        }, $report['entries']);

        return $report;
    }

    /** @return array<string, mixed> */
    public static function json(string $stdout): array
    {
        return json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * The external (provider) analyses a report carries, by provider id.
     *
     * @param array<string, mixed> $report
     * @return list<string>
     */
    public static function externalProviderIds(array $report): array
    {
        if ($report['schemaVersion'] === '1.0.0') {
            return [];
        }

        return array_values(array_map(
            static fn(array $a): string => $a['provider']['id'],
            array_filter($report['evidence']['analyses'], static fn(array $a): bool => $a['provider']['kind'] === 'external'),
        ));
    }

    /**
     * The first failed policy reason (fails fast when absent).
     *
     * @param array{policy: array{results: list<array<string, mixed>>}} $result
     * @return array{code: string, message: string}
     */
    public static function failedReason(array $result): array
    {
        foreach ($result['policy']['results'] as $policy) {
            if ($policy['status'] === 'fail' && isset($policy['reasons'][0])) {
                return $policy['reasons'][0];
            }
        }

        throw new RuntimeException('expected a failed policy reason');
    }
}
