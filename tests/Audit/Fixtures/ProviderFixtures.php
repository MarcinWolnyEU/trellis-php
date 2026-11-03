<?php

declare(strict_types=1);

namespace Trellis\Tests\Audit\Fixtures;

use DateTimeImmutable;
use RuntimeException;
use Trellis\Contract\Version;
use Trellis\Support\Path;
use Trellis\Tests\Support\TempDir;

/**
 * Port of src/audit/provider-fixtures.ts — shared fixtures for the
 * provider-selection core tests (SPEC §16.3–16.5, trellis-15e3; used by
 * `ProvidersTest.php` and `ProviderPolicyTest.php`), reduced to what the
 * phase-1 seam needs.
 *
 * Real workspaces only: every helper writes actual files into a temp repo —
 * no filesystem or SQLite mocks. Upstream's pinned-tool availability flags
 * (`TOOL_AVAILABLE`, `KNIP_TOOL_AVAILABLE`), `CLONE_FN` (here
 * {@see AuditFixtures::cloneClass()}) and `TINY_FN` (a below-threshold file
 * for the delivered jscpd adapter) have no phase-1 consumer and are not
 * ported.
 */
final class ProviderFixtures
{
    /** Pinned run clock so assembled reports differ only in `run.durationMs`. */
    public static function pinned(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-01-01T00:00:00.000Z');
    }

    /**
     * The audit configuration with the given provider selection and policy
     * (defaults elsewhere).
     *
     * @param array<string, mixed> $providers
     * @param array<string, mixed>|null $policy
     * @return array<string, mixed>
     */
    public static function providerAuditConfig(array $providers, ?array $policy = null): array
    {
        return [
            'source' => ['exclude' => [], 'classify' => []],
            'providers' => $providers,
            'policy' => $policy ?? ['budgets' => [], 'failOnNew' => [], 'requireEvidence' => []],
        ];
    }

    /** Write `$content` to `$relPath` under `$root`, creating parent dirs. */
    public static function putFile(string $root, string $relPath, string $content): void
    {
        TempDir::write($root, [$relPath => $content]);
    }

    /** Seed a workspace with one exact clone pair across two production files. */
    public static function seedClonePair(string $root): void
    {
        TempDir::write($root, [
            'composer.json' => AuditFixtures::composerJson('fixture/providers'),
            'src/CloneA.php' => AuditFixtures::cloneClass('CloneA'),
            'src/CloneB.php' => AuditFixtures::cloneClass('CloneB'),
        ]);
    }

    /**
     * The number of trellis-owned staged scratch directories currently in the
     * system temp dir (upstream's `trellis-staged-` prefix; phase 1 never
     * creates one).
     */
    public static function stagedScratchCount(): int
    {
        $entries = scandir(Path::toPosix(sys_get_temp_dir())) ?: [];

        return count(array_filter($entries, static fn(string $entry): bool => str_starts_with($entry, 'trellis-staged-')));
    }

    /**
     * The carried analyses' provider ids (both evidence versions; pre-provider
     * carries none).
     *
     * @param array<string, mixed> $report
     * @return list<string>
     */
    public static function carriedProviderIds(array $report): array
    {
        return $report['schemaVersion'] !== Version::PRE_PROVIDER_SCHEMA_VERSION
            ? array_map(static fn(array $analysis): string => $analysis['provider']['id'], $report['evidence']['analyses'])
            : [];
    }

    /**
     * The evidence area of an evidence-carrying report (fails fast otherwise).
     *
     * @param array<string, mixed> $report
     * @return array{completeness: string, analyses: list<array<string, mixed>>}
     */
    public static function evidenceArea(array $report): array
    {
        if ($report['schemaVersion'] === Version::PRE_PROVIDER_SCHEMA_VERSION) {
            throw new RuntimeException('expected an evidence-carrying report');
        }

        return $report['evidence'];
    }

    /**
     * The evidence entry of `$providerId` (fails fast when absent).
     *
     * @param array<string, mixed> $report
     * @return array<string, mixed>
     */
    public static function providerEntry(array $report, string $providerId): array
    {
        foreach (self::evidenceArea($report)['analyses'] as $analysis) {
            if ($analysis['provider']['id'] === $providerId) {
                return $analysis;
            }
        }

        throw new RuntimeException("expected the report to carry \"{$providerId}\" evidence");
    }
}
