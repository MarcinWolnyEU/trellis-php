<?php

declare(strict_types=1);

use Trellis\Safeguards\CiCommands;
use Trellis\Safeguards\ShellImages;
use Trellis\Safeguards\ShellModes;
use Trellis\Tests\Safeguards\Support\Levels;
use Trellis\Tests\Safeguards\Support\Steps;

// No upstream test: the shell that runs a script decides what the script may use: bash, or `/bin/sh` (dash, busybox ash) where the CI
// or the image gives no bash, and the options of a first `#!` line where the CI runs the script by that line. Read with the credit
// gate on: a bashism under `/bin/sh` is outside the credit grammar and reads `configured`.

/** The level of a Jenkinsfile whose one `sh` step is the script (`%C` is the check). */
function dialectsJenkinsLevel(string $script): string
{
    return Levels::ofFile('Jenkinsfile', "pipeline {\n  agent any\n  stages {\n    stage('t') {\n      steps {\n        sh '''" . Steps::withCheck($script) . "\n'''\n      }\n    }\n  }\n}\n");
}

describe('the shell that runs the script: bash, or /bin/sh as dash and busybox ash read it', function () {
    // each row: the script, then whether it is wired in `bash -e`, `shell: bash`, a Travis item and `shell: sh`
    $rows = [
        ["[[ -f composer.json ]] && %C\necho done", [true, true, false, false]],
        ["[ \"\$PHP_VERSION\" == 8.3 ] && %C\necho done", [true, true, false, false]],
        ["[ \"\$PHP_VERSION\" = 8.3 ] && %C\necho done", [true, true, false, true]],
        ["[ -f composer.json ] && %C\necho done", [true, true, false, true]],
        ['%C &> log', [true, true, true, false]],
        ["echo \${PIPESTATUS[0]}\n%C", [true, true, true, false]],
        ["x=(1 2)\n%C", [false, false, false, false]],
        ["echo \${x//a/b}\n%C", [true, true, true, false]],
        ["echo \${x:-d}\n%C", [true, true, true, true]],
        ["echo {a,b}\n%C", [true, true, true, false]],
        ["echo \$RANDOM\n%C", [true, true, true, false]],
        ["echo \$((1+1))\n%C", [true, true, true, true]],
        ["set -o pipefail\n%C | tee log", [true, true, true, false]],
        ["%C | tee log", [false, true, false, false]],
        ["%C || rc=\$?\nif [[ \$rc -ne 0 ]]; then\n  exit \$rc\nfi", [true, true, true, false]],
        ["%C || rc=\$?\nif [ \"\$rc\" -ne 0 ]; then\n  exit \$rc\nfi", [true, true, true, true]],
        ["echo \$'a'\n%C", [false, false, false, false]],
        ["function f { :; }\nf\n%C", [false, false, false, false]],
    ];
    foreach ($rows as $k => [$template, $expected]) {
        test('reads shape ' . ($k + 1) . ' in each shell: ' . str_replace("\n", ' ⏎ ', $template), function () use ($template, $expected) {
            expect(Steps::wiredInShells($template))->toBe($expected);
        });
    }

    test('reads a Jenkins sh step with /bin/sh, and with bash only when the script begins with a shebang', function () {
        expect(dialectsJenkinsLevel("\n[[ -f composer.json ]] && %C\necho done"))->toBe('configured')
            // a script with a shebang is run by that line, without the `-e` of Jenkins: `#!/bin/bash` alone goes on after a failed command
            ->and(dialectsJenkinsLevel("#!/bin/bash\n[[ -f composer.json ]] && %C\necho done"))->toBe('configured')
            ->and(dialectsJenkinsLevel("#!/bin/bash -e\n[[ -f composer.json ]] && %C\necho done"))->toBe('structurally-wired')
            ->and(dialectsJenkinsLevel("#!/bin/bash\n[[ -f composer.json ]] && %C"))->toBe('structurally-wired')
            ->and(dialectsJenkinsLevel("\n[ -f composer.json ] && %C\necho done"))->toBe('structurally-wired')
            ->and(dialectsJenkinsLevel("\n%C | tee log"))->toBe('configured');
    });

    test('reads a GitLab job with bash only when its image is known to ship bash', function () {
        $gitlab = static fn(string $image, string $script): string => Levels::ofFile('.gitlab-ci.yml', ($image === '' ? '' : "image: {$image}\n") . "test:\n  script:\n    - |\n" . preg_replace('~^~m', '      ', $script));
        $bashism = "[[ -f composer.json ]] && " . Steps::CHECK . "\necho done";
        expect($gitlab('php:8.3-cli', $bashism))->toBe('structurally-wired')
            ->and($gitlab('ubuntu:24.04', $bashism))->toBe('structurally-wired')
            ->and($gitlab('${CI_REGISTRY}/php-${PHP}-apache:production', $bashism))->toBe('structurally-wired')
            ->and($gitlab('', $bashism))->toBe('configured')
            ->and($gitlab('alpine:3.20', $bashism))->toBe('configured')
            ->and($gitlab('php:8.3-cli-alpine', $bashism))->toBe('configured')
            ->and($gitlab('composer:2', $bashism))->toBe('configured')
            ->and($gitlab('${IMAGE}', $bashism))->toBe('configured')
            ->and($gitlab('php:${TAG}', $bashism))->toBe('configured')
            ->and($gitlab('alpine:3.20', Steps::CHECK))->toBe('structurally-wired');
        expect(ShellImages::hasBash('cimg/php:8.3'))->toBeTrue()
            ->and(ShellImages::hasBash(['name' => 'node:20']))->toBeTrue()
            ->and(ShellImages::hasBash('registry.example.com/team/app:1'))->toBeFalse()
            ->and(ShellImages::modes('alpine'))->toBe(CiCommands::POSIX_SH | CiCommands::NO_PIPEFAIL);
    });

    test('reads GitHub shell: sh, a job in an Alpine container, CircleCI shell: /bin/sh and Semaphore commands with /bin/sh', function () {
        $bashism = "[[ -f composer.json ]] && " . Steps::CHECK . "\necho done";
        expect(Levels::ofFile('.github/workflows/ci.yml', Steps::workflowWithKeys($bashism)))->toBe('structurally-wired')
            ->and(Levels::ofFile('.github/workflows/ci.yml', Steps::workflowWithKeys($bashism, "        shell: sh\n")))->toBe('configured')
            ->and(Levels::ofFile('.github/workflows/ci.yml', Steps::workflowWithKeys($bashism, '', "    container: alpine:3.20\n")))->toBe('configured')
            ->and(Levels::ofFile('.github/workflows/ci.yml', Steps::workflowWithKeys($bashism, '', "    container: php:8.3-cli\n")))->toBe('structurally-wired');
        $circle = static fn(string $shell): string => Levels::ofFile('.circleci/config.yml', "version: 2.1\njobs:\n  t:\n    docker:\n      - image: cimg/php:8.3\n    steps:\n      - run:\n{$shell}          command: |\n            " . str_replace("\n", "\n            ", $bashism) . "\nworkflows:\n  w:\n    jobs:\n      - t\n");
        expect($circle(''))->toBe('structurally-wired')
            ->and($circle("          shell: /bin/sh\n"))->toBe('configured');
        $semaphore = "version: v1.0\nname: p\nagent:\n  machine:\n    type: e1-standard-2\n    os_image: ubuntu2004\nblocks:\n  - name: t\n    task:\n      jobs:\n        - name: j\n          commands:\n            - |\n              [[ -f composer.json ]] && " . Steps::CHECK . "\n              echo done\n";
        expect(Levels::ofFile('.semaphore/semaphore.yml', $semaphore))->toBe('configured');
    });
});

describe('a script that starts with a #! line, where the CI runs it by that line', function () {
    test('ShellModes::ofShebang reads the options of a first line that is a #! line, and a line outside the verified forms is UNVERIFIED', function () {
        expect(ShellModes::ofShebang("echo x\n#!/bin/bash"))->toBe(0)
            ->and(ShellModes::ofShebang("#!/bin/bash\necho x"))->toBe(CiCommands::NO_ERREXIT | CiCommands::NO_PIPEFAIL)
            ->and(ShellModes::ofShebang("#!/bin/bash -e\necho x"))->toBe(CiCommands::NO_PIPEFAIL)
            ->and(ShellModes::ofShebang("#! /bin/sh -e\necho x"))->toBe(CiCommands::NO_PIPEFAIL | CiCommands::POSIX_SH)
            ->and(ShellModes::ofShebang("#!/usr/bin/env bash\necho x"))->toBe(CiCommands::NO_ERREXIT | CiCommands::NO_PIPEFAIL)
            ->and(ShellModes::ofShebang("#!/bin/bash -n\necho x") & CiCommands::UNVERIFIED)->toBe(CiCommands::UNVERIFIED)
            ->and(ShellModes::ofShebang("#!/bin/bash -eo pipefail\necho x"))->toBe(CiCommands::UNVERIFIED)
            ->and(ShellModes::ofShebang("#!/usr/bin/env bash -e\necho x"))->toBe(CiCommands::UNVERIFIED)
            ->and(ShellModes::ofShebang("#!/usr/bin/env python3\nprint(1)"))->toBe(CiCommands::UNVERIFIED);
    });

    test('a Jenkins sh step with a shebang has the options of that line only', function () {
        expect(dialectsJenkinsLevel("\n%C\necho done"))->toBe('structurally-wired')
            ->and(dialectsJenkinsLevel("#!/bin/bash\n%C\necho done"))->toBe('configured')
            ->and(dialectsJenkinsLevel("#!/bin/sh\n%C\necho done"))->toBe('configured')
            ->and(dialectsJenkinsLevel("#!/usr/bin/env bash\n%C\necho done"))->toBe('configured')
            ->and(dialectsJenkinsLevel("#!/bin/bash\n%C"))->toBe('structurally-wired')
            ->and(dialectsJenkinsLevel("#!/bin/bash -e\n%C\necho done"))->toBe('structurally-wired')
            ->and(dialectsJenkinsLevel("#!/bin/bash -ex\n%C\necho done"))->toBe('structurally-wired')
            ->and(dialectsJenkinsLevel("#!/bin/bash\nset -e\n%C\necho done"))->toBe('structurally-wired')
            ->and(dialectsJenkinsLevel("#!/bin/bash -n\n%C"))->toBe('configured')
            ->and(dialectsJenkinsLevel("#!/bin/bash -eo pipefail\n%C"))->toBe('configured')
            ->and(dialectsJenkinsLevel("#!/usr/bin/env bash -e\n%C"))->toBe('configured')
            ->and(dialectsJenkinsLevel("#!/usr/bin/env python3\n%C"))->toBe('configured');
    });

    test('a CircleCI command with a shebang loses the options of the default shell', function () {
        $circle = static fn(string $body): string => Levels::ofFile('.circleci/config.yml', "version: 2.1\njobs:\n  build:\n    docker:\n      - image: cimg/php:8.3\n    steps:\n      - run:\n          command: |\n" . preg_replace('~^~m', '            ', Steps::withCheck($body)) . "\n");
        expect($circle("%C\necho done"))->toBe('structurally-wired')
            ->and($circle("#!/bin/bash\n%C\necho done"))->toBe('configured')
            ->and($circle("#!/bin/bash -e\n%C\necho done"))->toBe('structurally-wired')
            ->and($circle("#!/bin/bash -n\n%C"))->toBe('configured');
    });
});
