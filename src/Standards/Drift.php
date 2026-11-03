<?php

declare(strict_types=1);

namespace Trellis\Standards;

use JsonException;
use stdClass;
use Symfony\Component\Yaml\Yaml;
use Throwable;
use Trellis\Support\Containment;
use Trellis\Support\Path;

/**
 * Port of src/standards/drift.ts — the canonical-config drift engine (SPEC
 * §11). Compares a target repo against the bundled canonical set (see
 * {@see Manifest}) and reports, per file, how far it has drifted — honoring
 * per-repo **allowed deltas** so whitelisted divergences read as
 * `allowed-delta` rather than `drift`.
 *
 * The comparison is matcher-driven (one matcher kind per canonical file):
 *   - `exact`     — byte-for-byte identity (fixed scripts/hooks).
 *   - `text`      — whitespace/line-ending–normalized text equality.
 *   - `json-subset` / `yaml-subset` — canonical *object keys* must be present
 *     and deep-equal; the target may add keys (surfaced as `extra`). Arrays and
 *     primitives must match exactly — extend an array via an allowed delta.
 *   - `template`  — section-aware: the canonical doc's required headings must
 *     all appear in the target (`<<TOKEN>>` headings act as wildcards); extra
 *     target sections read as `extra`.
 *
 * Target files are only ever **read as data**: JSON/YAML are parsed, every
 * other matcher compares bytes or text. Executable configuration (e.g.
 * `.php-cs-fixer.dist.php`) is never included, evaluated, or autoloaded.
 *
 * Each mismatch is a divergence carrying a structural path within the file, so
 * an allowed delta can whitelist either a whole file or specific paths. State
 * resolution (SPEC §11): `missing` (target lacks the file) → `drift` (an
 * unwhitelisted required divergence) → `allowed-delta` (every required
 * divergence is whitelisted) → `extra` (only target-side additions) → `match`.
 * Only `drift` and `missing` are failing states; `extra`/`allowed-delta`/
 * `match` are clean.
 *
 * This class is surface-agnostic core (no I/O beyond reading the two files it
 * compares); {@see DriftReport} renders a report, and the CLI/SDK fold it.
 * `trellis drift` runs it standalone (allowed deltas default empty); the fleet
 * supplies per-repo deltas from `targets.yaml`.
 *
 * Data shapes (plain arrays, upstream key order):
 *   - Divergence: `{path, kind: 'missing'|'changed'|'added', detail}` — `path`
 *     is the structural path (`formatsExts.php`, `section:conventions`, `''` =
 *     whole file).
 *   - AllowedDelta: `{file, paths?, reason}` — `paths` absent/empty ⇒ the whole
 *     file may diverge; otherwise only the listed paths and their descendants.
 *   - FileDrift: `{path, matcher, version, state, divergences, allowedBy}`.
 *   - DriftReport: `{repo, canonicalVersion, files, summary}` with `summary`
 *     keyed `match`, `allowed-delta`, `drift`, `missing`, `extra`.
 *   - Options: `canonicalVersion?`, `allowedDeltas?`, `repoId?`, and the test
 *     hooks `manifestDir?` / `canonicalDir?`.
 *
 * @phpstan-import-type ManifestFile from ManifestSchema
 * @phpstan-type Divergence array{path: string, kind: string, detail: string}
 * @phpstan-type AllowedDelta array{file: string, paths?: list<string>, reason: string}
 * @phpstan-type DriftState 'match'|'allowed-delta'|'drift'|'missing'|'extra'
 * @phpstan-type FileDrift array{path: string, matcher: string, version: string, state: DriftState, divergences: list<Divergence>, allowedBy: list<AllowedDelta>}
 * @phpstan-type DriftSummary array{match: int, allowed-delta: int, drift: int, missing: int, extra: int}
 * @phpstan-type DriftReportShape array{repo: string, canonicalVersion: string, files: list<FileDrift>, summary: DriftSummary}
 * @phpstan-type DriftOptions array{canonicalVersion?: string, allowedDeltas?: list<AllowedDelta>, repoId?: string, manifestDir?: string, canonicalDir?: string}
 */
final class Drift
{
    /** The largest target file compared against canonical (1 MiB; canonical files are a few KiB). */
    public const MAX_TARGET_BYTES = 1_048_576;

    /** Markdown headings to ignore as template scaffolding (instructional, removed by consumers). */
    private const TEMPLATE_SCAFFOLD = ['/^replaceable tokens$/uD'];

    /**
     * Resolve which canonical version a target compares against (SPEC §11):
     * per-repo override > fleet `defaults.canonicalVersion` > `$fallback` (the
     * bundled set's version). Pure so the fleet loader and the drift CLI share
     * one rule.
     */
    public static function resolveCanonicalVersion(
        ?string $perRepoOverride,
        ?string $defaultVersion,
        string $fallback,
    ): string {
        return $perRepoOverride ?? $defaultVersion ?? $fallback;
    }

    /**
     * Compare the repo at `$repoPath` against the bundled canonical set and
     * return its drift report. The requested canonical version (default: the
     * bundled manifest's) must be one trellis-php ships, else a
     * {@see DriftError}. Pure given (checkout, manifest, allowed deltas) — no
     * wall-clock or network input — so a re-run on an unchanged tree is
     * byte-identical.
     *
     * @param DriftOptions $opts
     * @return DriftReportShape
     * @throws DriftError for an unbundled canonical version
     * @throws ManifestError when the bundled manifest is invalid
     */
    public static function driftRepo(string $repoPath, array $opts = []): array
    {
        $manifest = Manifest::loadManifest($opts['manifestDir'] ?? null);
        $canonicalVersion = self::resolveCanonicalVersion(
            $opts['canonicalVersion'] ?? null,
            null,
            $manifest['version'],
        );
        if ($canonicalVersion !== $manifest['version']) {
            throw new DriftError(sprintf(
                'canonical version %s is not bundled (have %s)',
                $canonicalVersion,
                $manifest['version'],
            ));
        }
        $deltas = array_values($opts['allowedDeltas'] ?? []);
        $files = [];
        foreach ($manifest['files'] as $file) {
            $files[] = self::driftFile($repoPath, $file, $deltas, $opts['canonicalDir'] ?? null);
        }
        $summary = ['match' => 0, 'allowed-delta' => 0, 'drift' => 0, 'missing' => 0, 'extra' => 0];
        foreach ($files as $file) {
            $summary[$file['state']] += 1;
        }

        return [
            'repo' => $opts['repoId'] ?? Path::basename($repoPath),
            'canonicalVersion' => $canonicalVersion,
            'files' => $files,
            'summary' => $summary,
        ];
    }

    /**
     * Drift one canonical file against the target repo at `$root`.
     *
     * @param ManifestFile $file
     * @param list<AllowedDelta> $deltas
     * @return FileDrift
     */
    private static function driftFile(string $root, array $file, array $deltas, ?string $canonicalDir): array
    {
        $base = ['path' => $file['path'], 'matcher' => $file['matcher'], 'version' => $file['version']];
        $targetPath = Path::join($root, $file['path']);
        if (is_file($targetPath)) {
            $refusal = self::readRefusal($root, $targetPath);
            if ($refusal !== null) {
                return $base + self::resolveState(self::wholeFileChanged($refusal), []);
            }
        }
        $target = is_file($targetPath) ? @file_get_contents($targetPath) : false;
        if ($target === false) {
            return $base + ['state' => 'missing', 'divergences' => [], 'allowedBy' => []];
        }
        $canon = Manifest::readCanonical($file['path'], $canonicalDir);
        $divergences = self::compareContent($file['matcher'], $canon, $target);
        $fileDeltas = array_values(array_filter(
            $deltas,
            static fn(array $delta): bool => $delta['file'] === $file['path'],
        ));

        return $base + self::resolveState($divergences, $fileDeltas);
    }

    /**
     * Compare a target file's bytes against canonical under the file's matcher.
     *
     * @return list<Divergence>
     */
    private static function compareContent(string $matcher, string $canon, string $target): array
    {
        return match ($matcher) {
            'exact' => $canon === $target ? [] : self::wholeFileChanged('bytes differ from canonical'),
            'text' => self::normalizeText(JsText::decodeUtf8($canon)) === self::normalizeText(JsText::decodeUtf8($target))
                ? []
                : self::wholeFileChanged('normalized text differs from canonical'),
            'json-subset' => self::structuredDivergences(
                self::tryParseJson(...),
                'JSON',
                JsText::decodeUtf8($canon),
                JsText::decodeUtf8($target),
            ),
            'yaml-subset' => self::structuredDivergences(
                self::tryParseYaml(...),
                'YAML',
                JsText::decodeUtf8($canon),
                JsText::decodeUtf8($target),
            ),
            'template' => self::templateDivergences(JsText::decodeUtf8($canon), JsText::decodeUtf8($target)),
            default => throw new DriftError(sprintf('unknown matcher kind "%s"', $matcher)),
        };
    }

    /**
     * Resolve a file's drift state from its divergences and the deltas scoped to it.
     *
     * @param list<Divergence> $divergences
     * @param list<AllowedDelta> $deltas
     * @return array{state: DriftState, divergences: list<Divergence>, allowedBy: list<AllowedDelta>}
     */
    private static function resolveState(array $divergences, array $deltas): array
    {
        $required = array_values(array_filter($divergences, static fn(array $d): bool => $d['kind'] !== 'added'));
        $added = array_values(array_filter($divergences, static fn(array $d): bool => $d['kind'] === 'added'));
        $unallowed = array_values(array_filter(
            $required,
            static function (array $d) use ($deltas): bool {
                foreach ($deltas as $delta) {
                    if (self::deltaCovers($delta, $d['path'])) {
                        return false;
                    }
                }

                return true;
            },
        ));

        if ($unallowed !== []) {
            return ['state' => 'drift', 'divergences' => $unallowed, 'allowedBy' => []];
        }
        if ($required !== []) {
            $allowedBy = array_values(array_filter(
                $deltas,
                static function (array $delta) use ($required): bool {
                    foreach ($required as $d) {
                        if (self::deltaCovers($delta, $d['path'])) {
                            return true;
                        }
                    }

                    return false;
                },
            ));

            return ['state' => 'allowed-delta', 'divergences' => $required, 'allowedBy' => $allowedBy];
        }
        if ($added !== []) {
            return ['state' => 'extra', 'divergences' => $added, 'allowedBy' => []];
        }

        return ['state' => 'match', 'divergences' => [], 'allowedBy' => []];
    }

    /**
     * True if `$delta` whitelists a divergence at `$path` (whole-file, or a path prefix).
     *
     * @param AllowedDelta $delta
     */
    private static function deltaCovers(array $delta, string $path): bool
    {
        $paths = $delta['paths'] ?? [];
        if ($paths === []) {
            return true;
        }
        foreach ($paths as $p) {
            if ($path === $p || str_starts_with($path, $p . '.')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Why a present target file is not read (trellis-php hardening): it resolves outside the repository through a
     * symlink, or it is over {@see self::MAX_TARGET_BYTES}. Neither the link target nor any text is named.
     */
    private static function readRefusal(string $root, string $targetPath): ?string
    {
        if (!Containment::inside($root, $targetPath)) {
            return 'resolves outside the repository; not read';
        }

        return (int) @filesize($targetPath) > self::MAX_TARGET_BYTES
            ? 'is larger than ' . self::MAX_TARGET_BYTES . ' bytes; not read'
            : null;
    }

    /**
     * A whole-file `changed` divergence (exact/text mismatch, or an unparseable target).
     *
     * @return list<Divergence>
     */
    private static function wholeFileChanged(string $detail): array
    {
        return [['path' => '', 'kind' => 'changed', 'detail' => $detail]];
    }

    /**
     * Subset-compare a target parsed by `$parse`; a parse failure is a whole-file drift.
     *
     * @param callable(string): array{0: bool, 1: mixed} $parse
     * @return list<Divergence>
     */
    private static function structuredDivergences(callable $parse, string $label, string $canonText, string $targetText): array
    {
        [$ok, $target] = $parse($targetText);
        if (!$ok) {
            return self::wholeFileChanged(sprintf('target is not valid %s', $label));
        }
        [, $canon] = $parse($canonText);

        return self::subsetDivergences($canon, $target, '');
    }

    /**
     * Subset divergences of `$target` against `$canon` rooted at `$base` (SPEC
     * §11 json/yaml-subset): every canonical object key must be present and
     * deep-equal; target-only keys are reported as `added`; arrays/primitives
     * must match exactly.
     *
     * @return list<Divergence>
     */
    private static function subsetDivergences(mixed $canon, mixed $target, string $base): array
    {
        if ($canon instanceof stdClass && $target instanceof stdClass) {
            $canonVars = get_object_vars($canon);
            $targetVars = get_object_vars($target);
            $out = [];
            foreach (self::objectKeys($canon) as $key) {
                if (!array_key_exists($key, $targetVars)) {
                    $out[] = ['path' => self::childPath($base, $key), 'kind' => 'missing', 'detail' => 'canonical key absent'];
                    continue;
                }
                array_push($out, ...self::subsetDivergences($canonVars[$key], $targetVars[$key], self::childPath($base, $key)));
            }
            foreach (self::objectKeys($target) as $key) {
                if (!array_key_exists($key, $canonVars)) {
                    $out[] = ['path' => self::childPath($base, $key), 'kind' => 'added', 'detail' => 'target-only key'];
                }
            }

            return $out;
        }
        if (self::deepEqual($canon, $target)) {
            return [];
        }
        $where = $base === '' ? 'value' : $base;

        return [['path' => $base, 'kind' => 'changed', 'detail' => sprintf('%s differs from canonical', $where)]];
    }

    /** Structural deep equality over JSON-shaped values (objects, arrays, primitives). */
    private static function deepEqual(mixed $a, mixed $b): bool
    {
        if ((is_int($a) || is_float($a)) && (is_int($b) || is_float($b))) {
            return (float) $a === (float) $b; // JS numbers: 1 === 1.0, NaN !== NaN
        }
        if ($a === $b) {
            return true;
        }
        if (is_array($a) || is_array($b)) {
            return self::arraysEqual($a, $b);
        }
        if ($a instanceof stdClass && $b instanceof stdClass) {
            return self::objectsEqual($a, $b);
        }

        return false;
    }

    /** {@see self::deepEqual()} when either side is an array: both arrays, equal element by element in order. */
    private static function arraysEqual(mixed $a, mixed $b): bool
    {
        if (!is_array($a) || !is_array($b) || count($a) !== count($b)) {
            return false;
        }
        $a = array_values($a);
        $b = array_values($b);
        foreach ($a as $i => $x) {
            if (!self::deepEqual($x, $b[$i])) {
                return false;
            }
        }

        return true;
    }

    /** {@see self::deepEqual()} for two objects: the same keys, each value deeply equal (key order ignored). */
    private static function objectsEqual(stdClass $a, stdClass $b): bool
    {
        $av = get_object_vars($a);
        $bv = get_object_vars($b);
        if (count($av) !== count($bv)) {
            return false;
        }
        foreach ($av as $key => $value) {
            if (!array_key_exists($key, $bv) || !self::deepEqual($value, $bv[$key])) {
                return false;
            }
        }

        return true;
    }

    /**
     * `Object.keys` order: array-index keys ascending first, then the other
     * keys in insertion order (decoded JSON/YAML maps are JS objects upstream).
     *
     * @return list<string>
     */
    private static function objectKeys(stdClass $object): array
    {
        $indexes = [];
        $named = [];
        foreach (array_keys(get_object_vars($object)) as $key) {
            $key = (string) $key;
            if (preg_match('/^(?:0|[1-9][0-9]{0,9})$/D', $key) === 1 && (int) $key < 4294967295) {
                $indexes[] = $key;
            } else {
                $named[] = $key;
            }
        }
        usort($indexes, static fn(string $a, string $b): int => (int) $a <=> (int) $b);

        return [...$indexes, ...$named];
    }

    /** Join a base path and a key into a dotted structural path. */
    private static function childPath(string $base, string $key): string
    {
        return $base === '' ? $key : $base . '.' . $key;
    }

    /**
     * Parse JSON as `JSON.parse` would; `[false, null]` on any parse error
     * (the target may be malformed). Objects decode to `stdClass` so `{}` and
     * `[]` stay distinct.
     *
     * @return array{0: bool, 1: mixed}
     */
    private static function tryParseJson(string $text): array
    {
        try {
            return [true, json_decode($text, false, 100000, JSON_THROW_ON_ERROR)];
        } catch (JsonException) {
            return [false, null];
        }
    }

    /**
     * Parse a single YAML document as js-yaml's `load` would; `[false, null]`
     * on any parse error or when js-yaml finds no document at all and returns
     * `undefined` — after its BOM strip, input of only spaces plus at most one
     * line break. Anything else that is empty (comments only, `---`, blank
     * lines) is an explicit `null` document. Maps decode to `stdClass` so `{}`
     * and `[]` stay distinct.
     *
     * @return array{0: bool, 1: mixed}
     */
    private static function tryParseYaml(string $text): array
    {
        // js-yaml drops a leading byte-order mark; symfony/yaml would keep it in the first key.
        if (str_starts_with($text, "\u{FEFF}")) {
            $text = substr($text, 3);
        }
        if (preg_match('/^ *[\n\r]?$/D', $text) === 1) {
            return [false, null];
        }
        try {
            return [true, Yaml::parse($text, Yaml::PARSE_OBJECT_FOR_MAP)];
        } catch (Throwable) {
            // js-yaml accepts whitespace-only lines holding tabs (YAML separation
            // space); symfony/yaml rejects them as tab indentation. Retry with
            // those lines blanked — only after a failure, so documents symfony
            // already parses are never rewritten.
            $blanked = (string) preg_replace('/^[ \t]+$/m', '', $text);
            if ($blanked === $text) {
                return [false, null];
            }
            try {
                return [true, Yaml::parse($blanked, Yaml::PARSE_OBJECT_FOR_MAP)];
            } catch (Throwable) {
                return [false, null];
            }
        }
    }

    /** Normalize text for the `text` matcher: LF endings, trimmed line ends, no blank edges. */
    private static function normalizeText(string $text): string
    {
        $lines = array_map(
            static fn(string $line): string => (string) preg_replace('/[ \t]+$/D', '', $line),
            explode("\n", (string) preg_replace('/\r\n?/', "\n", $text)),
        );
        while ($lines !== [] && $lines[0] === '') {
            array_shift($lines);
        }
        while ($lines !== [] && $lines[count($lines) - 1] === '') {
            array_pop($lines);
        }

        return implode("\n", $lines);
    }

    /** Normalize a heading for comparison: collapsed whitespace, lower-cased. */
    private static function normalizeHeading(string $text): string
    {
        return mb_strtolower(JsText::collapseWhitespace(JsText::trim($text)), 'UTF-8');
    }

    /**
     * Extract top-level (`##`) section headings outside fenced code blocks, as
     * normalized text. The template matcher works at the major-section
     * granularity: deeper `###`+ subsections are finer structure a repo may
     * reorganize freely.
     *
     * @return list<string>
     */
    private static function sectionHeadings(string $md): array
    {
        $out = [];
        $fenced = false;
        $fence = '/^[' . JsText::WS . ']*```/u';
        $heading = '/^##[' . JsText::WS . ']+(' . JsText::DOT . '+?)[' . JsText::WS . ']*$/uD';
        foreach (explode("\n", $md) as $line) {
            if (preg_match($fence, $line) === 1) {
                $fenced = !$fenced;
                continue;
            }
            if ($fenced) {
                continue;
            }
            if (preg_match($heading, $line, $m) === 1) {
                $out[] = self::normalizeHeading($m[1]);
            }
        }

        return $out;
    }

    /** Build a matcher for a canonical heading; `<<TOKEN>>` placeholders match anything. */
    private static function headingMatcher(string $canonHeading): string
    {
        $parts = preg_split('/<<[^>]*>>/u', $canonHeading) ?: [$canonHeading];
        $pattern = implode(
            JsText::DOT . '*',
            array_map(static fn(string $part): string => preg_quote($part, '/'), $parts),
        );

        return '/^' . $pattern . '$/uD';
    }

    /**
     * True if any target heading satisfies the canonical heading's (token-aware) matcher.
     *
     * @param list<string> $targetHeadings
     */
    private static function hasSection(string $canonHeading, array $targetHeadings): bool
    {
        $re = self::headingMatcher($canonHeading);
        foreach ($targetHeadings as $heading) {
            if (preg_match($re, $heading) === 1) {
                return true;
            }
        }

        return false;
    }

    private static function isScaffold(string $heading): bool
    {
        foreach (self::TEMPLATE_SCAFFOLD as $re) {
            if (preg_match($re, $heading) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Template (section-aware) divergences: every required canonical section
     * must appear in the target; target-only sections are `added`. Scaffolding
     * headings (consumer-removed instructions) are not required.
     *
     * @return list<Divergence>
     */
    private static function templateDivergences(string $canonText, string $targetText): array
    {
        $required = array_values(array_filter(
            self::sectionHeadings($canonText),
            static fn(string $h): bool => !self::isScaffold($h),
        ));
        $targetHeadings = self::sectionHeadings($targetText);
        $out = [];
        foreach ($required as $heading) {
            if (!self::hasSection($heading, $targetHeadings)) {
                $out[] = ['path' => 'section:' . $heading, 'kind' => 'missing', 'detail' => 'required section absent'];
            }
        }
        foreach ($targetHeadings as $heading) {
            if (!in_array($heading, $required, true) && !self::isScaffold($heading)) {
                $out[] = ['path' => 'section:' . $heading, 'kind' => 'added', 'detail' => 'target-only section'];
            }
        }

        return $out;
    }
}
