<?php

declare(strict_types=1);

// Canonical PHP-CS-Fixer baseline: PER Coding Style plus strict types and
// import hygiene. Repo-local rule changes belong in .php-cs-fixer.php, which
// PHP-CS-Fixer reads in preference to this file.

$finder = (new PhpCsFixer\Finder())
    ->in(__DIR__)
    ->exclude(['build', 'coverage', 'var'])
    ->notPath('#(^|/)(Fixtures|__golden__)/#');

return (new PhpCsFixer\Config())
    ->setRiskyAllowed(true)
    ->setRules([
        '@PER-CS' => true,
        '@PER-CS:risky' => true,
        'declare_strict_types' => true,
        'no_unused_imports' => true,
        'ordered_imports' => ['sort_algorithm' => 'alpha'],
        'global_namespace_import' => ['import_classes' => true, 'import_constants' => false, 'import_functions' => false],
    ])
    ->setFinder($finder);
