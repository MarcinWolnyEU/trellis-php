<?php

declare(strict_types=1);

use Trellis\Safeguards\CiConfigs;
use Trellis\Safeguards\CiRefusal;

// No upstream test: a CI refuses a file as a whole (`CiRefusal`): a refusal anywhere in it leaves no command and no use that gates, and
// a file that names what an include it does not read may hold is not refused for it.

describe('one refusal for the whole file', function () {
    test('every command of a refused file is non-gating with the reason, and so are its uses', function () {
        $yaml = "on: push\njobs:\n  a:\n    runs-on: ubuntu-latest\n    steps:\n      - uses: actions/checkout@v4\n      - run: vendor/bin/phpstan analyse\n  b:\n    runs-on: ubuntu-latest\n    steps:\n      - id: 1x\n        run: echo\n";
        $entry = CiConfigs::parseYamlFile('.github/workflows/ci.yml', CiConfigs::GITHUB, $yaml)['entry'];
        expect($entry['commands'])->toBe([])
            ->and($entry['uses'])->toBe([])
            ->and($entry['nonGatingUses'] ?? [])->toBe(['actions/checkout@v4'])
            ->and(array_unique(array_column($entry['nonGating'] ?? [], 'why')))->toBe([CiRefusal::PREFIX . 'the step 0 of the job b has an id GitHub does not allow, or one another step has']);
    });

    test('a GitLab file with an include that is not read is not required to hold what it names', function () {
        $yaml = "include:\n  - project: group/ci\n    file: php.yml\nphpstan:\n  extends: .from-include\n  needs: [build]\n  stage: lint\n  script: [vendor/bin/phpstan analyse]\n";
        $entry = CiConfigs::parseYamlFile('.gitlab-ci.yml', 'GitLab CI', $yaml)['entry'];
        expect(array_column($entry['nonGating'] ?? [], 'why'))->not->toContain(CiRefusal::PREFIX . 'the stage of the job phpstan is not one of the stages of the file');
    });
});
