<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

use Symfony\Component\Yaml\Tag\TaggedValue;

/**
 * The keys of a CI file, by position (no upstream file; round 24). Rounds 13 to 23 read the keys their authors knew to matter, and every other key went by
 * unread: `allow_failure: exit_codes:`, `inherit: variables:` as a list, `parallel: matrix:`, a Travis `stages:` entry, a CircleCI `filters:` were each
 * found by a review. The reading is turned round: the positions the walkers read have **the list of the keys they may hold**, taken from the
 * documentation of the CI (`docs/parity/safeguards-ci-keys.md`), and a key that is not on the list of its position costs the credit of what stands there.
 * Round 25: a key a CI refuses refuses the whole file, by the schema of each CI ({@see CiRefusal}): `github.root` is the list of that check
 * ({@see GithubRefusal}); GitLab's refusal has the entries of GitLab's own source ({@see GitlabRefusal}), and the `gitlab.*` lists here are the key
 * table's.
 *
 * A list holds the keys the walker **reads** (it evaluates them, or lets a form it does not evaluate cost credit itself) and the **neutral** ones, which
 * cannot keep the job from running nor let its failure pass (`cache:`, `artifacts:`, `services:`, `timeout:`, …).
 */
final class CiKeys
{
    private const LISTS = [
        // GitLab (docs.gitlab.com/ci/yaml): global keywords; a root key that is none of them is a job
        'gitlab.root' => 'stages variables include workflow default image services cache before_script after_script spec',
        'gitlab.job' => 'script before_script after_script run when allow_failure rules only except needs dependencies inherit parallel extends trigger variables image stage'
            . ' services cache artifacts coverage tags timeout retry interruptible environment release resource_group secrets id_tokens hooks dast_configuration identity pages publish manual_confirmation start_in',
        'gitlab.default' => 'after_script artifacts before_script cache hooks id_tokens image interruptible retry services tags timeout',
        'gitlab.workflow' => 'rules name auto_cancel',
        'gitlab.inherit' => 'default variables',
        'gitlab.only' => 'refs variables changes kubernetes',
        'gitlab.parallel' => 'matrix',
        // CircleCI (circleci.com/docs/reference/configuration-reference): a key at the root that is none of the documented ones holds anchors, and is no job
        'circleci.job' => 'docker machine macos executor shell parameters steps working_directory parallelism environment resource_class retention circleci_ip_ranges description',
        'circleci.run' => 'command name shell environment background working_directory no_output_timeout when max_auto_reruns auto_rerun_delay',
        'circleci.when' => 'condition steps',
        'circleci.workflow' => 'jobs when unless triggers version max_auto_reruns',
        'circleci.command' => 'steps parameters description',
        // GitHub Actions (docs.github.com, "Workflow syntax"): the step keys `background`, `wait`, `wait-all`, `cancel` and `parallel` are not read (a step
        // in the background fails the job only where it is waited for)
        // (round 25: consulted by GithubRefusal; `description` is a key of the root in GitHub's schema)
        'github.root' => 'name run-name description on permissions env defaults concurrency cache-mode jobs',
        'github.job' => 'name permissions needs if runs-on snapshot environment concurrency cache-mode outputs env defaults steps timeout-minutes strategy continue-on-error container services uses with secrets',
        'github.strategy' => 'matrix fail-fast max-parallel',
        'github.step' => 'id if name uses run working-directory shell with env continue-on-error timeout-minutes',
        // Semaphore (docs.semaphore.io/reference/pipeline-yaml)
        'semaphore.block' => 'name dependencies task skip run partial_rerun execution_time_limit',
        'semaphore.task' => 'jobs agent prologue epilogue env_vars secrets',
        'semaphore.job' => 'name commands commands_file env_vars priority matrix parallelism execution_time_limit',
    ];

    /** The first key of a map that is not on the list of its position, or `null` when every key is. */
    public static function unknown(string $position, mixed $map): ?string
    {
        static $sets = [];
        $known = $sets[$position] ??= array_flip(explode(' ', self::LISTS[$position]));
        foreach (CiWalk::map($map) as $key => $value) {
            if (!isset($known[(string) $key])) {
                // (the key goes into a note of the report: only its plain characters)
                return (string) preg_replace('~[^\w.-]~', '?', substr((string) $key, 0, 40));
            }
        }

        return null;
    }

    /** Whether a value holds a YAML tag (`!reference`, `!!binary`, …) anywhere in it: what stands there is not what is written. Every node is charged. */
    public static function tagged(mixed $value, CiBudget $budget): bool
    {
        $budget->node();
        if ($value instanceof TaggedValue) {
            return true;
        }
        foreach (is_array($value) ? $value : [] as $inner) {
            if (self::tagged($inner, $budget)) {
                return true;
            }
        }

        return false;
    }
}
