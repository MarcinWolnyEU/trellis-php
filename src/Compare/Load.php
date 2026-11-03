<?php

declare(strict_types=1);

namespace Trellis\Compare;

use JsonException;
use Trellis\Contract\Report;
use Trellis\Contract\Schema\Issues;
use Trellis\Contract\Version;
use Trellis\Support\Json;

/**
 * Port of src/compare/load.ts — saved report artifacts (SPEC §9,
 * trellis-942c): read a previously emitted JSON report from disk and
 * re-validate it against the §6.4 contract. This is the only I/O in
 * `src/Compare/`; comparison ({@see Compare}) and policy assessment
 * ({@see Policy}) are pure functions over the loaded artifacts.
 *
 * No Git, no SQLite: the artifact is a plain JSON document, exactly what the
 * JSON renderer (`renderAuditJson`) emits.
 *
 * Every failure here is an **operational** error (SPEC §9 exit-code
 * distinction): the artifact could not be read or is not a valid §6.4 report,
 * so the comparison could not run — never a policy failure. Callers map
 * {@see ReportArtifactError} to the operational exit (`1`), while a tripped
 * policy from {@see Policy::assessPolicy()} maps to `2`.
 */
final class Load
{
    /**
     * Load and validate a saved JSON report artifact. Throws
     * {@see ReportArtifactError} when the file is unreadable, is not JSON, or
     * violates the §6.4 contract (including its cross-field honesty
     * invariants). A schema version this trellis cannot read fails actionably
     * with the supported versions named (§16.6) — never with guessed
     * semantics.
     *
     * @return array<string, mixed> the parsed (normalized) report
     * @throws ReportArtifactError
     */
    public static function loadReportArtifact(string $path): array
    {
        $text = self::read($path);
        try {
            $data = Json::decode($text);
        } catch (JsonException $cause) {
            throw new ReportArtifactError($path, "not a JSON document ({$cause->getMessage()})", $cause);
        }
        $schemaVersion = is_array($data) ? ($data['schemaVersion'] ?? null) : null;
        if (is_string($schemaVersion) && !Version::isSupportedSchemaVersion($schemaVersion)) {
            throw new ReportArtifactError(
                $path,
                "unsupported report schema version \"{$schemaVersion}\" — this trellis reads "
                    . implode(', ', Version::SUPPORTED_SCHEMA_VERSIONS)
                    . '; re-audit the workspace or upgrade trellis',
            );
        }
        $parsed = Report::auditReport()->safeParse($data);
        if (!$parsed->success) {
            throw new ReportArtifactError($path, 'invalid audit report: ' . Issues::format($parsed->issues()), $parsed->error);
        }

        /** @var array<string, mixed> */
        return $parsed->data;
    }

    /** Read the artifact text, or throw the located operational error. */
    private static function read(string $path): string
    {
        if (is_dir($path)) {
            throw new ReportArtifactError($path, 'cannot read report artifact (illegal operation on a directory)');
        }
        if (!is_file($path)) {
            throw new ReportArtifactError($path, 'cannot read report artifact (no such file or directory)');
        }
        set_error_handler(static fn(): bool => true);
        try {
            $text = file_get_contents($path);
        } finally {
            restore_error_handler();
        }
        if ($text === false) {
            throw new ReportArtifactError($path, 'cannot read report artifact (permission denied)');
        }

        return $text;
    }
}
