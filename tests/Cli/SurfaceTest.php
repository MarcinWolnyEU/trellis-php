<?php

declare(strict_types=1);

/*
 * PHP additions — the CLI surface branches the process-level suites
 * (ExitCodesTest, GuideTest, PipeTest, RuntimeTest) prove only out of
 * process, re-proven in-process: guide output variants, the default drift
 * gate, the operational/internal error mapping in Main, the JSON error
 * envelope for conflicting flags, comparison JSON encoding (`{}` for empty
 * fact maps, persistent pairs, provider findings), the brand renderers, the
 * process streams, and the in-process memory-limit rule.
 */

use Symfony\Component\Console\Output\BufferedOutput;
use Trellis\Cli\AuditCommand;
use Trellis\Cli\BrandCommand;
use Trellis\Cli\CompareCommand;
use Trellis\Cli\Io;
use Trellis\Cli\Main;
use Trellis\Cli\Output;
use Trellis\Cli\Rendered;
use Trellis\Cli\Runtime;
use Trellis\Guides\Guides;
use Trellis\Report\AuditJson;
use Trellis\Tests\Audit\Fixtures\AuditFixtures as F;
use Trellis\Tests\Cli\Support\Cli;
use Trellis\Tests\Support\TempDir;

/** A stdout that fails on write — drives Main's internal-error branch. */
final class ExplodingOutput extends BufferedOutput
{
    protected function doWrite(string $message, bool $newline): void
    {
        throw new LogicException('stdout exploded');
    }
}

beforeEach(function () {
    $this->dir = TempDir::create('trellis-cli-surface-');
});

afterEach(function () {
    TempDir::remove($this->dir);
});

describe('guide (in-process)', function () {
    test('prints the guide text, markdown and {name, content} JSON', function () {
        $guide = Guides::getGuide('cleanup');
        expect(Cli::run(['guide', 'cleanup'])['stdout'])->toBe($guide['content'])
            ->and(Cli::run(['guide', 'cleanup', '--md'])['stdout'])->toBe($guide['content'])
            ->and(json_decode(Cli::run(['guide', 'cleanup', '--json'])['stdout'], true))->toBe($guide);
    });

    test('an unknown guide is exit 1 with the supported names; --json renders the error envelope', function () {
        $human = Cli::run(['guide', 'nope']);
        $json = Cli::run(['guide', 'nope', '--json']);
        expect($human['code'])->toBe(1)
            ->and($human['stderr'])->toBe("trellis: Unknown guide. Supported guides: cleanup.\n")
            ->and($json['code'])->toBe(1)
            ->and(json_decode($json['stderr'], true))->toBe(['error' => ['message' => 'Unknown guide. Supported guides: cleanup.']]);
    });

    test('conflicting --json/--md is exit 1 rendered as plain text', function () {
        $run = Cli::run(['guide', 'cleanup', '--json', '--md']);
        expect($run['code'])->toBe(1)
            ->and($run['stdout'])->toBe('')
            ->and($run['stderr'])->toBe("trellis: choose at most one of --json or --md\n");
    });
});

describe('Main error mapping', function () {
    test('drift fails by default when drift is detected (exit 2)', function () {
        $run = Cli::run(['drift', $this->dir]);
        expect($run['code'])->toBe(2)
            ->and($run['stdout'])->toContain('trellis drift')
            ->and($run['stderr'])->toMatch('/^trellis: canonical drift detected \(\d+ files\)\n$/');
    });

    test('a core operational error escaping a command is exit 1 with its message', function () {
        $db = "{$this->dir}/broken.db";
        file_put_contents($db, str_repeat('not a sqlite database ', 64));
        $run = Cli::run(['report', '--db', $db]);
        expect($run['code'])->toBe(1)
            ->and($run['stdout'])->toBe('')
            ->and($run['stderr'])->toStartWith('trellis: ')
            ->and($run['stderr'])->not->toContain('internal error');
    });

    test('any other failure is reported as an internal error, exit 1', function () {
        $io = new Io(new ExplodingOutput(), new BufferedOutput());
        $code = Main::run(['trellis', 'standards'], $io);
        \assert($io->stderr instanceof BufferedOutput);
        expect($code)->toBe(1)
            ->and($io->stderr->fetch())->toBe("trellis: internal error (LogicException): stdout exploded\n");
    });

    test('--version and an unknown command run in-process', function () {
        // symfony/console's writeln() ends help/version lines with PHP_EOL.
        expect(Cli::run(['--version']))->toBe(['code' => 0, 'stdout' => Trellis\Version::VERSION . PHP_EOL, 'stderr' => ''])
            ->and(Cli::run(['nope'])['code'])->toBe(1);
    });
});

describe('compare details', function () {
    test('a passing policy beside a failing one reports only the failing reasons', function () {
        $sloppy = F::auditFixture('sloppy');
        try {
            $a = "{$this->dir}/a.json";
            file_put_contents($a, AuditJson::renderAuditJson($sloppy->report));
        } finally {
            ($sloppy->cleanup)();
        }
        $config = "{$this->dir}/trellis.yaml";
        file_put_contents($config, "policy:\n  maxIndex: 100\n  failOnNew: [import-cycle]\n  regression: {}\n");
        $same = Cli::run(['compare', $a, $a, '--config', $config, '--json']);
        expect($same['code'])->toBe(0);
        $comparison = json_decode($same['stdout'], true);
        expect($comparison['findings']['persistent'])->not->toBe([])
            ->and($comparison['findings']['new'])->toBe([]);

        file_put_contents($config, "policy:\n  maxIndex: 0\n  failOnNew: [import-cycle]\n");
        $tripped = Cli::run(['compare', $a, $a, '--config', $config]);
        expect($tripped['code'])->toBe(2)
            ->and($tripped['stderr'])->toContain('policy max-index failed')
            ->and(substr_count($tripped['stderr'], "\n"))->toBe(1);
    });

    test('comparison JSON keeps empty fact maps as objects across every finding list', function () {
        $finding = ['kind' => 'import-cycle', 'path' => 'src/A.php', 'range' => ['start' => ['line' => 1], 'end' => ['line' => 1]], 'summary' => 's', 'facts' => []];
        $changes = ['new' => [$finding], 'resolved' => [$finding], 'persistent' => [['baseline' => $finding, 'current' => $finding, 'lineShift' => 0]]];
        $json = CompareCommand::comparisonJson([
            'compatibility' => ['comparable' => true, 'issues' => [], 'caveats' => []],
            'evidence' => ['providers' => [['providerId' => 'jscpd', 'findings' => $changes], ['providerId' => 'deptrac']]],
            'findings' => $changes,
        ]);
        expect(substr_count($json, '"facts": {}'))->toBe(8)
            ->and(json_decode($json, true)['evidence']['providers'][1])->toBe(['providerId' => 'deptrac']);
    });
});

describe('renderers and helpers', function () {
    test('brand renderers report a clean repository', function () {
        $report = ['repo' => 'x', 'rules' => ['a', 'b'], 'findings' => []];
        expect(BrandCommand::humanBrand($report))->toBe('trellis brand · x · 0 findings / 2 rules')
            ->and(BrandCommand::markdownBrand($report))->toBe("# Brand check `x`\n\nAll brand rules pass.\n");
    });

    test('a policy assessment without failed reasons still yields one reason line', function () {
        expect(AuditCommand::policyReasonLines(['failed' => true, 'results' => []]))->toBe(['a configured policy failed'])
            ->and(AuditCommand::policyReasonLines(['failed' => true, 'results' => [
                ['policy' => 'max-index', 'status' => 'pass', 'reasons' => []],
                ['policy' => 'new-findings', 'status' => 'fail', 'reasons' => [['code' => 'new-finding', 'message' => 'm']]],
            ]]))->toBe(['policy new-findings failed: m']);
    });

    test('writing a report onto a directory is an operational CliError', function () {
        expect(fn() => Output::writeReportFile($this->dir, 'human', new Rendered('x', [], '')))
            ->toThrow(Trellis\Cli\CliError::class, "could not write report to {$this->dir}");
    });

    test('the standard streams are the process stdout/stderr', function () {
        $io = Io::standard();
        expect($io->stdout)->toBeInstanceOf(Symfony\Component\Console\Output\StreamOutput::class)
            ->and($io->stderr)->toBeInstanceOf(Symfony\Component\Console\Output\StreamOutput::class)
            ->and(Io::processStream('stderr'))->toBeResource()
            ->and(Io::processStream('stdout'))->toBeResource();
    });

    test('raiseMemoryLimit applies the 2G floor, the override and the invalid-override warning in-process', function () {
        $previous = (string) ini_get('memory_limit');
        $warnings = [];
        try {
            ini_set('memory_limit', '1G');
            expect(Runtime::raiseMemoryLimit())->toBe('2G');
            ini_set('memory_limit', '3G');
            expect(Runtime::raiseMemoryLimit(''))->toBe('3G');
            expect(Runtime::raiseMemoryLimit('2560M'))->toBe('2560M');
            ini_set('memory_limit', '1G');
            expect(Runtime::raiseMemoryLimit('lots', static function (string $line) use (&$warnings): void {
                $warnings[] = $line;
            }))->toBe('2G');
        } finally {
            ini_set('memory_limit', $previous);
        }
        expect($warnings)->toBe(["trellis: ignoring invalid TRELLIS_MEMORY_LIMIT \"lots\" (expected -1 or e.g. 512M, 2G)\n"]);
    });
});
