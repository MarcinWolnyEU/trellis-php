<?php

declare(strict_types=1);

// The PHP steps of the bash oracle (see regenerate.sh). Nothing in the product or in the test suite runs this: it is a maintenance
// tool that builds the frozen fixture oracle.json.
//
//   php build.php shapes
//       print the scripts (a JSON list of {id, script}): every core of `OracleCores::all()` crossed with three prefixes (none,
//       `set -o pipefail`, `set +e`) and two suffixes (none, `echo done`). The id is the position of the core in the list.
//   php -d auto_prepend_file=<repo>/vendor/autoload.php build.php freeze <out.json> <runs.tsv>...   (the scripts on standard input)
//       write the fixture: for each script, whether it gates in a real shell under GitHub's default shell (`bash -e`), under
//       `shell: bash` (`-eo pipefail`), as a Travis item (`eval`, no `-e`) and under `/bin/sh -e` in dash and in busybox ash, and
//       whether trellis reads it as structurally wired now. Each <runs.tsv> is the file of one container (a part of the ids, some
//       of the shells; its first line `#shells …` names them); the parts are joined by id. A shape with a cell that did not
//       settle (`?`), or without all its cells, is dropped and listed under `dropped`: the fixture holds only shapes whose verdict
//       is the same in every run.
//   php -d auto_prepend_file=<repo>/vendor/autoload.php build.php refresh <oracle.json> [--accept-wired-change]
//       read every script again, without a shell, and rewrite only the `*Wired` columns: what trellis reads now (the verdicts of
//       the shells do not change with the code). It prints every shape whose reading changed, and writes nothing, and fails,
//       unless `--accept-wired-change` is given. The number of shapes read as wired is pinned in BashOracleTest, which this tool
//       never writes.
//
// `freeze` and `refresh` read the scripts with trellis, and the caller gives them the autoloader (`-d auto_prepend_file=…`): this
// file includes nothing outside tests/Safeguards. `shapes` needs none.
//
// Columns: script; githubGates bashGates travisGates dashGates ashGates (1 when the check ran and the script fails with the failing
// check); githubWired bashWired travisWired shWired (what trellis reads: `sh` is GitHub's `shell: sh`, the reading for dash and for
// ash); then, for each of github bash travis dash ash, the environments A (no `composer.json`, no file the tests ask for) and B
// (every such file and the variables of a CI): what the script did with the failing check there: 1 the check ran and the script
// failed, 0 the check ran and the script passed, 2 it did not run and the script failed, 3 it did not run and the script passed.
// A script read as wired is a false wired when it passes with the failing check in an environment where the check ran (0), or when
// the check ran in neither and the script passed in one of them (a 3 and a 2 or 3: it is unreachable, and it passes). A script that
// fails before the check in both environments is not a false wired (the step fails); a script that gates in one environment and
// does not run the check in the other is fine: a guard.

require_once __DIR__ . '/../OracleCores.php';

use Trellis\Tests\Safeguards\Fixtures\OracleCores;
use Trellis\Tests\Safeguards\Support\OracleSteps;

/** The shells of the runs files, in the order of the columns of the fixture. */
const SHELLS = ['github', 'bash', 'travis', 'dash', 'ash'];
/** The readings of trellis, in the order of their columns: the shells dash and ash have the one of `shell: sh`. */
const READERS = ['github', 'bash', 'travis', 'sh'];

$command = $argv[1] ?? '';
if ($command === 'shapes') {
    $prefixes = ['' => '', 'pf' => "set -o pipefail\n", 'se' => "set +e\n"];
    $suffixes = ['' => '', 'd' => "\necho done"];
    $out = [];
    foreach (OracleCores::all() as $index => $core) {
        foreach ($prefixes as $prefixKey => $prefix) {
            foreach ($suffixes as $suffixKey => $suffix) {
                $out[] = ['id' => "c{$index}-{$prefixKey}-{$suffixKey}", 'script' => $prefix . $core . $suffix];
            }
        }
    }
    echo json_encode($out, JSON_UNESCAPED_SLASHES);
    exit(0);
}
if ($command !== 'freeze' && $command !== 'refresh') {
    fwrite(STDERR, "usage: php build.php shapes | freeze <out.json> <runs.tsv>... | refresh <oracle.json> [--accept-wired-change]\n");
    exit(2);
}
if (!class_exists(OracleSteps::class)) {
    fwrite(STDERR, "build.php {$command} reads the scripts with trellis: start it with the autoloader, php -d auto_prepend_file=<repo>/vendor/autoload.php build.php {$command} ...\n");
    exit(2);
}

/**
 * @param list<array<int, mixed>> $shapes
 * @param list<string> $dropped
 */
function write(string $path, array $shapes, array $dropped): void
{
    $lines = array_map(static fn(array $shape): string => '    ' . json_encode($shape, JSON_UNESCAPED_SLASHES), $shapes);
    $columns = ['script', 'githubGates', 'bashGates', 'travisGates', 'dashGates', 'ashGates', 'githubWired', 'bashWired', 'travisWired', 'shWired',
        'githubA', 'githubB', 'bashA', 'bashB', 'travisA', 'travisB', 'dashA', 'dashB', 'ashA', 'ashB'];
    file_put_contents($path, "{\n  \"columns\": " . json_encode($columns) . ",\n  \"dropped\": " . json_encode($dropped, JSON_UNESCAPED_SLASHES) . ",\n  \"shapes\": [\n" . implode(",\n", $lines) . "\n  ]\n}\n");
}

/** What a run with the failing stub did: 1 the check ran and the script failed, 0 it ran and the script passed, 2 it did not run and the script failed, 3 it did not run and the script passed. */
function ran(string $cell): int
{
    $failed = (int) substr($cell, 0, -1) !== 0;
    if (str_ends_with($cell, 'R')) {
        return $failed ? 1 : 0;
    }

    return $failed ? 2 : 3;
}

/** @return array{0: int, 1: int, 2: int, 3: int} whether trellis reads the script as a CI step with a gating typecheck, for each reading */
function wired(string $script): array
{
    return array_map(static fn(string $reader): int => (int) OracleSteps::wired($reader, $script), READERS);
}

/** @param list<array<int, mixed>> $shapes */
function summary(array $shapes, int $dropped): string
{
    $count = static fn(int $column): int => count(array_filter($shapes, static fn(array $shape): bool => $shape[$column] === 1));

    return sprintf(
        'shapes: %d (dropped as racy: %d); the shell gates: github %d, bash %d, travis %d, dash %d, ash %d; read as wired: github %d, bash %d, travis %d, sh %d (pin them in BashOracleTest)',
        count($shapes),
        $dropped,
        $count(1),
        $count(2),
        $count(3),
        $count(4),
        $count(5),
        $count(6),
        $count(7),
        $count(8),
        $count(9),
    );
}

if ($command === 'refresh') {
    $accept = in_array('--accept-wired-change', $argv, true);
    $fixture = json_decode((string) file_get_contents($argv[2]), true);
    $new = [];
    $changed = 0;
    foreach ($fixture['shapes'] as $shape) {
        $now = wired($shape[0]);
        foreach (READERS as $k => $reader) {
            if ($shape[6 + $k] !== $now[$k]) {
                $changed++;
                $gates = $shape[1 + min($k, 4)] === 1;
                echo ($shape[6 + $k] === 1 ? 'WIRED -> NOT ' : 'NOT -> WIRED ') . str_pad($reader, 7) . ' (the shell ' . ($gates ? 'gates' : 'does not gate') . ') ' . str_replace("\n", ' ⏎ ', $shape[0]) . "\n";
            }
        }
        $new[] = [...array_slice($shape, 0, 6), ...$now, ...array_slice($shape, 10)];
    }
    echo $changed, " reading(s) changed\n", summary($new, count($fixture['dropped'] ?? [])), "\n";
    if ($changed > 0 && !$accept) {
        fwrite(STDERR, "refusing to rewrite the wired columns: review the shapes above, and pass --accept-wired-change if every change is intended\n");
        exit(1);
    }
    write($argv[2], $new, $fixture['dropped'] ?? []);
    exit(0);
}

$scripts = [];
foreach (json_decode((string) file_get_contents('php://stdin'), true) as $shape) {
    $scripts[$shape['id']] = $shape['script'];
}
// the cells of each shell, by id, from every runs file
$cells = [];
foreach (array_slice($argv, 3) as $file) {
    $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    $header = array_shift($lines);
    $shells = explode(' ', substr((string) $header, strlen('#shells ')));
    foreach ($lines as $line) {
        $columns = explode("\t", $line);
        $id = array_shift($columns);
        foreach ($shells as $k => $shell) {
            $cells[$id][$shell] = array_slice($columns, 3 * $k, 3);
        }
    }
}
$shapes = [];
$dropped = [];
foreach ($scripts as $id => $script) {
    $row = $cells[$id] ?? [];
    $settled = count($row) === count(SHELLS);
    foreach ($row as $three) {
        foreach ($three as $cell) {
            $settled = $settled && preg_match('~^\d+[RN]$~', $cell) === 1;
        }
    }
    if (!$settled) {
        $dropped[] = $script;
        continue;
    }
    $verdicts = [];
    $environments = [];
    foreach (SHELLS as $shell) {
        // the cells of a shell: environment A with the failing stub, A with the passing stub, B with the failing stub
        [$failing, , $failingB] = $row[$shell];
        $verdicts[] = (int) (str_ends_with($failing, 'R') && (int) substr($failing, 0, -1) !== 0);
        $environments[] = ran($failing);
        $environments[] = ran($failingB);
    }
    $shapes[] = [$script, ...$verdicts, ...wired($script), ...$environments];
}
write($argv[2], $shapes, $dropped);
echo summary($shapes, count($dropped)), "\n";
