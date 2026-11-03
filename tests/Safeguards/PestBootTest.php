<?php

declare(strict_types=1);

use Trellis\Safeguards\Context;
use Trellis\Safeguards\PestArch;
use Trellis\Safeguards\PestBoot;
use Trellis\Tests\Safeguards\Support\SafeguardFixtures as F;
use Trellis\Tests\Support\TempDir;

// No upstream test: PestBoot has no upstream file. The files Pest 4's BootFiles loads on every run of tests/ (Pest.php, the
// helpers, the expectations and the datasets), each read as PestArch::loadedProblem() reads it.

beforeEach(function () {
    $this->repo = TempDir::create('trellis-safeguards-');
    $this->problem = fn(): ?string => PestBoot::problem(Context::loadSafeguardContext($this->repo));
});

afterEach(function () {
    TempDir::remove($this->repo);
});

describe('problem', function () {
    test('is null without a tests directory, or with boot files that only extend and configure', function () {
        expect(($this->problem)())->toBeNull();
        F::put($this->repo, 'tests/Pest.php', "<?php\n\npest()->extend(Tests\\TestCase::class)->in('Feature');\n");
        F::put($this->repo, 'tests/Helpers.php', "<?php\n\nfunction login(): void {}\n");
        F::put($this->repo, 'tests/Datasets/Emails.php', "<?php\n\ndataset('emails', ['a@example.com']);\n");
        expect(($this->problem)())->toBeNull();
    });

    test('reads every file Pest loads on every run', function () {
        foreach ([
            'tests/Pest.php' => "<?php\n\nexit(0);\n",
            'tests/Helpers.php' => "<?php\n\nexit(0);\n",
            'tests/Expectations.php' => "<?php\n\nexit(0);\n",
            'tests/Helpers/Auth/Only.php' => "<?php\n\ntest('focus', fn () => expect(1)->toBe(1))->only();\n",
            'tests/Expectations/Strings.php' => "<?php\n\nexit(0);\n",
            'tests/Datasets/Users.php' => "<?php\n\nexit(0);\n",
            'tests/Datasets.php' => "<?php\n\nexit(0);\n",
            'tests/Unit/Datasets.php' => "<?php\n\nexit(0);\n",
            'tests/Feature/Datasets/Orders/Big.php' => "<?php\n\nexit(0);\n",
        ] as $file => $text) {
            $repo = TempDir::create('trellis-safeguards-');
            F::put($repo, $file, $text);
            expect(PestBoot::problem(Context::loadSafeguardContext($repo)))->toStartWith("{$file} has '")->toEndWith(', which may skip, filter or end the tests');
            TempDir::remove($repo);
        }
        F::put($this->repo, 'tests/Helpers.php', "<?php\n\nuses()->beforeEach(fn () => \$this->markTestSkipped('slow'))->in(__DIR__);\n");
        expect(($this->problem)())->toBe("tests/Helpers.php has 'markTestSkipped', which may skip, filter or end the tests");
    });

    test('leaves alone the files Pest does not load on every run', function () {
        foreach ([
            'tests/Helpers/notes.txt', 'tests/Unit/HelpersTest.php', 'tests/Feature/Helpers.php', 'tests/Unit/datasets/Users.php',
            'tests/Unit/MyDatasets.php', 'tests/Datasets/readme.md', 'src/Helpers.php',
        ] as $file) {
            F::put($this->repo, $file, "<?php\n\nexit(0);\n");
        }
        expect(($this->problem)())->toBeNull();
    });

    test('is a problem when a boot file or the files Pest loads are not read', function () {
        F::put($this->repo, 'tests/Pest.php', "<?php\n\n// " . str_repeat('x', PestArch::MAX_BYTES));
        expect(($this->problem)())->toBe('tests/Pest.php is not read');
        F::put($this->repo, 'tests/Pest.php', "<?php\n");
        for ($i = 0; $i <= PestBoot::MAX_FILES; $i++) {
            F::put($this->repo, sprintf('tests/Helpers/H%02d.php', $i), "<?php\n");
        }
        expect(($this->problem)())->toBe('Pest loads more than ' . PestBoot::MAX_FILES . ' files below tests/ on every run, which are not read');
    });

    test('is worked out once per context', function () {
        $ctx = Context::loadSafeguardContext($this->repo);
        expect(PestBoot::problem($ctx))->toBeNull();
        F::put($this->repo, 'tests/Pest.php', "<?php\n\nexit(0);\n");
        expect(PestBoot::problem($ctx))->toBeNull()
            ->and(($this->problem)())->toBe("tests/Pest.php has 'exit', which may skip, filter or end the tests");
    });
});
