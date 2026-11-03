<?php

declare(strict_types=1);

// Repo-local PHP-CS-Fixer configuration (read in preference to the
// canonical .php-cs-fixer.dist.php). Rules stay exactly canonical; only the
// path scope is trellis-php's own:
//   - corpus/ holds the fixed validation fixtures (intentional clones,
//     erosion, cycles and a deliberate parse failure) — audit inputs, not
//     product source, and never reformatted;
//   - bin/trellis is PHP without a .php suffix, so it is appended explicitly.

/** @var PhpCsFixer\Config $config */
$config = require __DIR__ . '/.php-cs-fixer.dist.php';

/** @var PhpCsFixer\Finder $finder */
$finder = $config->getFinder();
$finder
    ->exclude(['corpus'])
    ->append([__DIR__ . '/bin/trellis']);

return $config;
