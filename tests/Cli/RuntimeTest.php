<?php

declare(strict_types=1);

/*
 * PHP-only: the CLI entry point's process tuning (Trellis\Cli\Runtime, no
 * upstream peer) — the 2G memory-limit floor with its TRELLIS_MEMORY_LIMIT
 * override, and the cycle-collector bracket around the audit. The
 * memory-limit cases spawn `php bin/trellis` with a chosen `-d memory_limit`
 * and read the effective limit back through a probe.
 */

use Trellis\Cli\Runtime;
use Trellis\Tests\Support\TempDir;

/** Run `php -d memory_limit=$limit` with bin/trellis's raise applied; returns the effective limit. */
function effectiveMemoryLimit(string $limit, ?string $override): string
{
    $dir = TempDir::create('trellis-runtime-');
    try {
        $autoload = var_export(str_replace('\\', '/', dirname(__DIR__, 2)) . '/vendor/autoload.php', true);
        file_put_contents("{$dir}/probe.php", "<?php\nrequire {$autoload};\n"
            . "\$o = getenv('TRELLIS_MEMORY_LIMIT');\n"
            . "echo \\Trellis\\Cli\\Runtime::raiseMemoryLimit(\$o === false ? null : \$o);\n");
        $process = proc_open(
            [PHP_BINARY, '-d', "memory_limit={$limit}", "{$dir}/probe.php"],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            Trellis\Tests\Cli\Support\Cli::childEnv(['TRELLIS_MEMORY_LIMIT' => $override]),
        );
        $out = stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        proc_close($process);

        return trim((string) $out);
    } finally {
        TempDir::remove($dir);
    }
}

describe('Runtime::raiseMemoryLimit', function () {
    test('raises a lower limit to 2G', function () {
        expect(effectiveMemoryLimit('128M', null))->toBe('2G')
            ->and(effectiveMemoryLimit('1G', null))->toBe('2G');
    });

    test('keeps an unlimited or higher limit', function () {
        expect(effectiveMemoryLimit('-1', null))->toBe('-1')
            ->and(effectiveMemoryLimit('4G', null))->toBe('4G')
            ->and(effectiveMemoryLimit('2G', null))->toBe('2G');
    });

    test('TRELLIS_MEMORY_LIMIT overrides the value verbatim; an invalid one is ignored', function () {
        expect(effectiveMemoryLimit('128M', '512M'))->toBe('512M')
            ->and(effectiveMemoryLimit('4G', '-1'))->toBe('-1')
            ->and(effectiveMemoryLimit('128M', 'lots'))->toBe('2G');
    });

    test('parses ini quantities', function () {
        expect(Runtime::bytes('-1'))->toBe(-1)
            ->and(Runtime::bytes('2G'))->toBe(2 * 1024 ** 3)
            ->and(Runtime::bytes('512M'))->toBe(512 * 1024 ** 2)
            ->and(Runtime::bytes('1024'))->toBe(1024);
    });
});

describe('Runtime::withoutGc', function () {
    test('disables the cycle collector during the work and restores it afterwards', function () {
        gc_enable();
        $during = Runtime::withoutGc(static fn(): bool => gc_enabled());
        expect($during)->toBeFalse()
            ->and(gc_enabled())->toBeTrue();
    });

    test('restores the collector when the work throws', function () {
        gc_enable();
        expect(fn() => Runtime::withoutGc(static fn() => throw new RuntimeException('boom')))
            ->toThrow(RuntimeException::class, 'boom')
            ->and(gc_enabled())->toBeTrue();
    });

    test('leaves a disabled collector disabled', function () {
        gc_disable();
        try {
            Runtime::withoutGc(static fn(): int => 1);
            expect(gc_enabled())->toBeFalse();
        } finally {
            gc_enable();
        }
    });
});

describe('Runtime::installMemoryExhaustionHandler', function () {
    test('turns an exhausted memory limit into exit 1 with an actionable hint', function () {
        $dir = TempDir::create('trellis-oom-');
        try {
            $autoload = var_export(str_replace('\\', '/', dirname(__DIR__, 2)) . '/vendor/autoload.php', true);
            file_put_contents("{$dir}/probe.php", "<?php\nrequire {$autoload};\n"
                . "\\Trellis\\Cli\\Runtime::installMemoryExhaustionHandler();\n"
                . "\$hog = [];\nwhile (true) { \$hog[] = str_repeat('x', 1024 * 1024); }\n");
            $process = proc_open(
                [PHP_BINARY, '-d', 'memory_limit=32M', '-d', 'display_errors=0', '-d', 'log_errors=0', "{$dir}/probe.php"],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
            );
            $out = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            $code = proc_close($process);

            expect($code)->toBe(1)
                ->and($out)->toBe('')
                ->and($err)->toBe(Runtime::memoryExhaustionMessage('32M'))
                ->and($err)->toContain('TRELLIS_MEMORY_LIMIT');
        } finally {
            TempDir::remove($dir);
        }
    });

    test('stays silent for other fatal errors', function () {
        $dir = TempDir::create('trellis-oom-');
        try {
            $autoload = var_export(str_replace('\\', '/', dirname(__DIR__, 2)) . '/vendor/autoload.php', true);
            file_put_contents("{$dir}/probe.php", "<?php\nrequire {$autoload};\n"
                . "\\Trellis\\Cli\\Runtime::installMemoryExhaustionHandler();\n"
                . "undefined_function_for_trellis_test();\n");
            $process = proc_open(
                [PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=0', "{$dir}/probe.php"],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
            );
            stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            $code = proc_close($process);

            expect($code)->toBe(255)
                ->and($err)->not->toContain('ran out of memory');
        } finally {
            TempDir::remove($dir);
        }
    });
});
