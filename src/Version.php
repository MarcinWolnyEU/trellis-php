<?php

declare(strict_types=1);

namespace Trellis;

/**
 * Public library version, held in lockstep with the release tag (SPEC §13).
 *
 * trellis-php 1.0.1 tracks upstream TypeScript trellis 0.3.0 (ported at
 * commit 5dc9442, synced with upstream main through 9647202); see the
 * "Upstream sync" section of docs/ts-php-parity.md.
 */
final class Version
{
    public const VERSION = '1.0.1';
}
