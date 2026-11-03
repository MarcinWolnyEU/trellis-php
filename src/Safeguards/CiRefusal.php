<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * One rule for a CI file the CI refuses (no upstream file; round 25): **any refusal anywhere in the file refuses the whole file**, and no command of it
 * is credited. A CI that refuses a configuration makes no pipeline of it (GitLab: the pipeline fails with a configuration error; GitHub: "a failed
 * workflow run for every new commit"; Semaphore: the pipeline fails on its YAML; CircleCI: the configuration does not compile), so a check in a job
 * that is valid on its own never runs either. Round 24 refused a job alone for a few of GitLab's errors. The reasons of each CI are in
 * {@see GitlabRefusal}, {@see GithubRefusal}, {@see CircleciRefusal}, {@see SemaphoreRefusal} and {@see TravisRefusal}; the commands of a refused file
 * are kept as non-gating, with the reason ({@see self::refused()}).
 *
 * @phpstan-import-type Walked from CiCollector
 */
final class CiRefusal
{
    public const PREFIX = 'the CI refuses the whole file: ';
    /** The prefix of a file that is not read as a whole, though the CI does not refuse it (Travis repairs what it does not know). */
    public const UNREAD = 'the file is not read as a whole: ';

    /**
     * Why the CI refuses a parsed file, or why the file is not read as a whole; `null` when neither.
     *
     * @param array<array-key, mixed> $data the parsed file (a GitLab file with its local includes merged in)
     * @param string $text the text of the file
     */
    public static function of(string $provider, array $data, string $text, CiBudget $budget): ?string
    {
        if ($provider === 'GitLab CI' && str_contains($text, '$[[')) {
            return 'the file interpolates $[[ … ]], which is not read';
        }
        $reason = match ($provider) {
            'GitHub Actions' => GithubRefusal::of($data, $text, $budget),
            'GitLab CI' => GitlabRefusal::of($data, $budget),
            'CircleCI' => CircleciRefusal::of($data, $budget),
            'Travis CI' => TravisRefusal::of($data, $budget),
            'Semaphore' => SemaphoreRefusal::of($data, $budget),
            default => null,
        };

        return $reason === null ? null : ($provider === 'Travis CI' ? self::UNREAD : self::PREFIX) . $reason;
    }

    /**
     * Why Jenkins refuses a Declarative Pipeline ({@see JenkinsRefusal}), with the prefix of a refusal; `null` when it does not. A pipeline over the
     * budget of the check is not credited either.
     */
    public static function jenkins(string $text, ?CiFiles $files): ?string
    {
        try {
            $reason = JenkinsRefusal::of($text, new CiBudget($files));
        } catch (CiLimitError) {
            $reason = 'the pipeline is too large to be checked';
        }

        return $reason === null ? null : ($reason === JenkinsRefusal::NO_AGENT ? self::UNREAD : self::PREFIX) . $reason;
    }

    /**
     * What a refused file runs: nothing that gates. Its commands are non-gating with the reason, its uses too, and the files it promotes are reached by
     * hand only.
     *
     * @param Walked $walked
     * @return Walked
     */
    public static function refused(array $walked, string $why): array
    {
        $moved = [];
        foreach ($walked['commands'] as $command) {
            $moved[] = (is_array($command) ? $command : ['text' => $command]) + ['why' => $why];
        }

        return [
            'commands' => [],
            'nonGating' => [...$walked['nonGating'], ...$moved],
            'uses' => [],
            'nonGatingUses' => [...$walked['nonGatingUses'], ...$walked['uses']],
            'externals' => $walked['externals'],
            'follow' => array_map(static fn(array $follow): array => ['file' => $follow['file'], 'manual' => true], $walked['follow']),
        ];
    }
}
