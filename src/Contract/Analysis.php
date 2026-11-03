<?php

declare(strict_types=1);

namespace Trellis\Contract;

use stdClass;
use Trellis\Contract\Schema\ObjectSchema;
use Trellis\Contract\Schema\RefinementContext;
use Trellis\Contract\Schema\SchemaCache;
use Trellis\Contract\Schema\StringSchema;
use Trellis\Contract\Schema\Z;
use Trellis\Support\Json;

/**
 * Port of src/contract/analysis.ts — analysis identity and observed-coverage
 * contracts (SPEC §16.2).
 *
 * **Analysis identity** is *what the analysis consumed*: the input snapshot
 * (selected source sets and files with content fingerprints — the
 * source-selection semantics), the parser identity that read them
 * (trellis-php's pinned nikic/php-parser, or the provider's own engine where
 * it differs), and the trellis-owned declarative options in effect. Two
 * analyses are identical only when provider identity ({@see Provider}) *and*
 * analysis identity both match — see {@see self::measurementIdentity()}, the
 * canonical basis for §16.6 evidence compatibility.
 *
 * **Observed coverage** is *what the analysis actually saw*, asserted from the
 * provider's own evidence — never inferred from exit status (§16.2: a
 * successful empty graph proves nothing). It distinguishes intended files
 * (the selection below) from actually analyzed files, plus diagnostics and
 * unsupported context. Coverage is evidence, never cleanliness.
 *
 * Determinism: identity fields exclude machine paths, timestamps and
 * durations — those live on {@see self::executionMetadata()}, recorded for
 * operators and never entering {@see self::measurementIdentity()}.
 */
final class Analysis
{
    /** Content fingerprint of a selected file — a lowercase sha-256 hex digest. */
    public static function contentFingerprint(): StringSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): StringSchema => Z::string()
            ->regex('^[0-9a-f]{64}$', 'must be a lowercase sha-256 hex digest'));
    }

    /** One selected file: repo-relative path plus content fingerprint. */
    public static function snapshotFile(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([
            'path' => Primitives::relativePath(),
            'fingerprint' => self::contentFingerprint(),
        ]));
    }

    /**
     * Source-selection semantics: which source sets the analysis selected and
     * the exact files (with content fingerprints) that selection resolved to.
     * `files` may be empty (a selected set with no discovered files); paths
     * are unique and sorted so the same selection always has the same
     * identity.
     */
    public static function sourceSelection(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([
            'sourceSets' => Z::array(Z::enum(Coverage::SOURCE_SETS))->min(1),
            'files' => Z::array(self::snapshotFile()),
        ])->superRefine(static function (array $selection, RefinementContext $ctx): void {
            if (!Primitives::isSortedUnique($selection['sourceSets'])) {
                $ctx->addIssue('source sets must be unique and sorted', ['sourceSets']);
            }
            if (!Primitives::isSortedUnique(array_column($selection['files'], 'path'))) {
                $ctx->addIssue('selected files must have unique, sorted paths', ['files']);
            }
        }));
    }

    /**
     * Parser identity (§16.2): the engine that read the inputs. Native analyses
     * record the pinned shared parse (`trellis.php-parser` at the pinned
     * nikic/php-parser version); a provider whose engine differs records its
     * own (e.g. `jscpd.tokenizer`), so two analyses never compare equal across
     * different parsers.
     */
    public static function parserIdentity(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([
            'engine' => Primitives::dottedId(),
            'version' => Primitives::versionString(),
        ]));
    }

    /**
     * Analysis identity (§16.2): input snapshot, parser identity, and the
     * trellis-owned declarative options in effect. Structurally excludes
     * machine paths, timestamps and durations — those are execution metadata
     * only.
     */
    public static function analysisIdentity(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([
            'selection' => self::sourceSelection(),
            'parser' => self::parserIdentity(),
            'options' => Provider::providerOptions(),
        ]));
    }

    /**
     * Execution metadata — recorded for operators, never part of measurement
     * identity (§3.5 discipline). Mirrors {@see Report::runMetadata()}: machine
     * paths, timestamps and durations describe the run, not the analysis.
     */
    public static function executionMetadata(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([
            'startedAt' => Z::isoDatetime()->optional(),
            'durationMs' => Primitives::finiteNumber()->nonnegative()->optional(),
            'machinePath' => Z::string()->min(1)->optional(),
            'exitCode' => Z::number()->int()->optional(),
        ]));
    }

    /** A diagnostic from an analysis: what went wrong, and where, when known. */
    public static function analysisDiagnostic(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([
            'path' => Primitives::relativePath()->optional(),
            'message' => Z::string()->min(1),
        ]));
    }

    /** Unsupported context the analysis encountered: located, with a reason (never counted as clean). */
    public static function unsupportedContext(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([
            'path' => Primitives::relativePath(),
            'reason' => Z::string()->min(1),
        ]));
    }

    /**
     * Observed coverage (§16.2): the files the analysis actually analyzed (a
     * subset of the selection — never inferred from exit status), optionally
     * lines and per-source-set counts, plus diagnostics and unsupported
     * context. Distinguishing intended from analyzed files is what makes "a
     * successful empty run" visible as incomplete rather than clean.
     */
    public static function observedCoverage(): ObjectSchema
    {
        return SchemaCache::get(__METHOD__, static fn(): ObjectSchema => Z::strictObject([
            'analyzedFiles' => Z::array(Primitives::relativePath()),
            'analyzedLines' => Primitives::finiteNumber()->int()->nonnegative()->optional(),
            'bySourceSet' => Z::partialRecord(
                Z::enum(Coverage::SOURCE_SETS),
                Primitives::finiteNumber()->int()->nonnegative(),
            )->optional(),
            'diagnostics' => Z::array(self::analysisDiagnostic()),
            'unsupported' => Z::array(self::unsupportedContext()),
        ])->superRefine(static function (array $coverage, RefinementContext $ctx): void {
            if (!Primitives::isSortedUnique($coverage['analyzedFiles'])) {
                $ctx->addIssue('analyzed files must be unique and sorted', ['analyzedFiles']);
            }
        }));
    }

    /**
     * Options with sorted keys, so the same option set always serializes
     * identically.
     *
     * @param array<string, string|int|float|bool> $options
     * @return array<string, string|int|float|bool>
     */
    public static function canonicalOptions(array $options): array
    {
        $sorted = [];
        $keys = array_map('strval', array_keys($options));
        usort($keys, strcmp(...));
        foreach ($keys as $key) {
            $sorted[$key] = $options[$key];
        }

        return $sorted;
    }

    /**
     * The canonical measurement identity of one analysis (§16.2, §16.6):
     * provider identity plus analysis identity, serialized deterministically
     * (sorted option keys, canonical field order — byte-identical to upstream's
     * `JSON.stringify`). Two analyses are identical only when their
     * `measurementIdentity` strings are equal; execution metadata, machine
     * paths, timestamps and durations are excluded by construction and never
     * fragment or merge evidence identities.
     *
     * @param array<string, mixed> $provider a provider identity
     * @param array<string, mixed> $analysis an analysis identity
     */
    public static function measurementIdentity(array $provider, array $analysis): string
    {
        return Json::encode([
            'provider' => [
                'kind' => $provider['kind'],
                'id' => $provider['id'],
                'toolVersion' => $provider['toolVersion'],
                'adapterVersion' => $provider['adapterVersion'],
                'mode' => $provider['mode'],
                'options' => Json::object(self::canonicalOptions(self::entries($provider['options'] ?? []))),
            ],
            'analysis' => [
                'selection' => [
                    'sourceSets' => array_values($analysis['selection']['sourceSets']),
                    'files' => array_map(
                        static fn(array $file): array => [$file['path'], $file['fingerprint']],
                        array_values($analysis['selection']['files']),
                    ),
                ],
                'parser' => Json::object(self::entries($analysis['parser'])),
                'options' => Json::object(self::canonicalOptions(self::entries($analysis['options'] ?? []))),
            ],
        ]);
    }

    /** @return array<string, mixed> */
    private static function entries(mixed $map): array
    {
        return $map instanceof stdClass ? get_object_vars($map) : (array) $map;
    }
}
