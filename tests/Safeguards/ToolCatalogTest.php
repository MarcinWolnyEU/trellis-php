<?php

declare(strict_types=1);

use Trellis\Safeguards\PestArch;
use Trellis\Safeguards\ToolCatalog;
use Trellis\Tests\Safeguards\Support\Recognition;

// No upstream test: ToolCatalog has no upstream file. The accept/reject table
// pins the command shapes of each tool that has a command; the tools without
// one (PHPat, Pest arch, Scrutinizer, Roave advisories) are pinned by what
// stands for it.

/** @return array<string, array{accept: list<string>, reject: list<string>}> */
function catalogTable(): array
{
    return [
        'deptrac' => [
            'accept' => ['deptrac', 'vendor/bin/deptrac analyse', 'deptrac analyze --config-file=x', 'deptrac.phar', 'tools/deptrac --no-cache'],
            'reject' => ['deptrac init', 'deptrac debug:layer x', 'deptrac/deptrac', 'deptrac --version'],
        ],
        'mago guard' => [
            'accept' => ['mago guard', 'vendor/bin/mago --workspace src guard --structural'],
            'reject' => ['mago lint'],
        ],
        'composer validate' => [
            'accept' => [
                'composer validate --strict', '@composer validate', 'php composer.phar validate',
                'composer --no-interaction validate', 'composer check-platform-reqs',
            ],
            'reject' => ['composer run validate', 'composer -d x validate'],
        ],
        'composer-normalize' => [
            'accept' => ['composer normalize --dry-run', '@composer normalize', 'composer-normalize', 'composer-normalize.phar --dry-run'],
            'reject' => ['composer require ergebnis/composer-normalize', 'composer run normalize'],
        ],
        'composer-require-checker' => [
            'accept' => ['composer-require-checker check composer.json', 'vendor/bin/composer-require-checker'],
            'reject' => ['composer require maglnet/composer-require-checker', 'composer-require-checker list'],
        ],
        'composer-unused' => [
            'accept' => ['vendor/bin/composer-unused --no-progress', 'composer-unused'],
            'reject' => ['composer-unused debug:consumed-symbols'],
        ],
        'validate-prefer-lowest' => [
            'accept' => ['vendor/bin/validate-prefer-lowest', 'validate-prefer-lowest -m'],
            'reject' => ['composer update --prefer-lowest'],
        ],
        'composer audit' => [
            'accept' => ['composer audit', '@composer audit', 'php composer.phar audit --locked', 'composer --no-interaction audit'],
            'reject' => ['composer run audit'],
        ],
        'ZAP' => [
            'accept' => [
                'zap-baseline.py -t url', 'zap-full-scan.py -t x', 'zap-api-scan.py -t x -f openapi',
                '/zap/zap.sh -cmd -quickurl x', 'zap.sh -cmd',
            ],
            'reject' => ['zap.sh', 'zap-baseline.pyc'],
        ],
        'sqlmap' => [
            'accept' => ['sqlmap -u url', 'python sqlmap.py -u url', 'python3 sqlmap/sqlmap.py --batch -r req'],
            'reject' => ['pip install sqlmap', 'sqlmap', 'sqlmap --version'],
        ],
        'rector' => [
            'accept' => ['rector', 'vendor/bin/rector process --dry-run', 'rector --dry-run', 'rector process src'],
            'reject' => ['rector list-rules', 'rector init', 'rector setup-ci', 'rector custom-rule', 'rector/rector'],
        ],
        'phpmetrics' => [
            'accept' => ['phpmetrics --report-html=x src', 'vendor/bin/phpmetrics src'],
            'reject' => ['phpmetrics --version', 'phpmetrics/phpmetrics'],
        ],
        'phpqa' => [
            'accept' => ['vendor/bin/phpqa --report', 'phpqa'],
            'reject' => ['edgedesign/phpqa'],
        ],
        'php-semver-checker' => [
            'accept' => ['php-semver-checker compare a b'],
            'reject' => ['php-semver-checker'],
        ],
        'code climate' => [
            'accept' => ['codeclimate analyze'],
            'reject' => ['codeclimate init', 'codeclimate validate-config'],
        ],
        'phpbench' => [
            'accept' => ['vendor/bin/phpbench run --assert=x', 'phpbench run'],
            'reject' => ['phpbench', 'phpbench report'],
        ],
        'blackfire' => [
            'accept' => ['blackfire run php x.php', 'blackfire curl https://x'],
            'reject' => ['blackfire doctor', 'blackfire agent:start', 'blackfire-agent'],
        ],
    ];
}

describe('tools', function () {
    test('lists every tool under one of the five catalog ids', function () {
        foreach (ToolCatalog::tools() as $tool) {
            expect(ToolCatalog::IDS)->toContain($tool['id']);
        }
        expect(array_values(array_unique(array_column(ToolCatalog::tools(), 'id'))))->toBe(ToolCatalog::IDS);
    });

    test('gives each tool a unique name', function () {
        $names = array_column(ToolCatalog::tools(), 'tool');
        expect($names)->toBe(array_values(array_unique($names)));
    });

    foreach (catalogTable() as $name => $rows) {
        test("recognizes the {$name} command shapes and rejects the lookalikes", function () use ($name, $rows) {
            expect(Recognition::byToolEach($name, $rows['accept']))->toBe(array_fill_keys($rows['accept'], true))
                ->and(Recognition::byToolEach($name, $rows['reject']))->toBe(array_fill_keys($rows['reject'], false));
        });
    }

    test('matches the ZAP actions but not its shared library', function () {
        $zap = array_values(array_filter(ToolCatalog::tools(), static fn(array $t): bool => $t['tool'] === 'ZAP'))[0];
        $matches = static function (string $uses) use ($zap): bool {
            foreach ($zap['actions'] as $regex) {
                if (preg_match($regex, $uses) === 1) {
                    return true;
                }
            }

            return false;
        };
        expect($matches('zaproxy/action-baseline@v0.15.0'))->toBeTrue()
            ->and($matches('zaproxy/action-full-scan@v0.12.0'))->toBeTrue()
            ->and($matches('zaproxy/action-api-scan@v0.9.0'))->toBeTrue()
            ->and($matches('zaproxy/actions-common@main'))->toBeFalse();
    });

    test('keeps PHPat, Pest arch, Scrutinizer and Roave advisories without a command of their own', function () {
        $byName = array_column(ToolCatalog::tools(), null, 'tool');
        expect($byName['phpat']['command'])->toBeNull()
            ->and($byName['phpat']['wiredBy'])->toBe('phpstan-analyse')
            ->and($byName['Pest arch']['command'])->toBeNull()
            ->and($byName['Pest arch']['wiredBy'])->toBe('pest-run')
            ->and(array_column($byName['Pest arch']['configs'], 'path'))->toBe(PestArch::PATHS)
            ->and(array_unique(array_column($byName['Pest arch']['configs'], 'format')))->toBe(['pest-arch'])
            ->and($byName['scrutinizer']['command'])->toBeNull()
            ->and($byName['roave/security-advisories']['packages'])->toBe(['roave/security-advisories']);
    });
});
