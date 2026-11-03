<?php

declare(strict_types=1);

use Trellis\Safeguards\ConfigText;
use Trellis\Safeguards\Inspect;
use Trellis\Tests\Safeguards\Support\SafeguardFixtures as F;
use Trellis\Tests\Support\TempDir;

// No upstream test: no text of a file reaches a report. A file that does not parse is reported by the line of the error and a file
// over a limit by the limit, so that a secret in a configuration file is never copied into a note.

beforeEach(function () {
    $this->repo = TempDir::create('trellis-safeguards-');
    $this->result = fn(string $id): array => F::result($this->repo, $id);
    ConfigText::resetBudget();
});

afterEach(function () {
    TempDir::remove($this->repo);
    ConfigText::resetBudget();
});

describe('no text of a file reaches a report', function () {
    test('a YAML syntax error in a CI file is reported by line only', function () {
        $secret = 'aws_access_key_id = AKIAIOSFODNN7EXAMPLE';
        F::put($this->repo, '.gitlab-ci.yml', "job:\n  script: [\n  {$secret}\n  : : :\n");
        $note = ($this->result)('ci-pipeline')['notes'];
        expect($note)->toContain('not parseable YAML: invalid YAML at line')
            ->and($note)->not->toContain('AKIA')
            ->and($note)->not->toContain('aws_access_key_id');
    });

    test('a YAML syntax error in a tool config or a hook config leaves the text of the file out of the whole report', function () {
        $secret = "token: 'ghp_abcdefghijklmnopqrstuvwxyz0123456789'";
        foreach (['deptrac.yaml', 'lefthook.yml', '.pre-commit-config.yaml', 'grumphp.yml'] as $file) {
            F::put($this->repo, $file, "{$secret}\nbroken: [\n");
        }
        $report = json_encode(Inspect::inspectSafeguards($this->repo), JSON_THROW_ON_ERROR);
        expect($report)->not->toContain('ghp_')
            ->and($report)->toContain('invalid YAML');
    });

    test('the alias limit is named without file text', function () {
        $yaml = ".setup: &setup\n  - composer install\n";
        for ($i = 0; $i <= ConfigText::MAX_YAML_ALIASES; $i++) {
            $yaml .= "j{$i}:\n  script: *setup\n";
        }
        expect(ConfigText::parseYaml($yaml))->toBe(['ok' => false, 'error' => 'too many YAML aliases (the limit is 5000)']);
    });

    test('the alias expansion limit is named without file text', function () {
        $yaml = "l0: &l0 [ghp_abcdefghijklmnopqrstuvwxyz0123456789, x]\n";
        for ($i = 1; $i <= 60; $i++) {
            $yaml .= "l{$i}: &l{$i} [*l" . ($i - 1) . ', *l' . ($i - 1) . "]\n";
        }
        expect(ConfigText::parseYaml($yaml))
            ->toBe(['ok' => false, 'error' => 'YAML aliases expand to too many nodes (the limit is 5000 per byte of the file)']);
    });
});
