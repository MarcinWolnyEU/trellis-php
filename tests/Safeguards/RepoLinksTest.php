<?php

declare(strict_types=1);

use Trellis\Safeguards\ConfigText;
use Trellis\Tests\Safeguards\Support\Links;
use Trellis\Tests\Safeguards\Support\SafeguardFixtures as F;
use Trellis\Tests\Support\TempDir;

// No upstream test: symbolic links and what they resolve to. No read leaves the repository, a file outside it decides no level, a
// link that resolves to no file is unknown and never absent, and a link that stays inside the repository is read like a file.
// A test that needs a link is skipped where the platform cannot make one (Windows without the privilege).

beforeEach(function () {
    $this->repo = TempDir::create('trellis-safeguards-');
    $this->outside = TempDir::create('trellis-safeguards-outside-');
    $this->result = fn(string $id): array => F::result($this->repo, $id);
    ConfigText::resetBudget();
});

afterEach(function () {
    // links go first: a dangling one can not be chmod-ed, which is how TempDir::remove() clears a file
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->repo, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
        if ($item->isLink()) {
            unlink($item->getPathname());
        }
    }
    TempDir::remove($this->repo);
    TempDir::remove($this->outside);
    ConfigText::resetBudget();
});

describe('no read leaves the repository', function () {
    test('inside() compares resolved paths and not prefixes', function () {
        mkdir($this->repo . '/sub', 0777, true);
        file_put_contents($this->repo . '/sub/a', 'x');
        expect(ConfigText::inside($this->repo, $this->repo . '/sub/a'))->toBeTrue()
            ->and(ConfigText::inside($this->repo, $this->outside))->toBeFalse()
            ->and(ConfigText::inside($this->repo, $this->repo . '/missing'))->toBeFalse()
            ->and(ConfigText::inside($this->repo . '/sub', $this->repo . '/sub-other'))->toBeFalse();
    });

    test('no read in the safeguards is made without the containment check', function () {
        $reads = [];
        foreach (glob(dirname(__DIR__, 2) . '/src/Safeguards/*.php') ?: [] as $file) {
            preg_match_all('~(?<![\w>:])(file_get_contents|scandir|glob|fopen|file|readfile|opendir)\((?!s\))~', (string) file_get_contents($file), $matches);
            foreach ($matches[1] as $function) {
                $reads[basename($file)][] = $function;
            }
        }
        // every file is read by ConfigText, behind inside(); the two listings are of the workflows directory, once it resolves inside
        // the root (Context), of the directories of a path below the root, a link only when it resolves inside it (CiFiles::exact()), and of
        // tests/ and the directories below it, each once it resolves inside the root, a link below it never followed (PestBoot)
        expect($reads)->toBe(['CiFiles.php' => ['scandir'], 'ConfigText.php' => ['file_get_contents'], 'Context.php' => ['scandir'], 'PestBoot.php' => ['scandir']]);
    });

    test('a .gitlab-ci.yml that is a symlink to a file outside is an issue naming no target', function () {
        file_put_contents($this->outside . '/credentials', "[default]\naws_access_key_id = AKIAIOSFODNN7EXAMPLE\n");
        Links::orSkip($this->outside . '/credentials', $this->repo . '/.gitlab-ci.yml');
        $pipeline = ($this->result)('ci-pipeline');
        expect($pipeline['evidence'])->toBe('unknown')
            ->and($pipeline['notes'])->toContain('.gitlab-ci.yml')
            ->and($pipeline['notes'])->toContain('resolves outside the repository')
            ->and($pipeline['notes'])->not->toContain('credentials')
            ->and($pipeline['notes'])->not->toContain('AKIA');
    });

    test('a symlinked .github/workflows directory outside the repository is not read', function () {
        file_put_contents($this->outside . '/ci.yml', F::workflow(['vendor/bin/phpunit']));
        Links::orSkip($this->outside, $this->repo . '/.github/workflows');
        $inspected = F::results($this->repo);
        expect($inspected['ci-pipeline']['evidence'])->toBe('unknown')
            ->and($inspected['ci-pipeline']['notes'])->toContain('the directory resolves outside the repository')
            ->and($inspected['test-script']['evidence'])->not->toBe('structurally-wired');
    });

    test('config files and the manifest that resolve outside are refused as unknown', function () {
        file_put_contents($this->outside . '/deptrac.yaml', "deptrac:\n  layers: []\n");
        file_put_contents($this->outside . '/composer.json', F::manifest(['test' => 'vendor/bin/phpunit']));
        Links::orSkip($this->outside . '/deptrac.yaml', $this->repo . '/deptrac.yaml');
        Links::orSkip($this->outside . '/composer.json', $this->repo . '/composer.json');
        $inspected = F::results($this->repo);
        expect($inspected['architecture-check']['evidence'])->toBe('unknown')
            ->and($inspected['architecture-check']['notes'])->toContain('resolves outside the repository')
            ->and($inspected['test-script']['evidence'])->toBe('unknown');
    });
});

// A hook file is never read, only tested for existence: a link is not committed content, whatever it points at.
describe('a file outside the repository does not decide a level', function () {
    test('a .husky/pre-commit linked outside, with a prepare script, is unknown', function () {
        file_put_contents($this->outside . '/hook', "#!/bin/sh\n");
        Links::orSkip($this->outside . '/hook', $this->repo . '/.husky/pre-commit');
        F::put($this->repo, 'package.json', json_encode(['scripts' => ['prepare' => 'husky install']]));
        $hook = ($this->result)('pre-commit-hook');
        expect($hook['evidence'])->toBe('unknown')
            ->and($hook['notes'])->toContain('resolves outside the repository')
            ->and($hook['notes'])->not->toContain('husky install wired');
    });

    test('deleting the target outside does not change the level: a dangling link is unknown too', function () {
        file_put_contents($this->outside . '/hook', "#!/bin/sh\n");
        Links::orSkip($this->outside . '/hook', $this->repo . '/.husky/pre-commit');
        F::put($this->repo, 'package.json', json_encode(['scripts' => ['prepare' => 'husky install']]));
        $before = ($this->result)('pre-commit-hook');
        unlink($this->outside . '/hook');
        $after = ($this->result)('pre-commit-hook');
        expect($before['evidence'])->toBe('unknown')
            ->and($after['evidence'])->toBe('unknown');
    });

    test('a githooks/pre-commit linked outside, with core.hooksPath, is unknown and says so in a sentence', function () {
        file_put_contents($this->outside . '/hook', "#!/bin/sh\n");
        Links::orSkip($this->outside . '/hook', $this->repo . '/githooks/pre-commit');
        F::put($this->repo, 'composer.json', F::manifest(['hooks' => 'git config core.hooksPath githooks']));
        $hook = ($this->result)('pre-commit-hook');
        expect($hook['evidence'])->toBe('unknown')
            ->and($hook['notes'])->toContain("script 'hooks' wires core.hooksPath to a hook: 'githooks/pre-commit' resolves outside the repository, so it is not committed content and is unverified");
    });

    test('an agent hook script linked outside the repository is unverified, not committed', function () {
        file_put_contents($this->outside . '/h.sh', '#');
        Links::orSkip($this->outside . '/h.sh', $this->repo . '/scripts/h.sh');
        F::put($this->repo, '.claude/settings.json', json_encode(['hooks' => ['Stop' => [['hooks' => [['command' => 'bash scripts/h.sh']]]]]]));
        expect(($this->result)('agent-hooks')['evidence'])->toBe('unknown');
    });
});

describe('a link that resolves to no file is unknown, and says so', function () {
    test('a dangling hook link with a target inside the repository is not said to resolve outside', function () {
        Links::orSkip($this->repo . '/missing-inside', $this->repo . '/githooks/pre-commit');
        F::put($this->repo, 'composer.json', F::manifest(['hooks' => 'git config core.hooksPath githooks']));
        $hook = ($this->result)('pre-commit-hook');
        expect($hook['evidence'])->toBe('unknown')
            ->and($hook['notes'])->toContain("script 'hooks' wires core.hooksPath to a hook: 'githooks/pre-commit' is a link that resolves to no file, so it is not committed content and is unverified")
            ->and($hook['notes'])->not->toContain('resolves outside');
    });

    test('a dangling deptrac.yaml and a dangling lefthook.yml are unknown, not absent', function () {
        Links::orSkip($this->repo . '/nowhere.yaml', $this->repo . '/deptrac.yaml');
        Links::orSkip($this->repo . '/nowhere.yml', $this->repo . '/lefthook.yml');
        expect(($this->result)('architecture-check')['evidence'])->toBe('unknown')
            ->and(($this->result)('pre-commit-hook')['evidence'])->toBe('unknown');
    });

    test('a dangling .gitlab-ci.yml makes the pipeline unknown, not absent', function () {
        Links::orSkip($this->repo . '/nowhere.yml', $this->repo . '/.gitlab-ci.yml');
        $pipeline = ($this->result)('ci-pipeline');
        expect($pipeline['evidence'])->toBe('unknown')
            ->and($pipeline['notes'])->toContain('is a link that resolves to no file');
    });

    test('a dangling .github/workflows directory makes the pipeline unknown, not absent', function () {
        Links::orSkip($this->repo . '/nowhere', $this->repo . '/.github/workflows');
        expect(($this->result)('ci-pipeline')['evidence'])->toBe('unknown');
    });

    test('a dangling composer.json is unreadable, so the scripts are unknown, not absent', function () {
        Links::orSkip($this->repo . '/nowhere.json', $this->repo . '/composer.json');
        expect(($this->result)('test-script')['evidence'])->toBe('unknown');
    });
});

describe('what resolves inside the repository is read like a file', function () {
    test('a .gitlab-ci.yml linked to a file inside the repository is read, and wires', function () {
        F::put($this->repo, 'ci/gitlab.yml', "job:\n  script:\n    - vendor/bin/phpunit\n");
        F::put($this->repo, 'composer.json', F::manifest(['test' => 'vendor/bin/phpunit']));
        Links::orSkip($this->repo . '/ci/gitlab.yml', $this->repo . '/.gitlab-ci.yml');
        $inspected = F::results($this->repo);
        expect($inspected['ci-pipeline']['evidence'])->toBe('structurally-wired')
            ->and($inspected['test-script']['evidence'])->toBe('structurally-wired');
    });

    test('a deptrac.yaml linked to a file inside the repository is not absent', function () {
        F::put($this->repo, 'real/deptrac.yaml', "deptrac:\n  layers: []\n");
        Links::orSkip($this->repo . '/real/deptrac.yaml', $this->repo . '/deptrac.yaml');
        expect(($this->result)('architecture-check')['evidence'])->not->toBe('absent');
    });

    test('a githooks/pre-commit that is a file of the repository, with core.hooksPath, is wired', function () {
        F::put($this->repo, 'githooks/pre-commit', "#!/bin/sh\n");
        F::put($this->repo, 'composer.json', F::manifest(['hooks' => 'git config core.hooksPath githooks']));
        expect(($this->result)('pre-commit-hook')['evidence'])->toBe('structurally-wired');
    });
});
