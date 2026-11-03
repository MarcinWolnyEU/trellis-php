<?php

declare(strict_types=1);

namespace Trellis\Report;

use Trellis\Contract\Report;
use Trellis\Support\Json;

/**
 * Port of src/report/audit-json.ts — JSON renderer for the versioned §6.4
 * report (SPEC §12, §16.6 — trellis-a059, trellis-bba6): the full structured
 * document and the machine contract. The renderer emits **exactly** the
 * typed report (`Trellis\Contract\Report`): schema `1.1.0`/`1.2.0` artifacts
 * carry the per-analysis evidence area (§6.6), schema `1.0.0` artifacts keep
 * their original pre-provider shape, and the output is the wire artifact the
 * compare loader reads back — never a renderer-local shape. A schema version
 * this trellis cannot read fails at the load boundary with the supported
 * versions named (§16.6).
 *
 * The report is re-validated against `Report::auditReport()` at this
 * boundary (renderers also serve saved artifacts loaded from disk,
 * trellis-942c), so a report that violates the §6.4 cross-field honesty
 * invariants — or a malformed provider-evidence entry — fails here instead of
 * being published. The parsed value carries its keys in schema order and is
 * encoded through the schema's `dump()` (empty maps print `{}`), so two
 * renders of the same report serialize byte-for-byte identically — the
 * determinism anchor for baseline comparison (§9).
 *
 * Stable versus volatile fields (SPEC §3.5): everything except `run` is
 * **stable** — the same sources, configuration and analyzer/scoring versions
 * always serialize identically, including the evidence area (analyses in
 * provider-id order, clone members in deterministic location order, options
 * with sorted keys). **Volatile** fields describe one execution, never the
 * measurement: `run.auditedAt` and `run.durationMs`, plus an optional
 * per-analysis `execution` block recorded for operators and excluded from
 * measurement identity. Equality and fingerprinting use
 * `Report::measurementPayload()`, which strips the report-level `run` block.
 */
final class AuditJson
{
    /**
     * Render a §6.4 audit report as the canonical, 2-space-indented JSON document.
     *
     * @param array<string, mixed> $report
     *
     * @throws \Trellis\Contract\Schema\SchemaError when the report violates the contract
     */
    public static function renderAuditJson(array $report): string
    {
        $schema = Report::auditReport();

        return Json::pretty($schema->dump($schema->parse($report)));
    }
}
