<?php

declare(strict_types=1);

use ComposerUnused\ComposerUnused\Configuration\Configuration;

// composer-unused configuration for `composer check:deps` (the peer of
// upstream's `knip --dependencies`). No filters: every declared `require`
// package is used by src/ (symfony/console by src/Cli). Add a NamedFilter
// here only with a justification — composer-unused fails on filters that no
// longer match an unused package (zombies), so stale entries surface.
return static fn(Configuration $config): Configuration => $config;
