<?php

declare(strict_types=1);

namespace Trellis\Tests\Audit\Fixtures;

use Closure;

/**
 * Port of the `FixtureReport` interface of src/report/audit-fixtures.ts — a
 * rendered-fixture input: the audited temp repo, its §6.4 report, and its
 * cleanup (the caller owns the temp dir).
 */
final readonly class FixtureReport
{
    /**
     * @param string $kind one of {@see AuditFixtures::FIXTURE_KINDS}
     * @param string $root absolute POSIX path of the audited temp repository
     * @param array<string, mixed> $report the §6.4 report the deterministic core assembled
     * @param Closure(): void $cleanup removes the temp repository
     */
    public function __construct(
        public string $kind,
        public string $root,
        public array $report,
        public Closure $cleanup,
    ) {}
}
