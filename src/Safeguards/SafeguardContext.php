<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

use Trellis\Support\Path;

/**
 * Port of the `SafeguardContext` interface of src/safeguards/types.ts and
 * the file probes of src/safeguards/context.ts (SPEC §5.5).
 *
 * Everything an inspector needs: the composer manifest, the CI configurations, the
 * companion `package.json` keys, and read-only file probes below the root.
 * Internal to the safeguard pass (never crosses the JSON boundary), hence a
 * value object rather than an array. Built by
 * {@see Context::loadSafeguardContext()}.
 *
 * The root manifest's location ({@see self::MANIFEST_PATH}) lives here, where
 * {@see self::manifestPath()} falls back to it; the loader re-exports it as
 * {@see Context::MANIFEST_PATH}, so the value object does not depend on its
 * loader.
 */
final readonly class SafeguardContext
{
    /** The root composer manifest, relative to the audited root (peer of upstream's `package.json`). */
    public const MANIFEST_PATH = 'composer.json';

    /**
     * @param string $root absolute audited root
     * @param array{path: string, scripts: list<array{name: string, body: string, line: int, commands: list<string>}>, gitHooksConfig: bool, installedDirs: list<string>, requires: array<string, int>, parseError?: string}|null $manifest
     *        the root `composer.json`, or `null` when none exists; `requires` maps each package of `require` /
     *        `require-dev` to the 1-based line of its key
     * @param list<array{path: string, commands: list<array{text: string, line: int}>, uses: list<string>, nonGating?: list<array{text: string, line: int, why?: string}>, nonGatingUses?: list<string>}> $workflows
     *        every CI configuration (GitHub Actions first, then the other providers of {@see CiConfigs}) under the
     *        documented subset, as commands and `uses` values (`nonGating`, `nonGatingUses`: what runs but cannot fail the build, each command with its `why` when known)
     * @param array{path: string, huskyConfig: bool, jscpdConfig: bool, prepare?: string}|null $companion
     *        the declarative keys of a parseable root `package.json`, if any
     * @param list<string> $installedDirs repo-relative dirs populated by dependency installs (never verified)
     * @param list<array{path: string, provider: string, issue?: string, externals: list<string>}> $ciConfigs
     *        one entry per CI file (GitHub workflows included, with no `issue`): its provider, why its commands could
     *        not be read (`issue`), and the constructs that pull in commands from elsewhere and are not followed
     */
    public function __construct(
        public string $root,
        public ?array $manifest,
        public array $workflows,
        public ?array $companion = null,
        public array $installedDirs = Shell::DEFAULT_INSTALLED_DIRS,
        public array $ciConfigs = [],
    ) {}

    /** True when `$rel` names an existing file below the root. */
    public function fileExists(string $rel): bool
    {
        $abs = $this->absolute($rel);

        return $abs !== null && is_file($abs);
    }

    /** True when `$rel` names an existing file **or directory** below the root (reference targets). */
    public function pathExists(string $rel): bool
    {
        $abs = $this->absolute($rel);

        return $abs !== null && file_exists($abs);
    }

    /**
     * True when `$rel` exists but resolves (through a symlink) to a place outside the root, or is a symlink that resolves
     * nowhere (so a level does not change when the target outside is deleted): such a file is not committed content of this
     * repository, so it can not decide a level.
     */
    public function escapes(string $rel): bool
    {
        return $this->escapeReason($rel) !== null;
    }

    /**
     * Why {@see self::escapes()} is true, as a clause for a note, or `null`: the file resolves (through a symlink) outside the
     * root, or it is a symlink that resolves to no file at all (wherever it points, it can not be told apart from one whose
     * target outside was deleted).
     */
    public function escapeReason(string $rel): ?string
    {
        $abs = $this->absolute($rel);
        if ($abs === null) {
            return null;
        }
        if (is_link($abs) && !file_exists($abs)) {
            return ConfigText::DANGLING;
        }

        return file_exists($abs) && !ConfigText::inside($this->root, $abs) ? ConfigText::OUTSIDE : null;
    }

    /** Why `$rel`, though it exists, is not read (outside the root, or too large): a clause for a note; `null` when it is read. */
    public function refusal(string $rel): ?string
    {
        return ConfigText::refusal($this->root, $rel);
    }

    /** Read a file as UTF-8 text; `null` when absent, unreadable, too large, outside the root or not valid UTF-8 (see {@see self::refusal()}). */
    public function readText(string $rel): ?string
    {
        return ConfigText::read($this->root, $rel);
    }

    /** {@see self::readText()} for a file its consumer decodes like Node (invalid bytes replaced by U+FFFD): the text, never refused for its bytes. */
    public function readLossyText(string $rel): ?string
    {
        return ConfigText::readLossy($this->root, $rel);
    }

    /**
     * The manifest's located scripts (empty without a parseable manifest).
     *
     * @return list<array{name: string, body: string, line: int, commands: list<string>}>
     */
    public function scripts(): array
    {
        return $this->manifest['scripts'] ?? [];
    }

    /** The manifest path findings and locations point at. */
    public function manifestPath(): string
    {
        return $this->manifest['path'] ?? self::MANIFEST_PATH;
    }

    private function absolute(string $rel): ?string
    {
        if ($rel === '' || str_contains($rel, "\0")) {
            return null;
        }

        return Path::join($this->root, $rel);
    }
}
