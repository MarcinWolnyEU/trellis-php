<?php

declare(strict_types=1);

namespace Trellis\Tests\Safeguards\Support;

use Trellis\Safeguards\CiConfigs;
use Trellis\Safeguards\ShellMarks;

/**
 * The entry a walker reads from one CI file, and the commands in it: the unit under test of the walker suites. A file the CI would
 * refuse is read all the same (`refuse: false`); the rule for a refused file has its own tests. No upstream peer.
 */
final class Entries
{
    /**
     * The entry of a CI file at `$path`, read as the provider labelled `$label`.
     *
     * @return array<string, mixed>
     */
    public static function at(string $path, string $label, string $yaml): array
    {
        return CiConfigs::parseYamlFile($path, $label, $yaml, refuse: false)['entry'];
    }

    /**
     * The entry of a CI file of the provider labelled `$provider`, at a path that says nothing (`ci.yml`).
     *
     * @return array<string, mixed>
     */
    public static function of(string $provider, string $yaml): array
    {
        return self::at('ci.yml', $provider, $yaml);
    }

    /** @return array<string, mixed> the entry of a GitHub workflow at `.github/workflows/ci.yml` */
    public static function github(string $yaml): array
    {
        return self::at('.github/workflows/ci.yml', CiConfigs::GITHUB, $yaml);
    }

    /**
     * The texts of the commands of a CI file at `$path`, with the marks of the shell analysis: those that gate and those that do not.
     *
     * @return array{gating: list<string>, non: list<string>}
     */
    public static function texts(string $path, string $label, string $yaml): array
    {
        $entry = self::at($path, $label, $yaml);

        return ['gating' => array_column($entry['commands'], 'text'), 'non' => array_column($entry['nonGating'] ?? [], 'text')];
    }

    /**
     * The commands of an entry that gate, without the marks of the shell analysis.
     *
     * @param array<string, mixed> $entry
     * @return list<string>
     */
    public static function gating(array $entry): array
    {
        return array_map(ShellMarks::plain(...), array_column($entry['commands'], 'text'));
    }

    /**
     * The commands of an entry that do not gate, each with its reason.
     *
     * @param array<string, mixed> $entry
     * @return array<string, string>
     */
    public static function nonGating(array $entry): array
    {
        $found = [];
        foreach ($entry['nonGating'] ?? [] as $command) {
            $found[ShellMarks::plain($command['text'])] = $command['why'] ?? '';
        }

        return $found;
    }
}
