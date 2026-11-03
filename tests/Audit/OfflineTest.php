<?php

declare(strict_types=1);

/*
 * Port of src/audit/offline.test.ts — the offline, no-model, zero-footprint
 * invariants (SPEC §8) of the public audit paths.
 *
 * Upstream spawns its CLI, SDK and fleet under a preload guard that replaces
 * every child-process and `fetch` entry point with a throwing stub. The PHP
 * peer runs each public path — `php bin/trellis audit|fleet`, the SDK
 * (`Trellis\Client\Client::audit|fleet`) and the audit service they fold
 * (`Run::runWorkspaceAudit`) — in a child PHP process whose process and
 * network functions are removed (`disable_functions` — a call is a fatal
 * "undefined function" Error) with `allow_url_fopen=0`, an empty PATH, and
 * HOME / USERPROFILE / TMP / TEMP / TMPDIR / TRELLIS_DB all pointing inside
 * the snapshotted work dir. The workspace is hostile: a `trellis.config.php`,
 * a Git hook and composer scripts that would write marker files if anything
 * executed them. A byte-level snapshot of the whole work dir (workspace,
 * fake home, temp, DB location, runner scripts, targets file) must be
 * unchanged after the CLI, SDK and fleet audits, after a default and a
 * provider-requesting service audit; with `history` the only new file is the
 * requested database.
 */

use Trellis\Audit\Run;
use Trellis\Contract\Report;
use Trellis\Report\AuditJson;
use Trellis\Support\Json;
use Trellis\Tests\Audit\Fixtures\AuditFixtures as F;
use Trellis\Tests\Audit\Fixtures\Snapshot;
use Trellis\Tests\Support\TempDir;

/** Process, network and dynamic-loading entry points removed from the child. */
const AUDIT_FORBIDDEN_FUNCTIONS = [
    'exec', 'shell_exec', 'system', 'passthru', 'proc_open', 'popen', 'pcntl_exec', 'pcntl_fork',
    'fsockopen', 'pfsockopen', 'stream_socket_client', 'stream_socket_server', 'socket_create',
    'socket_connect', 'curl_init', 'curl_exec', 'curl_multi_exec', 'mail', 'dl',
    'gethostbyname', 'gethostbynamel', 'dns_get_record', 'checkdnsrr', 'getmxrr',
];

beforeEach(function () {
    $this->work = TempDir::create('trellis-offline-');
    $this->root = "{$this->work}/workspace";
    mkdir($this->root);
    F::seedFixtureRepo($this->root, 'sloppy');
    // These would leave marker files if the audit executed config, scripts or hooks.
    TempDir::write($this->root, [
        'trellis.config.php' => "<?php\nfile_put_contents(__DIR__ . '/executed-config', '1');\nthrow new RuntimeException('executed config');\n",
        'composer.json' => json_encode([
            'name' => 'fixture/offline',
            'autoload' => ['psr-4' => ['Fixture\\' => 'src/']],
            'scripts' => [
                'verify' => 'php -r "file_put_contents(\'executed-verify\', 1);"',
                'test' => 'php -r "file_put_contents(\'executed-test\', 1); exit(92);"',
                'post-install-cmd' => 'php -r "file_put_contents(\'executed-install\', 1);"',
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
        '.git/hooks/pre-commit' => "#!/bin/sh\ntouch executed-hook\nexit 93\n",
    ]);
    foreach (['home', 'tmp'] as $dir) {
        mkdir("{$this->work}/{$dir}");
        file_put_contents("{$this->work}/{$dir}/.keep", '');
    }
    $checkout = str_replace('\\', '/', dirname(__DIR__, 2));
    $this->cli = "{$checkout}/bin/trellis";
    $autoload = var_export("{$checkout}/vendor/autoload.php", true);
    // The service runner: the audit service, its result as JSON on stdout.
    file_put_contents("{$this->work}/runner.php", <<<PHP
        <?php
        declare(strict_types=1);
        require {$autoload};
        \$opts = json_decode(\$argv[2], true, 512, JSON_THROW_ON_ERROR);
        if (isset(\$opts['providers'])) {
            \$opts['config'] = \\Trellis\\Contract\\Config::auditConfig()->parse(['providers' => \$opts['providers']]);
            unset(\$opts['providers']);
        }
        \$result = \\Trellis\\Audit\\Run::runWorkspaceAudit(\$argv[1], \$opts);
        echo json_encode([
            'report' => \\Trellis\\Contract\\Report::auditReport()->dump(\$result['report']),
            'policyFailed' => \$result['policy']['failed'],
            'historyRunId' => \$result['historyRunId'] ?? null,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        PHP);
    // The SDK runner (upstream's `sdk.ts`): a direct audit and a fleet audit.
    file_put_contents("{$this->work}/sdk.php", <<<PHP
        <?php
        declare(strict_types=1);
        require {$autoload};
        \$schema = \\Trellis\\Contract\\Report::auditReport();
        \$direct = \\Trellis\\Client\\Client::audit(\$argv[1]);
        \$fleet = \\Trellis\\Client\\Client::fleet(\$argv[2]);
        echo json_encode([
            'direct' => ['report' => \$schema->dump(\$direct['report']), 'hasHistoryRunId' => isset(\$direct['historyRunId'])],
            'fleet' => array_map(
                static fn(array \$entry): ?array => isset(\$entry['report']) ? \$schema->dump(\$entry['report']) : null,
                \$fleet['entries'],
            ),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        PHP);
    $this->targets = "{$this->work}/targets.yaml";
    file_put_contents($this->targets, "targets:\n  - id: offline\n    path: " . json_encode($this->root, JSON_UNESCAPED_SLASHES) . "\n");
    /*
     * Run `php <args…>` in a guarded child: no process/network functions, no
     * URL streams, no PATH, and every writable default location inside $work.
     * It must exit 0 with nothing on stderr; returns its stdout.
     */
    $this->spawnGuarded = function (array $args): string {
        $env = [
            'PATH' => '',
            'HOME' => "{$this->work}/home",
            'USERPROFILE' => "{$this->work}/home",
            'TMP' => "{$this->work}/tmp",
            'TEMP' => "{$this->work}/tmp",
            'TMPDIR' => "{$this->work}/tmp",
            'TRELLIS_DB' => "{$this->work}/unexpected.db",
        ];
        foreach (['SystemRoot', 'SYSTEMROOT', 'windir'] as $name) {
            $value = getenv($name);
            if ($value !== false) {
                $env[$name] = $value;
            }
        }
        $command = [
            PHP_BINARY,
            '-d', 'disable_functions=' . implode(',', AUDIT_FORBIDDEN_FUNCTIONS),
            '-d', 'allow_url_fopen=0',
            '-d', 'allow_url_include=0',
            '-d', 'display_errors=stderr',
            ...$args,
        ];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->root, $env);
        expect($process)->not->toBeFalse();
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        expect(['code' => $code, 'stderr' => $stderr])->toBe(['code' => 0, 'stderr' => '']);

        return $stdout;
    };
    $this->runGuarded = fn(array $opts = []): array => Json::decode(($this->spawnGuarded)([
        "{$this->work}/runner.php",
        $this->root,
        json_encode((object) $opts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
    ]));
});


afterEach(function () {
    TempDir::remove($this->work);
});

/** The canonical JSON of a report's measurement payload. */
function auditPayloadJson(array $report): string
{
    return AuditJson::renderAuditJson(Report::measurementPayload($report));
}

describe('offline public audit path', function () {
    test('audits through CLI, SDK and fleet without tools, credentials, execution or writes', function () {
        $before = Snapshot::files($this->work);
        $cli = Report::auditReport()->parse(Json::decode(($this->spawnGuarded)([$this->cli, 'audit', $this->root, '--json'])));
        $sdk = Json::decode(($this->spawnGuarded)(["{$this->work}/sdk.php", $this->root, $this->targets]));
        $direct = Report::auditReport()->parse($sdk['direct']['report']);
        expect(auditPayloadJson($cli))->toBe(auditPayloadJson($direct))
            ->and($sdk['direct']['hasHistoryRunId'])->toBeFalse()
            ->and($sdk['fleet'])->toHaveCount(1)
            ->and(auditPayloadJson(Report::auditReport()->parse($sdk['fleet'][0])))->toBe(auditPayloadJson($direct));
        $fleetCli = Json::decode(($this->spawnGuarded)([$this->cli, 'fleet', '--targets', $this->targets, '--json']));
        expect($fleetCli['entries'])->toHaveCount(1)
            ->and(auditPayloadJson(Report::auditReport()->parse($fleetCli['entries'][0]['report'])))->toBe(auditPayloadJson($direct))
            ->and($direct['score']['index'])->toBeGreaterThan(0)
            // No marker, no database, no temp file, no overwrite anywhere.
            ->and(Snapshot::files($this->work))->toBe($before);
    });

    test('audits without tools, credentials, execution, network or writes', function () {
        $before = Snapshot::files($this->work);
        $child = ($this->runGuarded)();
        // Stateless: no history row, no database anywhere, no marker, no temp file.
        expect($child['historyRunId'])->toBeNull()
            ->and(Snapshot::files($this->work))->toBe($before);
        // The guarded child measured exactly what an in-process audit measures.
        $direct = Run::runWorkspaceAudit($this->root);
        expect(auditPayloadJson($child['report']))->toBe(auditPayloadJson($direct['report']))
            ->and($child['report']['score']['index'])->toBeGreaterThan(0)
            ->and(Snapshot::files($this->work))->toBe($before);
    });

    test('a provider-requesting audit stages, launches and writes nothing in phase 1', function () {
        $before = Snapshot::files($this->work);
        $child = ($this->runGuarded)(['providers' => [
            'jscpd' => ['mode' => 'exact'],
            'deptrac' => ['rules' => [['kind' => 'unresolved', 'name' => 'no-unresolved']]],
            'dead-code-detector' => ['tests' => 'excluded'],
            'sonarphp' => [],
        ]]);
        $states = [];
        foreach ($child['report']['evidence']['analyses'] as $analysis) {
            $states[$analysis['provider']['id']] = $analysis['state'];
        }
        expect($states)->toBe([
            'dead-code-detector' => 'unsupported',
            'deptrac' => 'unsupported',
            'jscpd' => 'unsupported',
            'sonarphp' => 'unsupported',
            'trellis.complexity' => 'complete',
            'trellis.dependency-graph' => 'complete',
            'trellis.duplication' => 'complete',
            'trellis.import-cycles' => 'complete',
        ])->and(Snapshot::files($this->work))->toBe($before);
    });

    test('history writes exactly the requested database and nothing else', function () {
        $before = Snapshot::files($this->work);
        $child = ($this->runGuarded)(['history' => true, 'db' => "{$this->work}/history.db"]);
        expect($child['historyRunId'])->toBeInt();
        $after = Snapshot::files($this->work);
        expect(array_keys(array_diff_key($after, $before)))->toBe(['history.db'])
            ->and(array_diff_key($before, $after))->toBe([])
            ->and(array_intersect_key($after, $before))->toBe($before);
    });

    test('a forbidden function really is unavailable in the guarded child', function () {
        // Guard self-check: the child's sandbox would turn any process launch
        // into a fatal error — so a clean exit above proves none was attempted.
        file_put_contents("{$this->work}/probe.php", "<?php\nexec('echo leaked');\n");
        $process = proc_open(
            [PHP_BINARY, '-d', 'disable_functions=' . implode(',', AUDIT_FORBIDDEN_FUNCTIONS), '-d', 'display_errors=stderr', "{$this->work}/probe.php"],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($process))->not->toBe(0)
            ->and($stdout . $stderr)->toContain('Call to undefined function exec()')
            ->and($stdout)->not->toContain('leaked');
    });
});
