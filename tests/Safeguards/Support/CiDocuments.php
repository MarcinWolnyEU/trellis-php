<?php

declare(strict_types=1);

namespace Trellis\Tests\Safeguards\Support;

use Symfony\Component\Yaml\Tag\TaggedValue;

/**
 * The parsed CI documents of the type fuzz: every node of a document is replaced, in turn, by a value of each YAML type, and a
 * walker must return its shape without a diagnostic. Two sets of documents, the paths to the nodes of one, and a document with one
 * node replaced. No upstream peer.
 */
final class CiDocuments
{
    /**
     * A rich document per provider, and variants that reach the branches of a walker (a manual workflow, a trigger job, `allow_failures` …).
     *
     * @return array<string, array<array-key, mixed>>
     */
    public static function rich(): array
    {
        return [
            'github' => [
                'on' => ['push', 'workflow_dispatch'],
                'defaults' => ['run' => ['shell' => 'bash']],
                'jobs' => [
                    'a' => [
                        'continue-on-error' => false,
                        'defaults' => ['run' => ['shell' => 'sh']],
                        'strategy' => ['matrix' => ['cmd' => ['vendor/bin/phpunit', 'vendor/bin/pest'], 'include' => [['cmd' => 'x']]]],
                        'steps' => [
                            ['run' => 'vendor/bin/phpunit', 'if' => 'false', 'shell' => 'bash'],
                            ['run' => '${{ matrix.cmd }}'],
                            ['uses' => 'zaproxy/action-baseline@v1', 'with' => ['fail_action' => true]],
                            ['uses' => 'symfonycorp/security-checker-action@v5', 'with' => ['disable-exit-code' => 1], 'continue-on-error' => true],
                        ],
                    ],
                    'b' => ['uses' => './.github/workflows/x.yml'],
                ],
            ],
            'github-manual' => [
                'on' => ['workflow_dispatch' => ['inputs' => ['x' => ['required' => false]]]],
                'jobs' => ['a' => ['steps' => [['run' => 'vendor/bin/phpunit'], ['uses' => './.github/actions/setup'], ['uses' => 'org/repo/.github/workflows/x.yml@main']]]],
            ],
            'github-disabled' => ['on' => [], 'jobs' => ['a' => ['uses' => './.github/workflows/lint.yml', 'steps' => [['run' => 'x']]]]],
            'gitlab-trigger' => [
                'after_script' => ['echo done'],
                'child' => ['trigger' => ['include' => 'ci/php.yml', 'strategy' => 'depend']],
                'down' => ['trigger' => ['project' => 'group/other']],
                'short' => ['trigger' => 'group/short'],
                'rules-job' => ['rules' => [['if' => '$X', 'when' => 'manual'], ['when' => 'never']], 'script' => ['x'], 'when' => 'on_failure'],
            ],
            'gitlab' => [
                'include' => [['local' => 'x.yml']],
                'default' => ['before_script' => ['echo a'], 'after_script' => ['echo b']],
                'before_script' => ['echo c'],
                '.base' => ['script' => ['vendor/bin/phpunit'], 'rules' => [['when' => 'manual']]],
                'job' => ['extends' => ['.base'], 'allow_failure' => true, 'when' => 'manual', 'script' => ['vendor/bin/pest', new TaggedValue('reference', ['.base', 'script'])], 'after_script' => ['x'], 'run' => [['script' => 'y']]],
            ],
            'circleci' => [
                'orbs' => ['x' => 'y@1'],
                'setup' => true,
                'commands' => ['lint' => ['steps' => [['run' => 'vendor/bin/phpcs']]]],
                'jobs' => ['build' => ['steps' => ['lint', ['run' => ['command' => 'vendor/bin/phpunit', 'when' => 'on_fail', 'background' => true]], ['when' => ['condition' => false, 'steps' => [['run' => 'x']]]], ['unless' => ['condition' => true, 'steps' => [['run' => 'y']]]]]]],
                'workflows' => ['w' => ['when' => false, 'jobs' => ['build', ['other' => ['requires' => ['build']]]]]],
            ],
            'circleci-onfail' => [
                'jobs' => ['build' => ['steps' => [['run' => ['command' => 'a', 'when' => 'on_fail']], ['run' => ['command' => 'b', 'background' => true]], ['run' => 'c'], 'lint']]],
                'commands' => ['lint' => ['steps' => [['run' => 'd']]]],
            ],
            'travis-allow' => [
                'jobs' => ['include' => [['name' => 'phpstan', 'script' => 'x'], ['stage' => 'Static', 'script' => ['y']], ['php' => '8.4', 'env' => 'A=b', 'script' => 'z']], 'allow_failures' => [['name' => 'phpstan'], ['stage' => 'Static'], ['php' => '8.4']]],
                'matrix' => ['allow_failures' => [['name' => 'x']], 'include' => [['name' => 'x', 'script' => 'q']]],
                'after_success' => ['a'], 'before_deploy' => 'b', 'before_cache' => ['c'],
            ],
            'travis' => [
                'import' => ['x'],
                'script' => ['vendor/bin/phpunit', 'skip'],
                'after_success' => 'echo ok',
                'jobs' => ['include' => [['script' => 'vendor/bin/phpcs'], ['install' => ['a', 'b']]], 'allow_failures' => [['name' => 'x']]],
                'matrix' => ['include' => [['script' => 'z']]],
            ],
            'semaphore' => [
                'global_job_config' => ['prologue' => ['commands' => ['checkout']], 'epilogue' => ['always' => ['commands' => ['echo']]]],
                'blocks' => [['skip' => ['when' => 'true'], 'run' => ['when' => 'false'], 'task' => ['prologue' => ['commands' => ['a']], 'epilogue' => ['on_fail' => ['commands' => ['b']]], 'jobs' => [['commands' => ['vendor/bin/phpunit'], 'commands_file' => 'x.sh', 'skip' => ['when' => 'true']]]]]],
                'promotions' => [['pipeline_file' => 'deploy.yml', 'auto_promote' => ['when' => true]], ['pipeline_file' => 'm.yml']],
            ],
        ];
    }

    /**
     * A document of each CI with every key its walker and the check of its refusal read.
     *
     * @return array<string, array<array-key, mixed>>
     */
    public static function complete(): array
    {
        return [
            'github' => [
                'name' => 'ci', 'run-name' => 'x',
                'on' => ['push' => ['branches' => ['main'], 'paths-ignore' => ['docs/**']], 'pull_request' => ['types' => ['opened']], 'schedule' => [['cron' => '0 0 * * *']], 'workflow_dispatch' => ['inputs' => ['x' => ['type' => 'string']]]],
                'env' => ['A' => '1', 'B' => 2, 'RUN' => '${{ format(\'{0}\', 1) }}'],
                'defaults' => ['run' => ['shell' => 'bash', 'working-directory' => 'src']],
                'permissions' => ['contents' => 'read'],
                'concurrency' => ['group' => 'ci', 'cancel-in-progress' => true],
                'jobs' => [
                    'a' => [
                        'name' => 'A', 'runs-on' => 'ubuntu-latest', 'needs' => ['b'], 'if' => "github.event_name == 'push'", 'continue-on-error' => false, 'timeout-minutes' => 10,
                        'environment' => ['name' => 'ci'], 'outputs' => ['o' => 'x'], 'env' => ['C' => '3'], 'defaults' => ['run' => ['shell' => 'sh']],
                        'strategy' => ['fail-fast' => true, 'max-parallel' => 2, 'matrix' => ['php' => ['8.2', '8.3'], 'include' => [['php' => '8.4', 'x' => 1]], 'exclude' => [['php' => '8.2']]]],
                        'container' => ['image' => 'php:8.3', 'env' => ['D' => '1']], 'services' => ['db' => ['image' => 'mysql']],
                        'steps' => [
                            ['id' => 's1', 'name' => 'n', 'if' => 'success()', 'run' => 'vendor/bin/phpunit', 'shell' => 'bash', 'working-directory' => '.', 'env' => ['E' => '1'], 'continue-on-error' => false, 'timeout-minutes' => 5],
                            ['uses' => 'actions/checkout@v4', 'with' => ['fetch-depth' => 0]],
                            ['run' => '${{ matrix.php }}'],
                        ],
                    ],
                    'b' => ['runs-on' => ['self-hosted', 'linux'], 'steps' => [['run' => 'vendor/bin/phpstan analyse']]],
                    'c' => ['uses' => './.github/workflows/x.yml', 'with' => ['a' => 1], 'secrets' => 'inherit'],
                ],
            ],
            'gitlab' => [
                'stages' => ['build', 'test', ['deploy']],
                'variables' => ['A' => '1', 'B' => ['value' => '2', 'description' => 'd'], 'C' => 3],
                'workflow' => ['name' => 'w', 'rules' => [['if' => '$CI_COMMIT_BRANCH == "main"', 'variables' => ['W' => '1']], ['when' => 'always']]],
                'default' => ['image' => 'php:8.3', 'before_script' => ['echo a'], 'after_script' => ['echo b'], 'cache' => ['paths' => ['vendor']], 'retry' => 1, 'tags' => ['docker'], 'interruptible' => true],
                'include' => [['template' => 'Security/SAST.gitlab-ci.yml']],
                '.base' => ['script' => ['vendor/bin/phpunit'], 'rules' => [['if' => '$X =~ /^a/', 'when' => 'manual']], 'variables' => ['V' => '1']],
                'job' => [
                    'stage' => 'test', 'extends' => ['.base'], 'image' => ['name' => 'php:8.3', 'entrypoint' => ['']], 'services' => ['mysql', ['name' => 'redis', 'alias' => 'r']],
                    'needs' => ['other', ['job' => 'other2', 'optional' => true]], 'dependencies' => ['other'], 'inherit' => ['default' => ['image'], 'variables' => ['A']],
                    'parallel' => ['matrix' => [['PHP' => ['8.2', '8.3']]]], 'when' => 'on_success', 'allow_failure' => ['exit_codes' => [3]],
                    'rules' => [['if' => '$PHP == "8.3"', 'changes' => ['src/**'], 'exists' => ['composer.json'], 'when' => 'on_success', 'allow_failure' => false, 'variables' => ['R' => '1'], 'start_in' => '1 hour'], new TaggedValue('reference', ['.base', 'rules'])],
                    'script' => ['vendor/bin/pest', new TaggedValue('reference', ['.base', 'script']), ['nested']], 'before_script' => ['a'], 'after_script' => ['b'],
                    'variables' => ['J' => '1', 'K' => ['value' => '2', 'expand' => false]], 'cache' => [['key' => 'k', 'paths' => ['x']]], 'artifacts' => ['paths' => ['a'], 'when' => 'always'],
                    'retry' => ['max' => 2, 'when' => ['script_failure']], 'timeout' => '1h', 'tags' => ['t'], 'coverage' => '/\d+%/', 'environment' => ['name' => 'e', 'url' => 'u'],
                    'resource_group' => 'g', 'interruptible' => false, 'trigger' => null,
                ],
                'other' => ['stage' => 'build', 'script' => 'echo x', 'only' => ['refs' => ['main'], 'variables' => ['$X == "1"']], 'except' => ['tags']],
                'other2' => ['stage' => 'build', 'script' => ['echo y'], 'only' => ['main', '/^release/'], 'when' => 'delayed', 'start_in' => '1 hour'],
                'child' => ['trigger' => ['include' => 'ci/x.yml', 'strategy' => 'depend'], 'stage' => 'deploy'],
                'runjob' => ['run' => [['name' => 's', 'script' => 'vendor/bin/phpcs']]],
            ],
            'circleci' => [
                'version' => 2.1, 'setup' => false,
                'parameters' => ['run-it' => ['type' => 'boolean', 'default' => true], 'branch' => ['type' => 'string', 'default' => 'main']],
                'orbs' => ['php' => 'circleci/php@1'],
                'executors' => ['e' => ['docker' => [['image' => 'php:8.3']], 'shell' => '/bin/bash']],
                'commands' => ['lint' => ['parameters' => ['dir' => ['type' => 'string', 'default' => 'src']], 'steps' => [['run' => 'vendor/bin/phpcs << parameters.dir >>']]]],
                'jobs' => [
                    'build' => [
                        'docker' => [['image' => 'php:8.3', 'environment' => ['A' => '1']]], 'working_directory' => '~/p', 'shell' => '/bin/bash -eo pipefail', 'environment' => ['B' => '2'], 'parallelism' => 2,
                        'parameters' => ['p' => ['type' => 'boolean', 'default' => false]],
                        'steps' => ['checkout', ['run' => ['name' => 'n', 'command' => 'vendor/bin/phpunit', 'when' => 'on_success', 'background' => false, 'working_directory' => 'x', 'shell' => '/bin/sh']],
                            ['when' => ['condition' => ['equal' => ['<< parameters.p >>', true]], 'steps' => [['run' => 'x']]]], ['unless' => ['condition' => '<< pipeline.parameters.run-it >>', 'steps' => ['lint']]],
                            ['lint' => ['dir' => 'a']]],
                    ],
                    'other' => ['executor' => 'e', 'steps' => [['run' => 'vendor/bin/phpstan analyse']]],
                ],
                'workflows' => [
                    'w' => ['when' => ['equal' => ['main', '<< pipeline.git.branch >>']], 'jobs' => ['build', ['other' => ['requires' => ['build'], 'filters' => ['branches' => ['only' => ['main', '/rel-.*/']], 'tags' => ['ignore' => '/.*/']], 'context' => 'c', 'name' => 'o']],
                        ['build' => ['name' => 'b2', 'p' => true, 'matrix' => ['parameters' => ['p' => [true, false]]]]]]],
                    'u' => ['unless' => false, 'triggers' => [['schedule' => ['cron' => '0 0 * * *', 'filters' => ['branches' => ['only' => 'main']]]]], 'jobs' => [['build' => ['type' => 'approval']]]],
                ],
            ],
            'travis' => [
                'language' => 'php', 'os' => ['linux'], 'dist' => 'focal', 'php' => ['8.2', '8.3'], 'if' => 'branch = main', 'conditions' => 'v1',
                'env' => ['global' => ['A=1'], 'jobs' => ['B=2', 'B=3']],
                'branches' => ['only' => ['main', '/^rel/'], 'except' => 'gh-pages'],
                'stages' => ['test', ['name' => 'deploy', 'if' => 'tag IS present']],
                'before_install' => 'echo a', 'install' => ['composer install'], 'before_script' => ['x'], 'script' => ['vendor/bin/phpunit'], 'after_success' => 'y',
                'jobs' => ['include' => [['php' => '8.3', 'name' => 'stan', 'stage' => 'test', 'env' => 'C=1', 'if' => 'type = push', 'script' => 'vendor/bin/phpstan analyse', 'allow_failure' => false], ['stage' => 'deploy', 'script' => ['d']]],
                    'exclude' => [['php' => '8.2', 'env' => 'B=2']], 'allow_failures' => [['php' => 'nightly'], ['name' => 'x']], 'fast_finish' => true],
                'import' => null,
            ],
            'semaphore' => [
                'version' => 'v1.0', 'name' => 'p', 'agent' => ['machine' => ['type' => 'e1-standard-2', 'os_image' => 'ubuntu2004']],
                'global_job_config' => ['prologue' => ['commands' => ['checkout']], 'env_vars' => [['name' => 'G', 'value' => '1']], 'epilogue' => ['always' => ['commands' => ['echo']]]],
                'blocks' => [
                    ['name' => 'b1', 'dependencies' => [], 'skip' => ['when' => "branch = 'x'"], 'task' => ['prologue' => ['commands' => ['a']], 'env_vars' => [['name' => 'T', 'value' => '2']],
                        'epilogue' => ['on_fail' => ['commands' => ['b']]], 'secrets' => [['name' => 's']],
                        'jobs' => [['name' => 'j', 'commands' => ['vendor/bin/phpunit'], 'env_vars' => [['name' => 'J', 'value' => '3']], 'matrix' => [['env_var' => 'PHP', 'values' => ['8.2', '8.3']]]],
                            ['name' => 'k', 'commands_file' => 'x.sh', 'parallelism' => 2]]]],
                    ['name' => 'b2', 'dependencies' => ['b1'], 'run' => ['when' => "tag =~ '^v'"], 'task' => ['jobs' => [['name' => 'l', 'commands' => ['vendor/bin/phpstan analyse']]]]],
                ],
                'promotions' => [['name' => 'd', 'pipeline_file' => 'deploy.yml', 'auto_promote' => ['when' => "result = 'passed'"]], ['name' => 'm', 'pipeline_file' => 'm.yml', 'auto_promote_on' => [['result' => 'passed', 'branch' => ['main']]]]],
                'fail_fast' => ['stop' => ['when' => 'true']], 'auto_cancel' => ['running' => ['when' => 'true']], 'queue' => ['name' => 'q'],
            ],
        ];
    }

    /**
     * Every path to a node of `$value` (lists and maps), depth first.
     *
     * @param list<int|string> $path the path of `$value` itself
     * @return list<list<int|string>>
     */
    public static function paths(mixed $value, array $path = []): array
    {
        $paths = [$path];
        foreach (is_array($value) ? $value : [] as $key => $child) {
            array_push($paths, ...self::paths($child, [...$path, $key]));
        }

        return $paths;
    }

    /**
     * The document with the node at a path replaced.
     *
     * @param array<array-key, mixed> $document
     * @param list<int|string> $path
     * @return array<array-key, mixed>
     */
    public static function replace(array $document, array $path, mixed $replacement): array
    {
        if ($path === []) {
            return is_array($replacement) ? $replacement : [];
        }
        $key = array_shift($path);
        $document[$key] = $path === [] ? $replacement : self::replace((array) $document[$key], $path, $replacement);

        return $document;
    }
}
