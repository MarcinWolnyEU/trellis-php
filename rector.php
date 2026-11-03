<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\Cast\RecastingRemovalRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUnusedPublicMethodParameterRector;
use Rector\DeadCode\Rector\Node\RemoveNonExistingVarAnnotationRector;

// Rector for `composer check:rector` (code-quality-check): the dead-code set
// over the product source and the gate scripts, as a dry run that fails when
// a rule would change a file. Apply with `vendor/bin/rector process`, and
// review each hunk: a change is kept only when it preserves behaviour on
// native types or on values that are provably of the type, never on a PHPDoc
// type alone (docs/parity/tooling.md).
return RectorConfig::configure()
    ->withPaths([__DIR__ . '/src', __DIR__ . '/scripts'])
    ->withPreparedSets(deadCode: true)
    ->withSkip([
        // `(int) mb_ord(…)` in Re2Syntax::character(): PHPStan infers `int`,
        // but mb_ord() returns false for an invalid UTF-8 sequence, and the
        // cast turns that into 0. The cast stays.
        RecastingRemovalRector::class => [__DIR__ . '/src/Safeguards/Re2Syntax.php'],
        // An inline `@var` above a `return` is not dead: PHPStan reads it as
        // the type of the returned value. Without it SchemaCache::get() fails
        // level 8 (returns Schema, not T) and the SafeParseResult::$data
        // returns (mixed) fail the canonical level 9.
        RemoveNonExistingVarAnnotationRector::class,
        // Public signatures are upstream ports (docs/porting/conventions.md
        // §2) and the SDK surface: an unused public parameter stays.
        RemoveUnusedPublicMethodParameterRector::class,
    ])
    ->withCache(__DIR__ . '/build/rector');
