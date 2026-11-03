<?php

declare(strict_types=1);

namespace Trellis\Guides;

/**
 * Port of src/guides/index.ts (SPEC §12) — the read-only bundled task guides.
 *
 * The cleanup workflow is canonical in {@see Cleanup::CLEANUP_GUIDE}.
 * `getGuide`, the thin CLI `trellis guide <name>`, and the SDK `guide(name)`
 * share that content. Reading guidance needs no target and performs no
 * workspace I/O or command execution. Unknown names fail with the supported
 * names. Human/Markdown output is the guide text; JSON and the SDK return
 * `{name, content}` — the plain array this class returns.
 *
 * @phpstan-type Guide array{name: 'cleanup', content: string}
 */
final class Guides
{
    /** Supported guide names, in display order. */
    public const GUIDE_NAMES = ['cleanup'];

    /**
     * Return bundled instructions without reading a workspace or executing commands.
     *
     * @return Guide
     * @throws GuideError for an unknown guide name
     */
    public static function getGuide(string $name): array
    {
        if ($name !== 'cleanup') {
            throw new GuideError('Unknown guide. Supported guides: ' . implode(', ', self::GUIDE_NAMES) . '.');
        }

        return ['name' => $name, 'content' => Cleanup::CLEANUP_GUIDE];
    }
}
