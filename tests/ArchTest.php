<?php

declare(strict_types=1);

use Trellis\Tests\Support\ArchRules;

// No upstream test: trellis-php's layering (CLAUDE.md "Architecture", AGENTS.md "Architecture discipline",
// docs/architecture.mmd), as Pest arch rules over src/. Each rule is ArchRules::forbid(): one subject
// namespace per expectation, `->not->toUse([...])`, after a check that every namespace it names has
// classes. tests/ArchCanaryTest.php shows that this form flags a planted violation and why the shorter
// spellings are not used. The module lists are read from src/, so a new module is covered.

arch('the core never uses the CLI or the SDK', function () {
    foreach (ArchRules::core() as $module) {
        ArchRules::forbid($module, ['Trellis\Cli', 'Trellis\Client']);
    }
});

arch('the CLI and the SDK are separate pass-throughs over the core', function () {
    ArchRules::forbid('Trellis\Cli', ['Trellis\Client']);
    ArchRules::forbid('Trellis\Client', ['Trellis\Cli']);
});

arch('Support depends on no other module', function () {
    ArchRules::forbid('Trellis\Support', ArchRules::except('Trellis\Support'));
});

arch('only the CLI uses symfony/console', function () {
    foreach (ArchRules::except('Trellis\Cli') as $module) {
        ArchRules::forbid($module, ['Symfony\Component\Console']);
    }
});

arch('only the shared parse layer and the metrics over its nodes use nikic/php-parser', function () {
    foreach (ArchRules::except('Trellis\Syntax', 'Trellis\Metrics') as $module) {
        ArchRules::forbid($module, ['PhpParser']);
    }
});

arch('scoring is a pure function of the contracts', function () {
    ArchRules::forbid('Trellis\Scoring', ArchRules::except('Trellis\Scoring', 'Trellis\Contract', 'Trellis\Support'));
});

arch('the contracts use nothing but Support and the version', function () {
    ArchRules::forbid('Trellis\Contract', ArchRules::except('Trellis\Contract', 'Trellis\Support', 'Trellis\Version'));
});

arch('the measurement pass never reaches configuration, policy, history, reports, fleet or standards', function () {
    $outside = ['Trellis\Audit', 'Trellis\Compare', 'Trellis\Config', 'Trellis\Fleet', 'Trellis\History', 'Trellis\Report', 'Trellis\Standards', 'Trellis\Store'];
    foreach (['Trellis\Analysis', 'Trellis\Discovery', 'Trellis\Syntax', 'Trellis\Metrics', 'Trellis\Safeguards', 'Trellis\Scoring'] as $module) {
        ArchRules::forbid($module, $outside);
    }
});

arch('the pipeline runs one way: discovery, parsing, metrics, then the analyzer registry', function () {
    ArchRules::forbid('Trellis\Discovery', ['Trellis\Syntax', 'Trellis\Metrics', 'Trellis\Analysis']);
    ArchRules::forbid('Trellis\Syntax', ['Trellis\Metrics', 'Trellis\Analysis']);
    ArchRules::forbid('Trellis\Metrics', ['Trellis\Analysis']);
});
