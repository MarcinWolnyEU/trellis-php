<?php

declare(strict_types=1);

/*
 * Port of src/analysis/result.test.ts — the internal analysis interfaces
 * (SPEC §16, trellis-90d6, AC4): internal products ride in-process and are
 * stripped from the contract view.
 */

use Trellis\Analysis\Result;
use Trellis\Contract\Analysis;
use Trellis\Contract\AnalysisResult;
use Trellis\Contract\Provider;

beforeEach(function () {
    $this->nativeProvider = Provider::providerIdentity()->parse([
        'kind' => 'native',
        'id' => 'trellis.duplication',
        'toolVersion' => '0.2.1',
        'adapterVersion' => '0.2.1',
        'mode' => 'shared-parse',
        'options' => [],
    ]);
    $this->analysis = Analysis::analysisIdentity()->parse([
        'selection' => [
            'sourceSets' => ['production'],
            'files' => [['path' => 'src/A.php', 'fingerprint' => str_repeat('a', 64)]],
        ],
        'parser' => ['engine' => 'trellis.php-parser', 'version' => '5.9.0'],
        'options' => [],
    ]);
    $this->coverage = Analysis::observedCoverage()->parse([
        'analyzedFiles' => ['src/A.php'],
        'analyzedLines' => 110,
        'diagnostics' => [],
        'unsupported' => [],
    ]);
    $this->graph = [
        'nodes' => [['path' => 'src/A.php', 'packagePath' => '.', 'sourceSet' => 'production']],
        'edges' => [[
            'from' => 'src/A.php',
            'kind' => 'class',
            'typeOnly' => false,
            'specifier' => 'Fixture\\B',
            'range' => ['start' => ['line' => 1], 'end' => ['line' => 1]],
            'resolution' => ['status' => 'local', 'target' => 'src/B.php'],
        ]],
    ];
    $this->clones = [
        'groups' => [[
            'id' => 'clone-group-1',
            'tokenCount' => 50,
            'members' => [
                ['path' => 'src/A.php', 'range' => ['start' => ['line' => 3], 'end' => ['line' => 17]], 'tokenCount' => 50, 'lineCount' => 15],
                ['path' => 'src/B.php', 'range' => ['start' => ['line' => 5], 'end' => ['line' => 19]], 'tokenCount' => 50, 'lineCount' => 15],
            ],
        ]],
    ];
    $this->internal = [
        'provider' => $this->nativeProvider,
        'state' => 'complete',
        'analysis' => $this->analysis,
        'observedCoverage' => $this->coverage,
        'products' => ['graph' => $this->graph, 'clones' => $this->clones],
    ];
});

describe('toContractResult', function () {
    test('strips internal products so the result validates against the minimum contract', function () {
        $contract = Result::toContractResult($this->internal);
        expect(array_key_exists('products', $contract))->toBeFalse()
            ->and(AnalysisResult::analysisResult()->parse($contract))->toBe($contract);
    });

    test('returns a contract view for a product-free result unchanged', function () {
        $productFree = [
            'provider' => $this->nativeProvider,
            'state' => 'complete',
            'analysis' => $this->analysis,
            'observedCoverage' => $this->coverage,
        ];
        expect(Result::toContractResult($productFree))->toBe($productFree);
    });

    test('keeps optional internal products out of the serialized minimum', function () {
        expect(AnalysisResult::analysisResult()->safeParse($this->internal)->success)->toBeFalse();
        $graphOnly = [
            'provider' => $this->nativeProvider,
            'state' => 'complete',
            'analysis' => $this->analysis,
            'observedCoverage' => $this->coverage,
            'products' => ['graph' => $this->graph],
        ];
        expect(AnalysisResult::analysisResult()->safeParse($graphOnly)->success)->toBeFalse()
            ->and(array_key_exists('metrics', Result::toContractResult($graphOnly)))->toBeFalse();
    });
});
