<?php

declare(strict_types=1);

use Trellis\Contract\ReachabilityPolicy;

describe('deadCodeDetectorProviderRequest schema (declarative reachability context)', function () {
    test('accepts the empty request unchanged — no key is required, no root is guessed', function () {
        expect(ReachabilityPolicy::deadCodeDetectorProviderRequest()->parse([]))->toBe([]);
    });

    test('round-trips a full declaration: entries, public surfaces and test participation', function () {
        $request = [
            'entries' => ['bin/trellis.php', 'scripts/check-all.php'],
            'public' => [['path' => 'src/Trellis.php'], ['path' => 'src/Client/Client.php', 'export' => 'audit']],
            'tests' => 'roots',
        ];
        expect(ReachabilityPolicy::deadCodeDetectorProviderRequest()->parse($request))->toBe($request);
    });

    test('accepts a file as both an entry and a public surface — a package bootstrap is both', function () {
        $request = ['entries' => ['src/Trellis.php'], 'public' => [['path' => 'src/Trellis.php']]];
        expect(ReachabilityPolicy::deadCodeDetectorProviderRequest()->parse($request))->toBe($request);
    });

    test('accepts the same surface file with a file-level and a symbol-level declaration', function () {
        $request = ['public' => [['path' => 'src/Trellis.php'], ['path' => 'src/Trellis.php', 'export' => 'audit']]];
        expect(ReachabilityPolicy::deadCodeDetectorProviderRequest()->parse($request))->toBe($request);
    });

    test('keeps the test-participation vocabulary closed — no invented mode parses', function () {
        foreach (['include', 'all', 'yes', ''] as $tests) {
            expect(ReachabilityPolicy::deadCodeDetectorProviderRequest()->accepts(['tests' => $tests]))->toBeFalse();
        }
        expect(ReachabilityPolicy::deadCodeDetectorProviderRequest()->parse(['tests' => 'excluded'])['tests'])->toBe('excluded');
    });

    test('rejects plugin vocabulary actionably — discovery is never declarable', function () {
        foreach ([
            ['laravel' => true],
            ['plugins' => ['symfony', 'doctrine']],
            ['phpunit-test' => false],
            ['entry' => ['src/Main.php']],
            ['project' => ['src/**/*.php']],
        ] as $request) {
            $parsed = ReachabilityPolicy::deadCodeDetectorProviderRequest()->safeParse($request);
            expect($parsed->success)->toBeFalse()
                // The unknown key names itself in the message.
                ->and($parsed->issues()[0]['message'])->toContain((string) array_key_first($request));
        }
    });

    test('rejects a pasted executable tool config — the shape cannot parse', function () {
        $pasted = [
            'parameters' => ['shipmonkDeadCode' => ['detect' => ['deadMethods' => true]]],
            'includes' => ['vendor/shipmonk/dead-code-detector/rules.neon'],
        ];
        expect(ReachabilityPolicy::deadCodeDetectorProviderRequest()->accepts($pasted))->toBeFalse();
    });

    test('rejects duplicate entries — an ambiguous declaration is a config error', function () {
        $parsed = ReachabilityPolicy::deadCodeDetectorProviderRequest()->safeParse(['entries' => ['src/Main.php', 'src/Util.php', 'src/Main.php']]);
        expect($parsed->success)->toBeFalse()
            ->and($parsed->issues()[0]['path'])->toBe(['entries', 2])
            ->and($parsed->issues()[0]['message'])->toContain('declared twice');
    });

    test('rejects duplicate public surfaces — including the same named symbol twice', function () {
        foreach ([
            ['public' => [['path' => 'src/Trellis.php'], ['path' => 'src/Trellis.php']]],
            ['public' => [['path' => 'src/Trellis.php', 'export' => 'audit'], ['path' => 'src/Trellis.php', 'export' => 'audit']]],
        ] as $request) {
            expect(ReachabilityPolicy::deadCodeDetectorProviderRequest()->accepts($request))->toBeFalse();
        }
    });

    test('rejects invalid entry paths — a declaration stays inside the audited root', function () {
        foreach (['/src/Main.php', '../outside/Main.php', 'src\\Main.php', '', 'C:/src/Main.php', 'src//Main.php'] as $path) {
            expect(ReachabilityPolicy::deadCodeDetectorProviderRequest()->accepts(['entries' => [$path]]))->toBeFalse();
        }
    });

    test('rejects over-length paths — declarations are bounded', function () {
        $long = 'src/' . str_repeat('a', ReachabilityPolicy::MAX_REACHABILITY_PATH_LENGTH) . '.php';
        expect(ReachabilityPolicy::deadCodeDetectorProviderRequest()->accepts(['entries' => [$long]]))->toBeFalse();
    });

    test('rejects non-identifier and over-length symbol names', function () {
        foreach (['not-an-identifier', '1starts-with-digit', 'has space', '', '$dollar'] as $exportName) {
            expect(ReachabilityPolicy::deadCodeDetectorProviderRequest()->accepts([
                'public' => [['path' => 'src/Trellis.php', 'export' => $exportName]],
            ]))->toBeFalse();
        }
        $long = str_repeat('a', ReachabilityPolicy::MAX_REACHABILITY_EXPORT_NAME_LENGTH + 1);
        expect(ReachabilityPolicy::deadCodeDetectorProviderRequest()->accepts(['public' => [['path' => 'src/Trellis.php', 'export' => $long]]]))
            ->toBeFalse();
    });

    test('rejects over-long lists — the declared context stays finite', function () {
        $entries = array_map(static fn(int $i): string => "src/E{$i}.php", range(0, ReachabilityPolicy::MAX_REACHABILITY_ENTRY_FILES));
        $surfaces = array_map(static fn(int $i): array => ['path' => "src/S{$i}.php"], range(0, ReachabilityPolicy::MAX_REACHABILITY_PUBLIC_SURFACES));
        expect(ReachabilityPolicy::deadCodeDetectorProviderRequest()->accepts(['entries' => $entries]))->toBeFalse()
            ->and(ReachabilityPolicy::deadCodeDetectorProviderRequest()->accepts(['public' => $surfaces]))->toBeFalse();
    });

    test('rejects unknown keys inside a public surface — the surface vocabulary is closed', function () {
        expect(ReachabilityPolicy::deadCodeDetectorProviderRequest()->accepts([
            'public' => [['path' => 'src/Trellis.php', 'exports' => ['audit']]],
        ]))->toBeFalse();
    });
});
