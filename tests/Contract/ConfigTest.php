<?php

declare(strict_types=1);

use Trellis\Contract\Config;
use Trellis\Providers\Capabilities;
use Trellis\Support\Json;

/** The SPEC §6.5 example as parsed YAML data. */
function specExampleConfig(): array
{
    return [
        'source' => [
            'exclude' => ['src/generated/**'],
            'classify' => ['scripts/tools/**' => 'test'],
        ],
        'providers' => [],
        'policy' => [
            'maxIndex' => 40,
            'budgets' => ['duplication.density' => ['max' => 0.05]],
            'failOnNew' => ['import-cycle', 'complexity.hotspot'],
            'requireEvidence' => ['jscpd'],
        ],
    ];
}

describe('auditConfig schema', function () {
    test('round-trips the SPEC §6.5 example', function () {
        expect(Config::auditConfig()->parse(specExampleConfig()))->toBe(specExampleConfig());
    });

    test('fills sensible defaults from an empty configuration', function () {
        expect(Config::auditConfig()->parse([]))->toBe([
            'source' => ['exclude' => [], 'classify' => []],
            'providers' => [],
            'policy' => ['budgets' => [], 'failOnNew' => [], 'requireEvidence' => []],
        ]);
    });

    test('dumps the defaults with empty maps as JSON objects', function () {
        $config = Config::auditConfig()->parse([]);
        expect(Json::encode(Config::auditConfig()->dump($config)))->toBe(
            '{"source":{"exclude":[],"classify":{}},"providers":{},"policy":{"budgets":{},"failOnNew":[],"requireEvidence":[]}}',
        );
    });

    test('rejects executable hooks — configuration is data, not code', function () {
        expect(Config::auditConfig()->accepts(['hooks' => ['preAudit' => 'php scripts/hook.php']]))->toBeFalse()
            ->and(Config::auditConfig()->accepts(['source' => [...specExampleConfig()['source'], 'run' => 'rm -rf /']]))->toBeFalse();
    });

    test('rejects scoring-weight overrides — policy never mutates the formula', function () {
        $policy = [...specExampleConfig()['policy'], 'weights' => ['duplication' => 0.9]];
        expect(Config::auditConfig()->accepts(['source' => specExampleConfig()['source'], 'policy' => $policy]))->toBeFalse();
    });

    test('round-trips a regression policy with absolute and relative tolerances', function () {
        $policy = [...specExampleConfig()['policy'], 'regression' => ['maxIncrease' => 2, 'maxIncreasePercent' => 10]];
        expect(Config::auditConfig()->parse(['policy' => $policy])['policy']['regression'])
            ->toBe(['maxIncrease' => 2, 'maxIncreasePercent' => 10]);
    });

    test('rejects out-of-range regression tolerances', function () {
        foreach ([['maxIncrease' => -1], ['maxIncrease' => 101], ['maxIncreasePercent' => -5], ['maxIncrease' => NAN]] as $regression) {
            expect(Config::auditConfig()->accepts(['policy' => ['regression' => $regression]]))->toBeFalse();
        }
    });

    test('rejects unknown keys inside the regression block', function () {
        expect(Config::auditConfig()->accepts(['policy' => ['regression' => ['maxIncrease' => 2, 'weight' => 0.5]]]))->toBeFalse();
    });

    test('rejects an out-of-range maxIndex', function () {
        $result = Config::auditConfig()->safeParse(['policy' => [...specExampleConfig()['policy'], 'maxIndex' => 101]]);
        expect($result->success)->toBeFalse()
            ->and($result->error?->getMessage())->toBe('policy.maxIndex: Too big: expected number to be <=100');
    });

    test('rejects negative and non-finite budget ceilings', function () {
        foreach ([-0.05, INF, NAN] as $max) {
            expect(Config::auditConfig()->accepts(['policy' => ['budgets' => ['duplication.density' => ['max' => $max]]]]))->toBeFalse();
        }
    });

    test('rejects classification to a scope that is not a source set', function () {
        expect(Config::auditConfig()->accepts(['source' => ['classify' => ['scripts/**' => 'scored']]]))->toBeFalse();
    });

    test('rejects malformed budget metric ids and failOnNew kinds', function () {
        expect(Config::auditConfig()->accepts(['policy' => ['budgets' => ['Bad Id' => ['max' => 1]]]]))->toBeFalse()
            ->and(Config::auditConfig()->accepts(['policy' => ['failOnNew' => ['Import Cycle']]]))->toBeFalse();
    });

    test('round-trips provider-evidence requirements over supported analysis ids', function () {
        $policy = [...specExampleConfig()['policy'], 'requireEvidence' => ['jscpd', 'sonarphp']];
        expect(Config::auditConfig()->parse(['policy' => $policy])['policy']['requireEvidence'])->toBe(['jscpd', 'sonarphp']);
    });

    test('rejects native analyzer ids and evidence ids as requirements, actionably', function () {
        foreach (['trellis.complexity', 'trellis.duplication', 'provider.jscpd.pairs'] as $id) {
            $parsed = Config::auditConfig()->safeParse(['policy' => ['requireEvidence' => [$id]]]);
            expect($parsed->success)->toBeFalse()
                ->and(implode('.', $parsed->issues()[0]['path']))->toBe('policy.requireEvidence.0')
                ->and($parsed->issues()[0]['message'])->toMatch('/requireEvidence|analysis id/');
        }
    });

    test('rejects command strings and executable requirement objects — requirements are ids, never code', function () {
        foreach (['jscpd --min-tokens 50', 'composer require jscpd', './run-jscpd.sh', '', 'Jscpd'] as $id) {
            expect(Config::auditConfig()->accepts(['policy' => ['requireEvidence' => [$id]]]))->toBeFalse();
        }
        expect(Config::auditConfig()->accepts([
            'policy' => ['requireEvidence' => [['id' => 'jscpd', 'command' => 'jscpd --min-tokens 50']]],
        ]))->toBeFalse();
    });

    test('rejects empty glob strings', function () {
        expect(Config::auditConfig()->accepts(['source' => ['exclude' => ['']]]))->toBeFalse();
    });

    test('bounds the number, length and segments of source globs (trellis-php hardening)', function () {
        $atCap = implode('/', array_fill(0, Config::MAX_GLOB_SEGMENTS, '**'));
        $overCap = $atCap . '/x.php';
        $globs = static fn(int $n): array => array_map(static fn(int $i): string => "g{$i}/**", range(1, $n));
        expect(Config::auditConfig()->accepts(['source' => ['exclude' => [$atCap]]]))->toBeTrue()
            ->and(Config::auditConfig()->accepts(['source' => ['exclude' => [$overCap]]]))->toBeFalse()
            ->and(Config::auditConfig()->accepts(['source' => ['classify' => [$overCap => 'test']]]))->toBeFalse()
            ->and(Config::auditConfig()->accepts(['source' => ['exclude' => [str_repeat('a', Config::MAX_GLOB_LENGTH + 1)]]]))->toBeFalse()
            ->and(Config::auditConfig()->accepts(['source' => ['exclude' => $globs(Config::MAX_GLOBS)]]))->toBeTrue()
            ->and(Config::auditConfig()->accepts(['source' => ['exclude' => $globs(Config::MAX_GLOBS + 1)]]))->toBeFalse()
            ->and(Config::auditConfig()->accepts(['source' => ['classify' => array_fill_keys($globs(Config::MAX_GLOBS + 1), 'test')]]))->toBeFalse();
    });
});

describe('providerSelection schema (§16.3–16.4 — declarative provider selection)', function () {
    test('accepts exactly the supported provider ids — the vocabulary cannot drift from the capability table', function () {
        $selectable = Config::providerSelection()->keys();
        sort($selectable);
        $supported = array_column(Capabilities::SUPPORTED_PROVIDERS, 'providerId');
        sort($supported);
        expect($selectable)->toBe($supported)
            ->and(Config::providerSelection()->keys())->toBe(['jscpd', 'deptrac', 'dead-code-detector', 'sonarphp']);
    });

    test('round-trips a jscpd request selecting one match mode', function () {
        expect(Config::auditConfig()->parse(['providers' => ['jscpd' => ['mode' => 'normalized']]])['providers']['jscpd'])
            ->toBe(['mode' => 'normalized']);
    });

    test('round-trips requests for providers whose options are optional', function () {
        foreach (['deptrac', 'dead-code-detector', 'sonarphp'] as $providerId) {
            $config = Config::auditConfig()->parse(['providers' => [$providerId => []]]);
            expect($config['providers'][$providerId])->toBe([])
                ->and(Json::encode(Config::auditConfig()->dump($config)['providers']))->toBe('{"' . $providerId . '":{}}');
        }
    });

    test('rejects the upstream TypeScript provider ids and other unknown ids actionably', function () {
        foreach ([['eslint' => []], ['sonar' => []], ['jscpd2' => []], ['dependency-cruiser' => []], ['knip' => []], ['sonarjs' => []]] as $providers) {
            $parsed = Config::auditConfig()->safeParse(['providers' => $providers]);
            expect($parsed->success)->toBeFalse()
                // The unknown id names itself in the message at the providers block.
                ->and(implode('.', $parsed->issues()[0]['path']))->toBe('providers')
                ->and($parsed->issues()[0]['message'])->toContain((string) array_key_first($providers));
        }
    });

    test('rejects malformed jscpd requests — the mode is explicit, never defaulted or configurable by command', function () {
        foreach ([[], ['mode' => 'weak'], ['mode' => 'exact', 'minTokens' => 10], ['mode' => 'exact', 'command' => 'jscpd --min-tokens 10']] as $request) {
            expect(Config::auditConfig()->accepts(['providers' => ['jscpd' => $request]]))->toBeFalse();
        }
    });

    test('carries the declarative deptrac and dead-code-detector subsets', function () {
        $config = Config::auditConfig()->parse(['providers' => [
            'deptrac' => ['rules' => [['kind' => 'unresolved', 'name' => 'no-unresolved']]],
            'dead-code-detector' => ['entries' => ['bin/trellis.php'], 'tests' => 'roots'],
        ]]);
        expect($config['providers']['deptrac']['rules'][0]['name'])->toBe('no-unresolved')
            ->and($config['providers']['dead-code-detector']['tests'])->toBe('roots')
            ->and(Config::auditConfig()->accepts(['providers' => ['sonarphp' => ['rules' => ['S1764']]]]))->toBeFalse();
    });
});
