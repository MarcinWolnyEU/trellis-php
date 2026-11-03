<?php

declare(strict_types=1);

use Trellis\Config\ConfigError;
use Trellis\Config\Load;
use Trellis\Tests\Safeguards\Support\Links;
use Trellis\Tests\Support\TempDir;

function configDefaults(): array
{
    return [
        'source' => ['exclude' => [], 'classify' => []],
        'providers' => [],
        'policy' => ['budgets' => [], 'failOnNew' => [], 'requireEvidence' => []],
    ];
}

beforeEach(function () {
    $this->repo = TempDir::create('trellis-cfg-');
});

afterEach(function () {
    TempDir::remove($this->repo);
});

describe('loadAuditConfig', function () {
    test('a repo without a config file yields the documented defaults', function () {
        expect(Load::loadAuditConfig($this->repo))->toBe(configDefaults());
    });

    test('trellis.yaml is parsed and validated', function () {
        TempDir::write($this->repo, [
            'trellis.yaml' => "source:\n  exclude:\n    - 'src/generated/**'\n  classify:\n    'scripts/tools/**': test\npolicy:\n  maxIndex: 40\n",
        ]);
        expect(Load::loadAuditConfig($this->repo))->toBe([
            'source' => ['exclude' => ['src/generated/**'], 'classify' => ['scripts/tools/**' => 'test']],
            'providers' => [],
            'policy' => ['maxIndex' => 40, 'budgets' => [], 'failOnNew' => [], 'requireEvidence' => []],
        ]);
    });

    test('trellis.yml is the fallback filename', function () {
        expect(Load::CONFIG_FILENAMES)->toBe(['trellis.yaml', 'trellis.yml']);
        TempDir::write($this->repo, ['trellis.yml' => "source:\n  exclude:\n    - 'dist/**'\n"]);
        expect(Load::loadAuditConfig($this->repo)['source']['exclude'])->toBe(['dist/**']);
    });

    test('trellis.yaml takes priority over trellis.yml', function () {
        TempDir::write($this->repo, [
            'trellis.yaml' => "policy:\n  maxIndex: 10\n",
            'trellis.yml' => "policy:\n  maxIndex: 20\n",
        ]);
        expect(Load::loadAuditConfig($this->repo)['policy']['maxIndex'])->toBe(10);
    });

    test('an empty config file yields defaults', function () {
        TempDir::write($this->repo, ['trellis.yaml' => '']);
        expect(Load::loadAuditConfig($this->repo))->toBe(configDefaults());
    });

    test('unknown keys are rejected — configuration is pure data, never hooks', function () {
        TempDir::write($this->repo, ['trellis.yaml' => "hooks:\n  pre-audit: rm -rf /\n"]);
        expect(fn() => Load::loadAuditConfig($this->repo))
            ->toThrow(ConfigError::class, 'invalid trellis.yaml: <root>: Unrecognized key: "hooks"');
    });

    test('invalid values name the offending key', function () {
        TempDir::write($this->repo, ['trellis.yaml' => "policy:\n  maxIndex: 400\n"]);
        expect(fn() => Load::loadAuditConfig($this->repo))
            ->toThrow(ConfigError::class, 'invalid trellis.yaml: policy.maxIndex: Too big: expected number to be <=100');
    });

    test('provider requests use the trellis-php provider ids', function () {
        TempDir::write($this->repo, ['trellis.yaml' => "providers:\n  deptrac: {}\n  jscpd:\n    mode: exact\n"]);
        expect(Load::loadAuditConfig($this->repo)['providers'])->toBe(['jscpd' => ['mode' => 'exact'], 'deptrac' => []]);
        TempDir::write($this->repo, ['trellis.yaml' => "providers:\n  knip: {}\n"]);
        expect(fn() => Load::loadAuditConfig($this->repo))->toThrow(ConfigError::class, 'providers: Unrecognized key: "knip"');
    });

    test('malformed YAML is an operational error naming the file', function () {
        TempDir::write($this->repo, ['trellis.yaml' => "policy:\n  maxIndex: [1\n"]);
        expect(fn() => Load::loadAuditConfig($this->repo))->toThrow(ConfigError::class, 'invalid trellis.yaml:');
    });
});

describe('loadAuditConfig hardening (trellis-php)', function () {
    test('a YAML error names the line, never the text of the file', function () {
        TempDir::write($this->repo, ['trellis.yaml' => "policy:\n  maxIndex: 1\naws_secret_access_key: [SECRET-abc123\n"]);
        try {
            Load::loadAuditConfig($this->repo);
            $this->fail('expected a ConfigError');
        } catch (ConfigError $error) {
            expect($error->getMessage())->toStartWith('invalid trellis.yaml: not a valid YAML document at line')
                ->and($error->getMessage())->not->toContain('SECRET')
                ->and($error->getMessage())->not->toContain('aws_secret');
        }
    });

    test('refuses a trellis.yaml that links outside the workspace', function () {
        $outside = TempDir::create('trellis-cfg-outside-');
        try {
            TempDir::write($outside, ['credentials' => "[default]\naws_secret_access_key = SECRET-abc123\n"]);
            Links::orSkip($outside . '/credentials', $this->repo . '/trellis.yaml');
            try {
                Load::loadAuditConfig($this->repo);
                $this->fail('expected a ConfigError');
            } catch (ConfigError $error) {
                expect($error->getMessage())->toContain('resolves outside the audited workspace')
                    ->and($error->getMessage())->not->toContain('SECRET');
            }
        } finally {
            TempDir::remove($outside);
        }
    });

    test('reads a trellis.yaml that links to a file inside the workspace', function () {
        TempDir::write($this->repo, ['config/real.yaml' => "policy:\n  maxIndex: 12\n"]);
        Links::orSkip($this->repo . '/config/real.yaml', $this->repo . '/trellis.yaml');
        expect(Load::loadAuditConfig($this->repo)['policy']['maxIndex'])->toBe(12);
    });

    test('refuses a config file over the size cap without reading it', function () {
        TempDir::write($this->repo, ['trellis.yaml' => "policy:\n  maxIndex: 1\n# " . str_repeat('x', Load::MAX_CONFIG_BYTES) . "\n"]);
        expect(fn() => Load::loadAuditConfig($this->repo))->toThrow(ConfigError::class, 'larger than ' . Load::MAX_CONFIG_BYTES . ' bytes');
    });

    test('rejects nesting and aliases past the explicit limits as invalid YAML', function () {
        $deep = str_repeat('[', Load::MAX_YAML_NESTING + 4) . str_repeat(']', Load::MAX_YAML_NESTING + 4);
        TempDir::write($this->repo, ['trellis.yaml' => "source:\n  exclude: {$deep}\n"]);
        expect(fn() => Load::loadAuditConfig($this->repo))->toThrow(ConfigError::class, 'not a valid YAML document');
        $anchors = "a: &a [x]\nb: [" . implode(', ', array_fill(0, Load::MAX_YAML_ALIASES + 1, '*a')) . "]\n";
        TempDir::write($this->repo, ['trellis.yaml' => $anchors]);
        expect(fn() => Load::loadAuditConfig($this->repo))->toThrow(ConfigError::class, 'not a valid YAML document');
    });
});

describe('loadAuditConfigFile', function () {
    test('an explicit file is parsed and validated', function () {
        TempDir::write($this->repo, ['anywhere.yaml' => "policy:\n  maxIndex: 25\n"]);
        expect(Load::loadAuditConfigFile($this->repo . '/anywhere.yaml'))->toBe([
            ...configDefaults(),
            'policy' => ['maxIndex' => 25, 'budgets' => [], 'failOnNew' => [], 'requireEvidence' => []],
        ]);
    });

    test('a missing explicit file is an operational error, never the defaults', function () {
        expect(fn() => Load::loadAuditConfigFile($this->repo . '/absent.yaml'))
            ->toThrow(ConfigError::class, 'cannot read config file');
    });

    test('an invalid explicit file names the path and the offending key', function () {
        $path = $this->repo . '/bad.yaml';
        TempDir::write($this->repo, ['bad.yaml' => "policy:\n  maxIndex: 400\n"]);
        try {
            Load::loadAuditConfigFile($path);
            $this->fail('expected a ConfigError');
        } catch (ConfigError $error) {
            expect($error->getMessage())->toContain('bad.yaml')
                ->and($error->getMessage())->toContain('policy.maxIndex');
        }
    });
});
