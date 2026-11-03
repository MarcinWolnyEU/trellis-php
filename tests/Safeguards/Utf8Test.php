<?php

declare(strict_types=1);

use Trellis\Client\Client;
use Trellis\Safeguards\Bounded;
use Trellis\Safeguards\ConfigText;
use Trellis\Safeguards\Context;
use Trellis\Safeguards\Inspect;
use Trellis\Tests\Safeguards\Support\SafeguardFixtures as F;
use Trellis\Tests\Support\TempDir;

// No upstream test: bytes that are not valid UTF-8. A YAML `!!binary` value is raw bytes and a note copies the values it names, so
// every field a walker reads is given invalid bytes and the report must stay valid UTF-8; and a file that is not valid UTF-8 is
// read only where the tool that consumes it would read it too.

beforeEach(function () {
    $this->repo = TempDir::create('trellis-safeguards-');
});

afterEach(function () {
    TempDir::remove($this->repo);
});

/** The YAML scalars that carry bytes: 0xFF, the overlong 0xC0 0xAF, and the CESU-8 lone surrogate 0xED 0xA0 0x80. */
function utf8Payloads(): array
{
    return ['ff' => '!!binary /w==', 'overlong' => '!!binary wK8=', 'surrogate' => '!!binary 7aCA'];
}

/**
 * Every field a walker or a recognizer reads from YAML: `[file, text]` with `{B}` where the bytes go (a value, or a key when it is
 * followed by a colon: the parser takes `!!binary x: 1` as a key).
 *
 * @return array<string, array{0: string, 1: string}>
 */
function utf8Fields(): array
{
    $gh = static fn(string $job): array => ['.github/workflows/ci.yml', "on: push\njobs:\n  t:\n{$job}"];
    $step = static fn(string $step): array => ['.github/workflows/ci.yml', "on: push\njobs:\n  t:\n    runs-on: ubuntu-latest\n    steps:\n{$step}"];
    $gl = static fn(string $text): array => ['.gitlab-ci.yml', $text];
    $cc = static fn(string $text): array => ['.circleci/config.yml', "version: 2.1\n" . $text];
    $tr = static fn(string $text): array => ['.travis.yml', $text];
    $sem = static fn(string $text): array => ['.semaphore/semaphore.yml', "version: v1.0\nname: p\n" . $text];

    return [
        'github uses (action)' => $step("      - uses: {B}\n"),
        'github uses (catalog prefix)' => $step("      - uses: php-actions/{B}\n"),
        'github uses (zap action: bytes after the @)' => $step("      - uses: !!binary emFwcm94eS9hY3Rpb24tYmFzZWxpbmVA/w==
"),
        'github uses (external reusable workflow)' => $gh("    uses: !!binary b3duZXIvcmVwby8uZ2l0aHViL3dvcmtmbG93cy9jLnltbED/
"),
        'github uses (php-actions)' => $step("      - uses: !!binary cGhwLWFjdGlvbnMvcGhwdW5pdED/
"),
        'github uses (pre-commit/action)' => $step("      - uses: !!binary cHJlLWNvbW1pdC9hY3Rpb25A/w==
"),
        'github uses (local action)' => $step("      - uses: !!binary Li8uZ2l0aHViL2FjdGlvbnMveP8=
"),
        'github uses (setup-php)' => $step("      - uses: !!binary c2hpdmFtbWF0aHVyL3NldHVwLXBocED/
"),
        'github uses (security checker)' => $step("      - uses: !!binary c3ltZm9ueWNvcnAvc2VjdXJpdHktY2hlY2tlci1hY3Rpb25A/w==
        with:
          disable-exit-code: true
"),
        'github uses (reusable job)' => $gh("    uses: {B}\n"),
        'github run' => $step("      - run: {B}\n"),
        'github run (block)' => $step("      - run: |\n          vendor/bin/phpunit\n          {B}\n"),
        'github shell' => $step("      - shell: {B}\n        run: vendor/bin/phpunit\n"),
        'github shell (template)' => $step("      - shell: [{B}]\n        run: vendor/bin/phpunit\n"),
        'github defaults.run.shell' => ['.github/workflows/ci.yml', "on: push\ndefaults:\n  run:\n    shell: {B}\njobs:\n  t:\n    steps:\n      - run: vendor/bin/phpunit\n"],
        'github step name' => $step("      - name: {B}\n        run: vendor/bin/phpunit\n"),
        'github step if' => $step("      - if: {B}\n        run: vendor/bin/phpunit\n"),
        'github continue-on-error' => $step("      - continue-on-error: {B}\n        run: vendor/bin/phpunit\n"),
        'github with' => $step("      - uses: zaproxy/action-baseline@v0.15.0\n        with:\n          fail_action: {B}\n"),
        'github job key' => ['.github/workflows/ci.yml', "on: push\njobs:\n  {B}:\n    steps:\n      - run: vendor/bin/phpunit\n"],
        'github needs' => ['.github/workflows/ci.yml', "on: push\njobs:\n  a:\n    steps:\n      - run: vendor/bin/phpunit\n  b:\n    needs: [{B}]\n    steps:\n      - run: vendor/bin/phpcs\n"],
        'github job if' => $gh("    if: {B}\n    steps:\n      - run: vendor/bin/phpunit\n"),
        'github runs-on' => $gh("    runs-on: {B}\n    steps:\n      - run: vendor/bin/phpunit\n"),
        'github matrix value' => $gh("    strategy:\n      matrix:\n        shell: [{B}]\n    steps:\n      - shell: \${{ matrix.shell }}\n        run: vendor/bin/phpunit\n"),
        'github matrix os' => $gh("    runs-on: \${{ matrix.os }}\n    strategy:\n      matrix:\n        os: [{B}]\n    steps:\n      - run: vendor/bin/phpunit\n"),
        'github matrix run' => $gh("    strategy:\n      matrix:\n        cmd: [{B}]\n    steps:\n      - run: \${{ matrix.cmd }}\n"),
        'github on' => ['.github/workflows/ci.yml', "on: {B}\njobs:\n  t:\n    steps:\n      - run: vendor/bin/phpunit\n"],
        'github on key' => ['.github/workflows/ci.yml', "on:\n  {B}:\njobs:\n  t:\n    steps:\n      - run: vendor/bin/phpunit\n"],
        'github local workflow' => ['.github/workflows/ci.yml', "on: push\njobs:\n  c:\n    uses: ./.github/workflows/{B}\n"],
        'gitlab script' => $gl("test:\n  script:\n    - {B}\n"),
        'gitlab script (block)' => $gl("test:\n  script: |\n    vendor/bin/phpunit\n    {B}\n"),
        'gitlab before_script' => $gl("before_script: {B}\ntest:\n  script: vendor/bin/phpunit\n"),
        'gitlab job key' => $gl("{B}:\n  script: vendor/bin/phpunit\n"),
        'gitlab extends' => $gl(".base:\n  script: vendor/bin/phpunit\ntest:\n  extends: {B}\n"),
        'gitlab needs' => $gl("a:\n  script: vendor/bin/phpunit\nb:\n  needs: [{B}]\n  script: vendor/bin/phpcs\n"),
        'gitlab needs job' => $gl("a:\n  script: vendor/bin/phpunit\nb:\n  needs:\n    - job: {B}\n  script: vendor/bin/phpcs\n"),
        'gitlab stage' => $gl("test:\n  stage: {B}\n  script: vendor/bin/phpunit\n"),
        'gitlab stages' => $gl("stages: [{B}]\ntest:\n  script: vendor/bin/phpunit\n"),
        'gitlab rules if' => $gl("test:\n  rules:\n    - if: {B}\n  script: vendor/bin/phpunit\n"),
        'gitlab rules when' => $gl("test:\n  rules:\n    - when: {B}\n  script: vendor/bin/phpunit\n"),
        'gitlab when' => $gl("test:\n  when: {B}\n  script: vendor/bin/phpunit\n"),
        'gitlab image' => $gl("test:\n  image: {B}\n  script: vendor/bin/phpunit\n"),
        'gitlab include' => $gl("include: {B}\ntest:\n  script: vendor/bin/phpunit\n"),
        'gitlab include local' => $gl("include:\n  - local: {B}\ntest:\n  script: vendor/bin/phpunit\n"),
        'gitlab allow_failure' => $gl("test:\n  allow_failure:\n    exit_codes: [{B}]\n  script: vendor/bin/phpunit\n"),
        'gitlab trigger' => $gl("test:\n  trigger: {B}\n"),
        'gitlab !reference target' => $gl(".s:\n  script: [vendor/bin/phpunit]\ntest:\n  script:\n    - !reference [{B}, script]\n"),
        'gitlab !reference key' => $gl(".s:\n  script: [vendor/bin/phpunit]\ntest:\n  script:\n    - !reference [.s, {B}]\n"),
        'gitlab !reference rules' => $gl(".r:\n  rules: [{when: manual}]\ntest:\n  rules: !reference [{B}, rules]\n  script: vendor/bin/phpunit\n"),
        'gitlab workflow rules' => $gl("workflow:\n  rules:\n    - if: {B}\n      when: never\ntest:\n  script: vendor/bin/phpunit\n"),
        'gitlab inherit' => $gl("test:\n  inherit:\n    default: [{B}]\n  script: vendor/bin/phpunit\n"),
        'circleci run' => $cc("jobs:\n  build:\n    steps:\n      - run: {B}\n"),
        'circleci run command' => $cc("jobs:\n  build:\n    steps:\n      - run:\n          command: {B}\n"),
        'circleci run shell' => $cc("jobs:\n  build:\n    steps:\n      - run:\n          shell: {B}\n          command: vendor/bin/phpunit\n"),
        'circleci job shell' => $cc("jobs:\n  build:\n    shell: {B}\n    steps:\n      - run: vendor/bin/phpunit\n"),
        'circleci job key' => $cc("jobs:\n  {B}:\n    steps:\n      - run: vendor/bin/phpunit\n"),
        'circleci step name' => $cc("jobs:\n  build:\n    steps:\n      - {B}\n"),
        'circleci reusable command' => $cc("commands:\n  {B}:\n    steps:\n      - run: vendor/bin/phpunit\njobs:\n  build:\n    steps:\n      - {B}\n"),
        'circleci requires' => $cc("jobs:\n  build:\n    steps:\n      - run: vendor/bin/phpunit\nworkflows:\n  w:\n    jobs:\n      - b:\n          requires: [{B}]\n"),
        'circleci requires (map)' => $cc("jobs:\n  build:\n    steps:\n      - run: vendor/bin/phpunit\nworkflows:\n  w:\n    jobs:\n      - b:\n          requires:\n            - {B}: success\n"),
        'circleci workflow job' => $cc("jobs:\n  build:\n    steps:\n      - run: vendor/bin/phpunit\nworkflows:\n  w:\n    jobs:\n      - {B}\n"),
        'circleci job name' => $cc("jobs:\n  build:\n    steps:\n      - run: vendor/bin/phpunit\nworkflows:\n  w:\n    jobs:\n      - b:\n          name: {B}\n          type: approval\n"),
        'circleci orb' => $cc("orbs:\n  x: {B}\njobs:\n  build:\n    steps:\n      - run: vendor/bin/phpunit\n"),
        'circleci when' => $cc("jobs:\n  build:\n    steps:\n      - run:\n          command: vendor/bin/phpunit\n          when: {B}\n"),
        'circleci workflow when' => $cc("jobs:\n  build:\n    steps:\n      - run: vendor/bin/phpunit\nworkflows:\n  w:\n    when: {B}\n    jobs: [b]\n"),
        'travis script' => $tr("script: {B}\n"),
        'travis script (list)' => $tr("script:\n  - {B}\n"),
        'travis script (block)' => $tr("script:\n  - |\n    vendor/bin/phpunit\n    {B}\n"),
        'travis before_install' => $tr("before_install: {B}\nscript: vendor/bin/phpunit\n"),
        'travis include name' => $tr("jobs:\n  include:\n    - name: {B}\n      script: vendor/bin/phpunit\n"),
        'travis allow_failures name' => $tr("script: vendor/bin/phpunit\njobs:\n  include:\n    - name: {B}\n      script: vendor/bin/phpcs\n  allow_failures:\n    - name: {B}\n"),
        'travis allow_failures stage' => $tr("script: vendor/bin/phpunit\njobs:\n  include:\n    - stage: {B}\n      script: vendor/bin/phpcs\n  allow_failures:\n    - stage: {B}\n"),
        'travis if' => $tr("script: vendor/bin/phpunit\njobs:\n  include:\n    - if: {B}\n      script: vendor/bin/phpcs\n"),
        'travis import' => $tr("import: {B}\nscript: vendor/bin/phpunit\n"),
        'travis key' => $tr("{B}: 1\nscript: vendor/bin/phpunit\n"),
        'semaphore command' => $sem("blocks:\n  - name: b\n    task:\n      jobs:\n        - name: j\n          commands:\n            - {B}\n"),
        'semaphore block name' => $sem("blocks:\n  - name: {B}\n    task:\n      jobs:\n        - name: j\n          commands: [vendor/bin/phpunit]\n"),
        'semaphore promotion' => $sem("blocks: []\npromotions:\n  - name: p\n    pipeline_file: {B}\n"),
        'semaphore auto_promote' => $sem("blocks: []\npromotions:\n  - name: p\n    pipeline_file: x.yml\n    auto_promote:\n      when: {B}\n"),
        'pre-commit repo' => ['.pre-commit-config.yaml', "repos:\n  - repo: {B}\n    rev: v1\n    hooks:\n      - id: {B}\n"],
        'pre-commit local' => ['.pre-commit-config.yaml', "repos:\n  - repo: local\n    hooks:\n      - id: x\n        entry: {B}\n"],
        'lefthook' => ['lefthook.yml', "pre-commit:\n  commands:\n    {B}:\n      run: {B}\n"],
        'grumphp' => ['grumphp.yml', "grumphp:\n  tasks:\n    {B}: ~\n"],
        'deptrac' => ['deptrac.yaml', "deptrac:\n  paths: [{B}]\n"],
        'phpqa' => ['.phpqa.yml', "phpqa:\n  tools: {B}\n"],
    ];
}

describe('every report string is valid UTF-8, whatever bytes a YAML field carries', function () {
    beforeEach(function () {
        F::put($this->repo, 'src/A.php', "<?php\nfinal class A {}\n");
        F::put($this->repo, 'composer.json', F::manifest(['test' => 'vendor/bin/phpunit', 'lint' => 'vendor/bin/phpcs']));
    });

    test('Bounded::text replaces every invalid byte, before it cuts', function () {
        expect(Bounded::text("a\xffb"))->toBe("a\u{FFFD}b")
            ->and(Bounded::text("a\xc0\xafb"))->toBe("a\u{FFFD}\u{FFFD}b")
            ->and(Bounded::text("a\xed\xa0\x80b"))->toBe("a\u{FFFD}b")
            ->and(Bounded::text("ok \u{00E9}"))->toBe("ok \u{00E9}")
            ->and(mb_check_encoding(Bounded::text(str_repeat("\xff", 5000)), 'UTF-8'))->toBeTrue()
            ->and(Bounded::bound(['a' => ["x\xff", 3], 'b' => "\xc0"]))->toBe(['a' => ["x\u{FFFD}", 3], 'b' => "\u{FFFD}"]);
        $cut = Bounded::text(str_repeat('a', 2047) . "\u{00E9}\xff");
        expect(mb_check_encoding($cut, 'UTF-8'))->toBeTrue()->and($cut)->toContain('more bytes not shown');
    });

    test('a !!binary uses: of a catalog action stays encodable through the SDK, the CLI as JSON and the terminal report', function () {
        F::put($this->repo, '.github/workflows/x.yml', "jobs:\n  t:\n    steps:\n      - uses: !!binary emFwcm94eS9hY3Rpb24tYmFzZWxpbmVA/w==\n");
        $result = Client::audit($this->repo);
        expect(json_encode($result['report'], JSON_THROW_ON_ERROR))->toBeString();
        $run = static function (string $args, string $repo): array {
            $process = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/bin/trellis', 'audit', $repo, ...($args === '' ? [] : explode(' ', $args))], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $out = (string) stream_get_contents($pipes[1]);
            $err = (string) stream_get_contents($pipes[2]);

            return [proc_close($process), $out, $err];
        };
        [$code, $out, $err] = $run('--json', $this->repo);
        expect($code)->toBe(0, $err)->and(json_decode($out, true, 512, JSON_THROW_ON_ERROR))->toBeArray();
        [$code] = $run('', $this->repo);
        expect($code)->toBe(0);
    });

    test('each field of each provider, with each kind of invalid bytes, gives results the contract accepts and JSON encodes', function () {
        $checked = 0;
        foreach (utf8Fields() as $label => [$file, $template]) {
            foreach (utf8Payloads() as $kind => $payload) {
                TempDir::remove($this->repo . '/.github');
                TempDir::remove($this->repo . '/.circleci');
                TempDir::remove($this->repo . '/.semaphore');
                foreach (['.gitlab-ci.yml', '.travis.yml', '.pre-commit-config.yaml', 'lefthook.yml', 'grumphp.yml', 'deptrac.yaml', '.phpqa.yml'] as $other) {
                    if (is_file($this->repo . '/' . $other)) {
                        unlink($this->repo . '/' . $other);
                    }
                }
                F::put($this->repo, $file, str_replace('{B}', $payload, $template));
                $inspection = Inspect::inspectSafeguards($this->repo);
                json_encode($inspection, JSON_THROW_ON_ERROR);
                // byId() parses every result with the contract and encodes it as JSON
                expect(F::byId($inspection['results']))->toHaveCount(count($inspection['results']), "{$label} / {$kind}");
                $checked++;
            }
        }
        expect($checked)->toBe(count(utf8Fields()) * 3);
    });

    test('the whole audit of a sample of the fields gives a report that JSON encodes', function () {
        $sample = ['github uses (catalog prefix)', 'github shell', 'github runs-on', 'gitlab script', 'gitlab include', 'circleci run shell', 'travis allow_failures name', 'semaphore promotion', 'pre-commit repo'];
        foreach ($sample as $label) {
            [$file, $template] = utf8Fields()[$label];
            foreach (utf8Payloads() as $payload) {
                TempDir::remove($this->repo . '/.github');
                F::put($this->repo, $file, str_replace('{B}', $payload, $template));
                $report = Client::audit($this->repo)['report'];
                expect(json_encode($report, JSON_THROW_ON_ERROR))->toBeString($label);
            }
        }
    });

    test('JSON and text sources cannot carry raw bytes: json_decode refuses them, the readers scrub them', function () {
        foreach ([
            "{\"name\":\"a/b\",\"scripts\":{\"test\":\"vendor/bin/phpunit \xff\"}}",
            '{"name":"a/b","scripts":{"test":"vendor/bin/phpunit \ud800"}}',
            "{\"name\":\"a/b\",\"scripts\":{\"test\":\"vendor/bin/phpunit\xed\xa0\x80\"}}",
        ] as $json) {
            F::put($this->repo, 'composer.json', $json);
            F::put($this->repo, '.claude/settings.json', "{\"hooks\":{\"PostToolUse\":[{\"hooks\":[{\"type\":\"command\",\"command\":\"bash x\xff.sh\"}]}]}}");
            F::put($this->repo, '.husky/pre-commit', "vendor/bin/phpunit \xff\n");
            F::put($this->repo, 'phpstan.neon', "includes:\n    - \xffphpat/extension.neon\n");
            F::put($this->repo, 'Jenkinsfile', "pipeline { agent any\n stages { stage('a') { steps { sh 'vendor/bin/phpunit \xff' } } } }\n");
            $inspection = Inspect::inspectSafeguards($this->repo);
            // byId() parses every result with the contract and encodes it as JSON
            expect(F::byId($inspection['results']))->toHaveCount(count($inspection['results']))
                ->and(json_encode($inspection['findings'], JSON_THROW_ON_ERROR))->toBeString();
        }
    });
});

// The tool that consumes a file decides: composer, the CI services, PHPStan and PHP's json_decode refuse a file that is not valid
// UTF-8, so it is not read; Node (package.json, the Claude settings) and Jenkins replace the byte and go on, so those files are
// read with the byte replaced.
describe('a file that is not valid UTF-8 is read only where its consumer reads it too', function () {
    beforeEach(function () {
        $this->result = fn(string $id): array => F::result($this->repo, $id);
        $this->levels = fn(): array => array_map(
            fn(string $id): string => ($this->result)($id)['evidence'],
            ['lint' => 'lint-script', 'typecheck' => 'typecheck-script', 'test' => 'test-script'],
        );
        ConfigText::resetBudget();
    });

    afterEach(function () {
        ConfigText::resetBudget();
    });

    test('composer refuses such a composer.json, so every check kind is unknown and none is wired', function () {
        F::put($this->repo, 'composer.json', "{\n    \"name\": \"demo/demo\",\n    \"description\": \"caf\xe9\",\n    \"scripts\": {\n        \"lint\": \"phpcs\",\n        \"stan\": \"phpstan analyse\",\n        \"test\": \"vendor/bin/phpunit\"\n    }\n}\n");
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['composer lint', 'composer stan', 'composer test']));

        expect(($this->levels)())->toBe(['lint' => 'unknown', 'typecheck' => 'unknown', 'test' => 'unknown'])
            ->and(($this->result)('test-script')['notes'])->toBe('composer.json is unparseable (composer.json is not valid UTF-8 (composer refuses it too))');
    });

    test('the manifest the context holds is a parse error, not a manifest with replaced bytes', function () {
        F::put($this->repo, 'composer.json', "{\"name\": \"demo/demo\", \"scripts\": {\"test\": \"vendor/bin/phpunit \xff\"}}");

        expect(Context::loadManifest($this->repo)['parseError'] ?? null)->toContain('not valid UTF-8');
    });

    test('a workflow with such a byte is not read, and wires nothing', function () {
        F::put($this->repo, 'composer.json', F::manifest(['test' => 'vendor/bin/phpunit']));
        F::put($this->repo, '.github/workflows/ci.yml', F::workflow(['composer test', "echo caf\xe9"]));

        $pipeline = ($this->result)('ci-pipeline');
        expect(($this->levels)()['test'])->not->toBe('structurally-wired')
            ->and($pipeline['evidence'])->toBe('unknown')
            ->and($pipeline['notes'])->toContain('not read: the file is not valid UTF-8');
    });

    test('a GitLab file with such a byte wires nothing, and the same file without it does', function () {
        F::put($this->repo, 'composer.json', F::manifest(['test' => 'vendor/bin/phpunit']));
        F::put($this->repo, '.gitlab-ci.yml', "test:\n  script:\n    - composer test\n    - echo cafe\n");
        $clean = ($this->levels)()['test'];
        F::put($this->repo, '.gitlab-ci.yml', "test:\n  script:\n    - composer test\n    - echo caf\xe9\n");

        expect($clean)->toBe('structurally-wired')
            ->and(($this->levels)()['test'])->not->toBe('structurally-wired');
    });

    test('a budget file and a NEON file with such a byte are refused with the reason; a lossy read replaces the byte', function () {
        F::put($this->repo, 'composer.json', F::manifest(['test' => 'vendor/bin/phpunit']));
        F::put($this->repo, 'scripts/coverage-budgets.json', "{\"lines\": 80, \"note\": \"caf\xe9\"}");
        F::put($this->repo, 'phpstan.neon', "parameters:\n    level: 8 # caf\xe9\n");

        expect(ConfigText::refusal($this->repo, 'phpstan.neon'))->toBe('is not valid UTF-8; not read')
            ->and(ConfigText::refusal($this->repo, 'scripts/coverage-budgets.json'))->toBe('is not valid UTF-8; not read')
            ->and(ConfigText::read($this->repo, 'phpstan.neon'))->toBeNull()
            ->and(ConfigText::readLossy($this->repo, 'phpstan.neon'))->toContain("caf\u{FFFD}")
            ->and(ConfigText::readExact($this->repo, 'phpstan.neon'))->toContain("caf\xe9");
        $budget = ($this->result)('coverage-budget');
        expect($budget['evidence'])->toBe('unknown')
            ->and($budget['notes'])->toContain('is not valid UTF-8; not read');
    });

    test('package.json and the Claude settings are read with the byte replaced, as Node reads them', function () {
        F::put($this->repo, 'composer.json', F::manifest(['test' => 'vendor/bin/phpunit']));
        F::put($this->repo, 'package.json', "{\"name\": \"x\", \"description\": \"caf\xe9\", \"husky\": {\"hooks\": {}}}");
        F::put($this->repo, '.claude/settings.json', "{\"note\": \"caf\xe9\", \"hooks\": {\"PreToolUse\": [{\"hooks\": [{\"type\": \"command\", \"command\": \"vendor/bin/phpunit\"}]}]}}");

        expect(Context::loadCompanionManifest($this->repo)['huskyConfig'] ?? null)->toBeTrue()
            ->and(($this->result)('agent-hooks')['notes'])->not->toContain('not parseable')
            ->and(($this->result)('agent-hooks')['notes'])->toContain('1 hook command(s)');
    });

    test('a Jenkinsfile with such a byte is still read', function () {
        F::put($this->repo, 'composer.json', F::manifest(['test' => 'vendor/bin/phpunit']));
        F::put($this->repo, 'Jenkinsfile', "pipeline {\n  agent any\n  stages {\n    stage('t') {\n      steps {\n        sh 'composer test'\n        echo 'caf\xe9'\n      }\n    }\n  }\n}\n");

        expect(($this->levels)()['test'])->toBe('structurally-wired');
    });
});
