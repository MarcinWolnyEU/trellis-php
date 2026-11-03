<?php

declare(strict_types=1);

namespace Trellis\Tests\Safeguards\Support;

use Trellis\Tests\Support\TempDir;

/**
 * The evidence level a whole inspection gives a small repository: one made of the given files, of one CI file, or of one script as a
 * step of each CI; and the results themselves, for a test that reads a note or a location. In a script or a file, `%C` is the check
 * of {@see Steps::CHECK}. No upstream peer.
 */
final class Levels
{
    /** The level of a check that a gating step runs. */
    public const WIRED = 'structurally-wired';

    /** The level of a check that is set up, with no gating step that is known to run it. */
    public const CONFIGURED = 'configured';

    /**
     * The evidence level of a safeguard of a repository that holds only `$files` (`%C` in a file is the check).
     *
     * @param array<string, string> $files path => content
     */
    public static function of(array $files, string $kind = 'typecheck-script'): string
    {
        return self::result($files, $kind)['evidence'];
    }

    /**
     * The result `$id` (its level, locations and notes) of the inspection of a repository that holds only `$files`.
     *
     * @param array<string, string> $files path => content
     * @return array<string, mixed>
     */
    public static function result(array $files, string $id): array
    {
        return self::results($files)[$id];
    }

    /**
     * Every result by id of the inspection of a repository that holds only `$files` (`%C` in a file is the check), each parsed with
     * the report contract ({@see SafeguardFixtures::byId()}).
     *
     * @param array<string, string> $files path => content
     * @return array<string, array<string, mixed>>
     */
    public static function results(array $files): array
    {
        $repo = TempDir::create('trellis-levels-');
        try {
            TempDir::write($repo, array_map(Steps::withCheck(...), $files));

            return SafeguardFixtures::results($repo);
        } finally {
            TempDir::remove($repo);
        }
    }

    /**
     * The repositories of a text, each with the level it must read: blocks separated by a line `===`; the first line of a block is
     * `<label> => <level>`, and a line `#file <path>` starts a file of the repository.
     *
     * @return array<string, array{0: string, 1: array<string, string>}> label => the level the repository reads, and its files
     */
    public static function repositories(string $text): array
    {
        $blocks = [];
        foreach (explode("\n===\n", trim(str_replace("\r", '', $text))) as $block) {
            $parts = preg_split('~^#file (\S+)\n~m', $block . "\n", -1, PREG_SPLIT_DELIM_CAPTURE);
            assert($parts !== false);
            [$label, $level] = explode(' => ', trim((string) array_shift($parts)));
            $files = [];
            for ($i = 0; $i + 1 < count($parts); $i += 2) {
                $files[$parts[$i]] = $parts[$i + 1];
            }
            $blocks[$label] = [$level, $files];
        }

        return $blocks;
    }

    /** The level of `typecheck-script` of a repository whose only file is `$path` (and an empty composer.json when asked). */
    public static function ofFile(string $path, string $content, bool $withComposer = false): string
    {
        return OracleSteps::levelOf([$path => $content] + ($withComposer ? ['composer.json' => '{}'] : []))[0];
    }

    /** The level of `typecheck-script` of a workflow with one step; `$step`, `$job` and `$top` are further keys of the step, the job and the workflow (indented as there). */
    public static function ofGithubStep(string $script, string $step = '', string $job = '', string $top = ''): string
    {
        return self::ofFile('.github/workflows/ci.yml', $top . Steps::workflowWithKeys(Steps::withCheck($script), $step, $job));
    }

    /** The level of `typecheck-script` of a workflow given whole. */
    public static function ofWorkflow(string $yaml): string
    {
        return self::ofFile('.github/workflows/ci.yml', Steps::withCheck($yaml));
    }

    /** The level of `typecheck-script` of a `.gitlab-ci.yml` with one job; `$job` are further keys of the job and `$top` of the file. */
    public static function ofGitlabJob(string $script, string $job = '', string $top = ''): string
    {
        return self::ofFile('.gitlab-ci.yml', "{$top}test:\n  image: php:8.3\n{$job}  script:\n    - |\n" . OracleSteps::indent(Steps::withCheck($script), 6) . "\n");
    }

    /** The level of `typecheck-script` of a `.travis.yml`; `$rest` is the file after `language: php`. */
    public static function ofTravis(string $rest): string
    {
        return self::ofFile('.travis.yml', "language: php\n" . Steps::withCheck($rest));
    }

    /**
     * The level of `typecheck-script` of a script as a step of each CI: GitHub (default shell, `shell: bash`, `shell: sh`), Travis, GitLab
     * (a PHP and an Alpine image), CircleCI (default shell, `/bin/sh`) and a Jenkins `sh` step.
     *
     * @return array<string, string> surface => level
     */
    public static function onEveryCi(string $template): array
    {
        $script = Steps::withCheck($template);
        $gitlab = static fn(string $image): string => "image: {$image}\ntest:\n  script:\n    - |\n" . OracleSteps::indent($script, 6) . "\n";
        $circle = static fn(string $shell): string => "version: 2.1\njobs:\n  t:\n    docker:\n      - image: cimg/php:8.3\n    steps:\n      - run:\n{$shell}          command: |\n"
            . OracleSteps::indent($script, 12) . "\nworkflows:\n  w:\n    jobs:\n      - t\n";
        $jenkins = "pipeline {\n  agent any\n  stages {\n    stage('t') {\n      steps {\n        sh '''\n" . str_replace('\\', '\\\\', $script) . "\n'''\n      }\n    }\n  }\n}\n";
        $files = [
            'github' => ['.github/workflows/ci.yml' => Steps::workflowWithKeys($script)],
            'github bash' => ['.github/workflows/ci.yml' => Steps::workflowWithKeys($script, "        shell: bash\n")],
            'github sh' => ['.github/workflows/ci.yml' => Steps::workflowWithKeys($script, "        shell: sh\n")],
            'travis' => ['.travis.yml' => OracleSteps::file('travis', $script)[2]],
            'gitlab php' => ['.gitlab-ci.yml' => $gitlab('php:8.3-cli')],
            'gitlab alpine' => ['.gitlab-ci.yml' => $gitlab('alpine:3.20')],
            'circleci' => ['.circleci/config.yml' => $circle('')],
            'circleci sh' => ['.circleci/config.yml' => $circle("          shell: /bin/sh\n")],
            'jenkins' => ['Jenkinsfile' => $jenkins],
        ];

        return array_map(static fn(array $repo): string => self::of($repo), $files);
    }
}
