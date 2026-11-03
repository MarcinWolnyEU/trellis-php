<?php

declare(strict_types=1);

namespace Trellis\Tests\Standards\BrandTest;

use Trellis\Standards\Brand;
use Trellis\Support\BoundedRead;
use Trellis\Support\Path;
use Trellis\Tests\Safeguards\Support\Links;
use Trellis\Tests\Support\TempDir;

/** Port of src/standards/brand.test.ts, with a Composer/symfony-console fixture repo. */

const README = <<<'MD'
# ledger
[![Packagist](https://img.shields.io/packagist/v/acme/ledger-cli)](https://packagist.org/packages/acme/ledger-cli)
[![CI](https://github.com/acme/ledger/actions/workflows/ci.yml/badge.svg)](https://github.com/acme/ledger/actions/workflows/ci.yml)
[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg)](LICENSE)

MD;

/** One registration per symfony/console form the check recognizes. */
const COMMANDS = <<<'PHP'
<?php

declare(strict_types=1);

namespace Acme\Ledger\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;

#[AsCommand(name: 'prime', description: 'Print agent context')]
final class PrimeCommand extends Command
{
}

final class OnboardCommand extends Command
{
    protected function configure(): void
    {
        $this->setName('onboard');
    }
}

$setup = new Command('setup');
$claude = new Command('setup:claude');
PHP;

function writeComposer(string $root, array $composer): void
{
    file_put_contents($root . '/composer.json', json_encode($composer, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

/** Write a fully conforming repo into `$root`. */
function seedConforming(string $root): void
{
    writeComposer($root, [
        'name' => 'acme/ledger-cli',
        'description' => 'Git-native ledger for AI agents',
        'bin' => ['bin/ledger', 'bin/lg'],
    ]);
    TempDir::write($root, [
        'README.md' => README,
        'src/Command/All.php' => COMMANDS,
    ]);
}

/** The findings of a brand check over `$root`. */
function findings(string $root): array
{
    return Brand::checkBrand($root)['findings'];
}

describe('checkBrand', function () {
    beforeEach(function () {
        $this->root = TempDir::create('trellis-brand-');
        seedConforming($this->root);
    });

    afterEach(function () {
        TempDir::remove($this->root);
    });

    test('reports no findings for a conforming repo', function () {
        $report = Brand::checkBrand($this->root);
        expect($report['findings'])->toBe([])
            ->and($report['rules'])->toBe(Brand::BRAND_RULES)
            ->and($report['rules'])->toBe(['bin-pair', 'description', 'readme-badges', 'commands'])
            ->and($report['repo'])->toBe(Path::basename($this->root));
    });

    test('never reads a src file over the size cap (trellis-php hardening)', function () {
        unlink($this->root . '/src/Command/All.php');
        TempDir::write($this->root, ['src/Command/All.php' => COMMANDS . str_repeat("//\n", intdiv(Brand::MAX_SOURCE_BYTES, 3) + 1)]);
        expect(array_column(findings($this->root), 'rule'))->toBe(['commands']);
    });

    test('flags a bin without the long name', function () {
        writeComposer($this->root, ['name' => 'acme/ledger-cli', 'description' => 'x', 'bin' => ['bin/lg']]);
        expect(findings($this->root))->toBe([
            ['rule' => 'bin-pair', 'detail' => 'bin lacks the long name "ledger" (has: lg)'],
        ]);
    });

    test('flags a long name with no short alias', function () {
        writeComposer($this->root, ['name' => 'acme/roots-cli', 'description' => 'x', 'bin' => 'bin/roots']);
        expect(array_column(findings($this->root), 'rule'))->toBe(['bin-pair'])
            ->and(findings($this->root)[0]['detail'])->toBe('bin "roots" has no short alias');
    });

    test('derives the long name by stripping trailing -php and -cli suffixes', function () {
        writeComposer($this->root, ['name' => 'marcinwolnyeu/trellis-php', 'description' => 'x', 'bin' => ['bin/trellis', 'bin/tr']]);
        expect(findings($this->root))->toBe([]);
        writeComposer($this->root, ['name' => 'marcinwolnyeu/trellis-php', 'description' => 'x', 'bin' => ['bin/trellis']]);
        expect(findings($this->root))->toBe([['rule' => 'bin-pair', 'detail' => 'bin "trellis" has no short alias']]);
        writeComposer($this->root, ['name' => 'acme/ledger-cli-php', 'description' => 'x', 'bin' => ['bin/ledger-cli']]);
        expect(findings($this->root))->toBe([
            ['rule' => 'bin-pair', 'detail' => 'bin lacks the long name "ledger" (has: ledger-cli)'],
        ]);
        writeComposer($this->root, ['name' => 'acme/phpledger', 'description' => 'x', 'bin' => ['bin/phpledger', 'bin/pl']]);
        expect(findings($this->root))->toBe([]);
    });

    test('reads bin names as Composer links them: basenames, deduplicated', function () {
        writeComposer($this->root, [
            'name' => 'acme/ledger-cli',
            'description' => 'x',
            'bin' => ['bin/ledger', 'scripts/ledger'],
        ]);
        expect(findings($this->root))->toBe([['rule' => 'bin-pair', 'detail' => 'bin "ledger" has no short alias']]);
        writeComposer($this->root, ['name' => 'acme/ledger-cli', 'description' => 'x']);
        expect(findings($this->root)[0]['detail'])->toBe('bin lacks the long name "ledger" (has: none)');
    });

    test('flags an emoji or missing description', function () {
        $bin = ['bin/mulch', 'bin/ml'];
        writeComposer($this->root, ['name' => 'acme/mulch-cli', 'description' => 'Let agents grow 🌱', 'bin' => $bin]);
        expect(findings($this->root)[0]['detail'])->toContain('emoji');
        writeComposer($this->root, ['name' => 'acme/mulch-cli', 'bin' => $bin]);
        expect(findings($this->root)[0]['detail'])->toBe('composer.json has no description');
        writeComposer($this->root, ['name' => 'acme/mulch-cli', 'description' => "two\nlines", 'bin' => $bin]);
        expect(findings($this->root)[0]['detail'])->toBe('description spans more than one line');
    });

    test('flags missing README badges by name', function () {
        file_put_contents($this->root . '/README.md', implode("\n", array_slice(explode("\n", README), 0, 2)));
        expect(findings($this->root))->toBe([
            ['rule' => 'readme-badges', 'detail' => 'README.md lacks badges: CI, license'],
        ]);
        unlink($this->root . '/README.md');
        expect(findings($this->root)[0]['detail'])->toBe('README.md is missing');
    });

    test('accepts the Packagist license badge and rejects the npm version badge', function () {
        file_put_contents($this->root . '/README.md', implode("\n", [
            '[![npm](https://img.shields.io/npm/v/@acme/ledger-cli)](https://npmjs.com)',
            '[![CI](https://github.com/acme/ledger/actions/workflows/ci.yml/badge.svg)](x)',
            '[![License](https://img.shields.io/packagist/l/acme/ledger-cli)](LICENSE)',
        ]));
        expect(findings($this->root))->toBe([
            ['rule' => 'readme-badges', 'detail' => 'README.md lacks badges: Packagist'],
        ]);
    });

    test('flags unregistered commands, ignoring test files and directories', function () {
        TempDir::write($this->root, [
            'src/Command/All.php' => "<?php\n#[AsCommand('prime')]\nfinal class Prime {}\n",
            'src/Command/AllTest.php' => COMMANDS,
            'src/tests/Fixture.php' => COMMANDS,
            'src/vendor/acme/Cmd.php' => COMMANDS,
        ]);
        expect(findings($this->root))->toBe([
            ['rule' => 'commands', 'detail' => 'src/ registers no command: onboard, setup'],
        ]);
    });

    test('recognizes every symfony/console registration form', function () {
        $forms = [
            "#[AsCommand(name: 'onboard')]",
            "#[AsCommand('onboard', 'Onboard an agent')]",
            "#[\\Symfony\\Component\\Console\\Attribute\\AsCommand(description: 'x', name: \"onboard\")]",
            "\$command->setName('onboard');",
            "new \\Symfony\\Component\\Console\\Command\\Command('onboard');",
            "new Command(name: 'onboard');",
            "protected static \$defaultName = 'onboard';",
            "protected static ?string \$defaultName = 'onboard';",
        ];
        foreach ($forms as $form) {
            TempDir::write($this->root, ['src/Command/All.php' => "<?php\n{$form}\n\$a = new Command('prime');\n\$b = new Command('setup');\n"]);
            expect(findings($this->root))->toBe([]);
        }
    });

    test('does not mistake look-alike calls for registrations', function () {
        TempDir::write($this->root, ['src/Command/All.php' => implode("\n", [
            '<?php',
            "\$container->register('prime');",
            "new FooCommand('onboard');",
            "\$x->setNameOf('setup');",
            "\$y = 'primer';",
        ])]);
        expect(findings($this->root))->toBe([
            ['rule' => 'commands', 'detail' => 'src/ registers no command: prime, onboard, setup'],
        ]);
    });

    test('reports every rule for an empty directory without throwing', function () {
        $empty = TempDir::create('trellis-brand-empty-');
        try {
            expect(array_column(findings($empty), 'rule'))->toBe(Brand::BRAND_RULES)
                ->and(findings($empty)[0]['detail'])->toBe('composer.json is missing or invalid');
        } finally {
            TempDir::remove($empty);
        }
    });

    test('never reads a composer.json or README.md that links out of the repository (trellis-php hardening)', function () {
        $outside = TempDir::create('trellis-brand-outside-');
        try {
            writeComposer($outside, ['name' => 'secret/TOPSECRET-cli', 'description' => 'leak 🔑 s3cr3t', 'bin' => ['bin/HUNTER2']]);
            file_put_contents($outside . '/README.md', README);
            unlink($this->root . '/composer.json');
            unlink($this->root . '/README.md');
            Links::orSkip($outside . '/composer.json', $this->root . '/composer.json');
            Links::orSkip($outside . '/README.md', $this->root . '/README.md');

            $refused = static fn(string $name): string => sprintf(
                '%s is not read: it resolves outside the repository or is larger than %d bytes',
                $name,
                BoundedRead::MAX_BYTES,
            );
            expect(findings($this->root))->toBe([
                ['rule' => 'bin-pair', 'detail' => $refused('composer.json')],
                ['rule' => 'description', 'detail' => $refused('composer.json')],
                ['rule' => 'readme-badges', 'detail' => $refused('README.md')],
            ]);
        } finally {
            TempDir::remove($outside);
        }
    });

    test('never reads a composer.json larger than the cap (trellis-php hardening)', function () {
        file_put_contents($this->root . '/composer.json', '{"name": "acme/ledger-cli", "pad": "' . str_repeat('x', BoundedRead::MAX_BYTES) . '"}');
        expect(array_column(findings($this->root), 'detail'))->toBe([
            sprintf('composer.json is not read: it resolves outside the repository or is larger than %d bytes', BoundedRead::MAX_BYTES),
            sprintf('composer.json is not read: it resolves outside the repository or is larger than %d bytes', BoundedRead::MAX_BYTES),
        ]);
    });

    test('treats invalid composer.json as missing and never executes repository code', function () {
        file_put_contents($this->root . '/composer.json', '{ not json');
        $marker = $this->root . '/executed.txt';
        TempDir::write($this->root, [
            'src/Command/All.php' => COMMANDS . "\nfile_put_contents(" . var_export($marker, true) . ", 'ran');\n",
        ]);
        expect(array_column(findings($this->root), 'detail'))->toBe([
            'composer.json is missing or invalid',
            'composer.json is missing or invalid',
        ])
            ->and(file_exists($marker))->toBeFalse();
    });
});
