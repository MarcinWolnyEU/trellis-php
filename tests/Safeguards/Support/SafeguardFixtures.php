<?php

declare(strict_types=1);

namespace Trellis\Tests\Safeguards\Support;

use Trellis\Contract\Safeguard;
use Trellis\Safeguards\Inspect;
use Trellis\Support\Json;
use Trellis\Tests\Support\TempDir;

/**
 * Shared fixtures of the safeguard suites: the files of a temp repository, a composer.json, a workflow, the results of its inspection by id.
 * No upstream file of its own: the peer of the `put` / `manifest` / `workflow` / `byId` helpers that upstream repeats in
 * src/safeguards/*.test.ts. Contract validation uses the real schemas (`Trellis\Contract\Safeguard`), as upstream does.
 */
final class SafeguardFixtures
{
    /** Write `$content` to `$rel` under the temp repo, creating parent dirs. */
    public static function put(string $repo, string $rel, string $content): void
    {
        TempDir::write($repo, [$rel => $content]);
    }

    /**
     * Minimal composer.json: scripts map + extras, pretty-printed the way composer writes it (one script per line).
     *
     * @param array<string, string|list<string>> $scripts
     * @param array<string, mixed> $extra
     */
    public static function manifest(array $scripts, array $extra = []): string
    {
        return json_encode(
            ['name' => 'demo/demo', ...$extra, 'scripts' => Json::object($scripts)],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );
    }

    /**
     * A composer.json with the given `require-dev` packages and no scripts.
     *
     * @param array<string, string> $packages name => constraint
     */
    public static function requireDev(array $packages): string
    {
        return (string) json_encode(['name' => 'demo/demo', 'require-dev' => $packages], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    /**
     * The files of a repository whose composer.json requires `$packages` in require-dev.
     *
     * @param array<string, string> $packages name => constraint
     * @return array<string, string>
     */
    public static function requireDevFile(array $packages): array
    {
        return ['composer.json' => self::requireDev($packages)];
    }

    /**
     * The located ScriptEntry shape `Context::locateScripts()` produces.
     *
     * @param list<string> $commands
     * @return array{name: string, body: string, line: int, commands: list<string>}
     */
    public static function entry(string $name, array $commands, int $line): array
    {
        return ['name' => $name, 'body' => implode(' && ', $commands), 'line' => $line, 'commands' => $commands];
    }

    /**
     * A CI workflow with the given run steps (single scalar lines).
     *
     * @param list<string> $steps
     * @param list<string> $uses
     */
    public static function workflow(array $steps, array $uses = []): string
    {
        $lines = ['name: CI', 'on: push', 'jobs:', '  ci:', '    runs-on: ubuntu-latest', '    steps:'];
        foreach ($uses as $use) {
            $lines[] = "      - uses: {$use}";
        }
        foreach ($steps as $step) {
            $lines[] = "      - run: {$step}";
        }

        return implode("\n", $lines);
    }

    /**
     * A CI workflow GitHub accepts (`on:`, one job with `runs-on:`) around `$steps`: the items of `steps:` as YAML, indented by six
     * blanks. For what {@see self::workflow()} cannot say: a `uses:` with inputs, `continue-on-error`, another trigger.
     */
    public static function workflowOfSteps(string $steps, string $on = 'push'): string
    {
        return "on: {$on}\njobs:\n  a:\n    runs-on: ubuntu-latest\n    steps:\n{$steps}";
    }

    /**
     * Every result of the inspection of the repository at `$repo`, by id ({@see self::byId()}).
     *
     * @return array<string, array<string, mixed>>
     */
    public static function results(string $repo): array
    {
        return self::byId(Inspect::inspectSafeguards($repo)['results']);
    }

    /**
     * The result `$id` of the inspection of the repository at `$repo`.
     *
     * @return array<string, mixed>
     */
    public static function result(string $repo, string $id): array
    {
        return self::results($repo)[$id];
    }

    /**
     * Index results by id for direct lookups. Every result is parsed with the report contract on the way, so a location at a path the
     * contract rejects fails the test that produced it, wherever the path came from; and it is encoded as JSON, so a byte that is not
     * UTF-8 in any note fails the test too (the report would not be encodable).
     *
     * @param list<array<string, mixed>> $results
     * @return array<string, array<string, mixed>>
     */
    public static function byId(array $results): array
    {
        $map = [];
        foreach ($results as $result) {
            Safeguard::safeguardResult()->parse($result);
            json_encode($result, JSON_THROW_ON_ERROR);
            $map[$result['id']] = $result;
        }

        return $map;
    }

    /**
     * A real (empty) Git directory layout, created directly on disk: hooks under `.git/hooks` are local, uncommitted state and must
     * grant nothing.
     */
    public static function gitLayout(string $repo): void
    {
        foreach (['.git/objects/info', '.git/objects/pack', '.git/refs/heads', '.git/refs/tags', '.git/info'] as $dir) {
            mkdir($repo . '/' . $dir, 0777, true);
        }
        TempDir::write($repo, [
            '.git/HEAD' => "ref: refs/heads/main\n",
            '.git/config' => "[core]\n\trepositoryformatversion = 0\n\tfilemode = false\n\tbare = false\n",
            '.git/description' => "Unnamed repository; edit this file 'description' to name the repository.\n",
            '.git/info/exclude' => "# git ls-files --others --exclude-from=.git/info/exclude\n",
            '.git/hooks/pre-commit.sample' => "#!/bin/sh\nexit 0\n",
        ]);
    }
}
