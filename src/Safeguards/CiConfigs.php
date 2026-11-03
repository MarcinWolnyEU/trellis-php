<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

use Closure;
use Throwable;

/**
 * The CI configurations safeguard inspection reads (no upstream file; SPEC
 * §5.5 CI providers).
 *
 * GitHub Actions workflows were the only CI surface upstream reads. Every
 * provider is parsed into the **same model**
 * (`{path, commands: list<{text, line}>, uses: list<string>}` plus the optional
 * `nonGating` / `nonGatingUses` that run but cannot fail the build), so `Wiring`,
 * `Hooks`, `Budgets` and `Scripts` work through all of them unchanged:
 *
 * | provider | files | walker |
 * |---|---|---|
 * | GitHub Actions | `.github/workflows/*.yml\|yaml` | {@see GithubWalker} |
 * | GitLab CI | `.gitlab-ci.yml` | {@see GitlabWalker} |
 * | CircleCI | `.circleci/config.yml` | {@see CircleciWalker} |
 * | Travis CI | `.travis.yml` | {@see TravisWalker} |
 * | Semaphore | `.semaphore/semaphore.yml` and the files reached through literal `promotions[].pipeline_file` values | {@see SemaphoreWalker} |
 * | Jenkins | `Jenkinsfile` (Declarative Pipeline only) | {@see JenkinsSteps} |
 *
 * YAML is parsed with `Yaml::parse($text, PARSE_CUSTOM_TAGS)` and the
 * provider's walker reads the command strings from the parsed data
 * (structurally, so a block of text that merely looks like a step is never
 * read); {@see CiCommands} splits them into logical commands and finds each
 * one's line. Nothing is evaluated: no expression, anchor condition or
 * `rules:` is interpreted. A file that is unparseable, is not a mapping, is
 * over 1 MiB or exceeds a walker's work budget gets an `issue` and no
 * commands. A Scripted Jenkinsfile is arbitrary Groovy and gets an `issue`
 * too. Constructs that pull commands from elsewhere (`include:`, `import:`,
 * `orbs:`, `setup: true`, `commands_file:`, `@Library`, `library(`,
 * `load `) are recorded as `externals` and never followed.
 *
 * Entry: `{path, provider, issue?, commands, uses, externals}`.
 *
 * @phpstan-import-type Walked from CiCollector
 */
final class CiConfigs
{
    public const GITHUB = 'GitHub Actions';
    private const GITLAB = 'GitLab CI';
    private const JENKINSFILE = 'Jenkinsfile';
    private const SEMAPHORE_DIR = '.semaphore';

    /** The keys whose value is a command, per provider: the locator strips them from a line before comparing. */
    private const COMMAND_KEYS = [
        self::GITHUB => ['run'],
        'GitLab CI' => ['script', 'before_script', 'after_script', 'run'],
        'CircleCI' => ['run', 'command'],
        'Travis CI' => ['before_install', 'install', 'before_script', 'script'],
        'Semaphore' => ['commands'],
    ];

    /** The non-GitHub YAML providers, in report order. */
    private const YAML_PROVIDERS = [
        ['provider' => 'GitLab CI', 'file' => '.gitlab-ci.yml'],
        ['provider' => 'CircleCI', 'file' => '.circleci/config.yml'],
        ['provider' => 'Travis CI', 'file' => '.travis.yml'],
        ['provider' => 'Semaphore', 'file' => self::SEMAPHORE_DIR . '/semaphore.yml'],
    ];

    /**
     * Every CI configuration below `$root`: the GitHub workflows already loaded
     * by {@see Context::loadWorkflows()}, then each other provider in report order.
     *
     * @param list<array{path: string, issue?: string, commands: list<array{text: string, line: int}>, uses: list<string>, externals?: list<string>, nonGating?: list<array{text: string, line: int, why?: string}>, nonGatingUses?: list<string>}> $github
     * @return list<array{path: string, provider: string, issue?: string, commands: list<array{text: string, line: int}>, uses: list<string>, externals: list<string>, nonGating?: list<array{text: string, line: int, why?: string}>, nonGatingUses?: list<string>}>
     */
    public static function load(string $root, array $github, ?CiFiles $files = null): array
    {
        $files ??= new CiFiles();
        $entries = array_map(
            static function (array $workflow): array {
                $entry = ['path' => $workflow['path'], 'provider' => self::GITHUB];
                if (isset($workflow['issue'])) {
                    $entry['issue'] = $workflow['issue'];
                }

                $entry += ['commands' => $workflow['commands'], 'uses' => $workflow['uses'], 'externals' => $workflow['externals'] ?? []];

                return $entry + self::nonGatingOf($workflow);
            },
            $github,
        );
        foreach (self::YAML_PROVIDERS as $spec) {
            array_push($entries, ...self::providerEntries($root, $spec['provider'], $spec['file'], $files));
        }
        $jenkins = self::jenkinsEntry($root, $files);
        if ($jenkins !== null) {
            $entries[] = $jenkins;
        }

        return $entries;
    }

    /**
     * The workflow model every wiring inspector consumes.
     *
     * @param list<array{path: string, provider: string, issue?: string, commands: list<array{text: string, line: int}>, uses: list<string>, externals: list<string>, nonGating?: list<array{text: string, line: int, why?: string}>, nonGatingUses?: list<string>}> $entries
     * @return list<array{path: string, commands: list<array{text: string, line: int}>, uses: list<string>, nonGating?: list<array{text: string, line: int, why?: string}>, nonGatingUses?: list<string>}>
     */
    public static function workflows(array $entries): array
    {
        return array_map(
            static function (array $entry): array {
                $workflow = ['path' => $entry['path'], 'commands' => $entry['commands'], 'uses' => $entry['uses']];

                return $workflow + self::nonGatingOf($entry);
            },
            $entries,
        );
    }

    /**
     * The per-file summaries {@see SafeguardContext::$ciConfigs} carries.
     *
     * @param list<array{path: string, provider: string, issue?: string, commands: list<array{text: string, line: int}>, uses: list<string>, externals: list<string>}> $entries
     * @return list<array{path: string, provider: string, issue?: string, externals: list<string>}>
     */
    public static function summaries(array $entries): array
    {
        return array_map(static function (array $entry): array {
            $summary = ['path' => $entry['path'], 'provider' => $entry['provider']];
            if (isset($entry['issue'])) {
                $summary['issue'] = $entry['issue'];
            }
            $summary['externals'] = $entry['externals'];

            return $summary;
        }, $entries);
    }

    /**
     * Read one YAML CI file into an entry and the files it asks to follow.
     * Total: every failure becomes an `issue`. `$read` gives the text of another file of the repository by its path (`null` when it is absent or
     * not read): the local `include:` files of a GitLab configuration ({@see GitlabIncludes}). `$refuse` (round 25) applies the one rule of a file the CI
     * refuses ({@see CiRefusal}); without it, the file is read as it stands (the unit reading of a workflow, {@see Context::extractWorkflowCommands()}).
     *
     * @return array{entry: array{path: string, provider: string, issue?: string, commands: list<array{text: string, line: int}>, uses: list<string>, externals: list<string>, nonGating?: list<array{text: string, line: int, why?: string}>, nonGatingUses?: list<string>}, follow: list<array{file: string, manual: bool}>}
     */
    public static function parseYamlFile(string $path, string $provider, string $text, ?CiFiles $files = null, ?Closure $read = null, bool $refuse = true): array
    {
        // (round 25: the patterns of the file are run once each, within the inspection's budget)
        return CiRegex::within($files?->regex, static fn(): array => self::guarded($path, $provider, static fn(): array => self::parseYaml($path, $provider, $text, $files, $read, $refuse)));
    }

    /**
     * Run one file's reader; whatever it throws becomes an `issue` of that file, never an exit. (The seam the
     * failure path is tested through.)
     *
     * @param Closure(): array{entry: array{path: string, provider: string, issue?: string, commands: list<array{text: string, line: int}>, uses: list<string>, externals: list<string>, nonGating?: list<array{text: string, line: int, why?: string}>, nonGatingUses?: list<string>}, follow: list<array{file: string, manual: bool}>} $parse
     * @return array{entry: array{path: string, provider: string, issue?: string, commands: list<array{text: string, line: int}>, uses: list<string>, externals: list<string>, nonGating?: list<array{text: string, line: int, why?: string}>, nonGatingUses?: list<string>}, follow: list<array{file: string, manual: bool}>}
     */
    public static function guarded(string $path, string $provider, Closure $parse): array
    {
        try {
            return $parse();
        } catch (Throwable $e) {
            return self::issue($path, $provider, 'could not be read: ' . $e::class);
        }
    }

    /**
     * @return array{entry: array{path: string, provider: string, issue?: string, commands: list<array{text: string, line: int}>, uses: list<string>, externals: list<string>, nonGating?: list<array{text: string, line: int, why?: string}>, nonGatingUses?: list<string>}, follow: list<array{file: string, manual: bool}>}
     */
    private static function parseYaml(string $path, string $provider, string $text, ?CiFiles $files, ?Closure $read = null, bool $refuse = true): array
    {
        $text = self::withoutBom($text);
        $data = self::mapping($text, $provider);
        if (is_string($data)) {
            return self::issue($path, $provider, $data);
        }
        if ($provider === self::GITLAB && $read !== null) {
            // (round 24: a local `include:` is a file of the repository, read and merged as GitLab merges it; a file that is not a mapping is not read)
            $data = GitlabIncludes::merged($data, static function (string $file) use ($read, $provider): ?array {
                $included = $read($file);
                // (round 25: a file with a `spec:` header, or one that interpolates `$[[ … ]]`, takes inputs, which are not read: the file is not read either)
                $included = $included === null || str_contains($included, '$[[') || self::document(self::withoutBom($included), 'header') === null ? null : $included;
                $mapping = $included === null ? null : self::mapping(self::withoutBom($included), $provider);

                return is_array($mapping) ? $mapping : null;
            });
        }
        try {
            $budget = new CiBudget($files);
            // (round 25: any refusal anywhere in the file refuses the whole file)
            $refused = $refuse ? CiRefusal::of($provider, $data, $text, new CiBudget($files)) : null;
            $walked = self::walk($provider, $data, $budget);
            $walked = $refused === null ? $walked : CiRefusal::refused($walked, $refused);
            $early = $files?->refusedFor(self::commandsAtLeast($walked['commands']) + self::commandsAtLeast($walked['nonGating']));
            if ($early !== null) {
                return self::issue($path, $provider, $early);
            }
            $logical = new CiBudget($files);
            $commands = self::logicalCommands($walked['commands'], $logical);
            $nonGating = self::logicalCommands($walked['nonGating'], $logical);
        } catch (CiLimitError $e) {
            return self::issue($path, $provider, self::limited($e, $files));
        }
        $refusal = self::refusal([...$commands, ...$nonGating], $files);
        if ($refusal !== null) {
            return self::issue($path, $provider, $refusal);
        }

        return ['entry' => self::entry($path, $provider, $text, [$commands, $nonGating], $walked), 'follow' => $walked['follow']];
    }

    /**
     * The parsed top-level mapping of a YAML CI file, or why it cannot be read.
     *
     * @return array<array-key, mixed>|string
     */
    private static function mapping(string $text, string $provider): array|string
    {
        if (strlen($text) > CiFiles::MAX_BYTES) {
            return CiIssue::overSize(CiFiles::MAX_BYTES);
        }
        $document = self::document($text, $provider);
        if ($document === null) {
            return 'not parseable YAML: several YAML documents';
        }
        $parsed = ConfigText::parseYaml($document);
        if (!$parsed['ok']) {
            return "not parseable YAML: {$parsed['error']}";
        }
        $data = $parsed['value'];

        return is_array($data) && ($data === [] || !array_is_list($data)) ? $data : 'not parseable YAML: document is not a mapping';
    }

    /**
     * Why the commands of a file must not be read: the inspection's command budget is spent, or a command is over the
     * caps or too complex (it would have no candidates, so a check could vanish silently).
     *
     * @param list<array{text: string}> $commands
     */
    private static function refusal(array $commands, ?CiFiles $files): ?string
    {
        $spent = $files?->chargeCommands($commands);
        if ($spent !== null) {
            return $spent;
        }
        foreach ($commands as $command) {
            $reason = Shell::unreadable($command['text']);
            if ($reason !== null) {
                return CiIssue::COMMAND_PREFIX . "{$reason}; not read";
            }
        }

        return null;
    }

    /**
     * The file entry: its commands located in the text, its action uses, and (when any) the non-gating ones.
     *
     * @param array{0: list<array{text: string, first: int, hint: string, why?: string}>, 1: list<array{text: string, first: int, hint: string, why?: string}>} $logical the gating and the non-gating commands
     * @param array{uses: list<string>, nonGatingUses: list<string>, externals: list<string>} $walked
     * @return array{path: string, provider: string, issue?: string, commands: list<array{text: string, line: int}>, uses: list<string>, externals: list<string>, nonGating?: list<array{text: string, line: int, why?: string}>, nonGatingUses?: list<string>}
     */
    private static function entry(string $path, string $provider, string $text, array $logical, array $walked): array
    {
        $keys = self::COMMAND_KEYS[$provider] ?? [];
        $entry = [
            'path' => $path,
            'provider' => $provider,
            'commands' => CiCommands::locate($text, $logical[0], $keys),
            'uses' => $walked['uses'],
            'externals' => $walked['externals'],
        ];

        return $entry + self::nonGatingOf(['nonGating' => CiCommands::locate($text, $logical[1], $keys), 'nonGatingUses' => $walked['nonGatingUses']]);
    }

    /**
     * The `nonGating` and `nonGatingUses` of `$source` that are not empty, to add to a model with `+`.
     *
     * @param array{nonGating?: list<array{text: string, line: int, why?: string}>, nonGatingUses?: list<string>} $source
     * @return array{nonGating?: list<array{text: string, line: int, why?: string}>, nonGatingUses?: list<string>}
     */
    public static function nonGatingOf(array $source): array
    {
        $found = [];
        if (($source['nonGating'] ?? []) !== []) {
            $found['nonGating'] = $source['nonGating'];
        }
        if (($source['nonGatingUses'] ?? []) !== []) {
            $found['nonGatingUses'] = $source['nonGatingUses'];
        }

        return $found;
    }

    /**
     * The one YAML document to parse. A file with a `---` header before a single document is that document;
     * a GitLab file with a `spec:` header document before its configuration reads the last one; other
     * files with several documents are not read (`null`).
     */
    private static function document(string $text, string $provider): ?string
    {
        $documents = array_values(array_filter(
            preg_split('~^---[ \t]*(?:#.*)?\r?$~m', $text) ?: [$text],
            static fn(string $part): bool => preg_match('~^\s*(?!#)\S~m', $part) === 1,
        ));
        if (count($documents) <= 1) {
            return $documents[0] ?? $text;
        }

        return $provider === 'GitLab CI' ? $documents[count($documents) - 1] : null;
    }

    /**
     * A number of logical commands the walked values hold at the least: one for each value with a line that starts a command (a value of blank lines and comments
     * holds none; a value with a PowerShell block comment is not counted).
     *
     * @param list<string|array{text: string, hint?: string, why?: string, modes?: int, names?: list<string>}> $values
     */
    private static function commandsAtLeast(array $values): int
    {
        $count = 0;
        foreach ($values as $value) {
            $text = is_array($value) ? $value['text'] : $value;
            $count += (int) (!str_contains($text, '<#') && preg_match('~^[ \t]*[^\s#]~m', $text) === 1);
        }

        return $count;
    }

    /**
     * The logical commands of walked values; a value that carries a locate hint keeps it, and a reason too, for all its commands.
     * Every command is charged to `$budget` as it is produced (round 29: a value read with the budget before is read once, {@see CiBudget::once()}).
     *
     * @param list<string|array{text: string, hint?: string, why?: string, modes?: int, names?: list<string>}> $values
     * @return list<array{text: string, first: int, hint: string, why?: string}>
     */
    private static function logicalCommands(array $values, CiBudget $budget): array
    {
        $commands = [];
        foreach ($values as $value) {
            $item = is_array($value) ? $value : ['text' => $value];
            foreach (CiCommands::logical($item['text'], $budget, $item['modes'] ?? 0, $item['names'] ?? []) as $command) {
                $commands[] = (isset($item['hint']) ? ['hint' => $item['hint']] : []) + $command + (isset($item['why']) ? ['why' => $item['why']] : []);
            }
        }

        return $commands;
    }

    /**
     * An entry for a CI file that was refused (over a limit, unreadable by design): an `issue` and nothing read.
     *
     * @return array{path: string, provider: string, issue: string, commands: list<never>, uses: list<never>, externals: list<never>}
     */
    public static function issueEntry(string $path, string $provider, string $issue): array
    {
        return self::issue($path, $provider, $issue)['entry'];
    }

    /**
     * @param array<array-key, mixed> $data
     * @return Walked
     */
    private static function walk(string $provider, array $data, CiBudget $budget): array
    {
        return match ($provider) {
            self::GITHUB => GithubWalker::walk($data, $budget),
            'GitLab CI' => GitlabWalker::walk($data, $budget),
            'CircleCI' => CircleciWalker::walk($data, $budget),
            'Travis CI' => TravisWalker::walk($data, $budget),
            default => SemaphoreWalker::walk($data, $budget),
        };
    }

    /**
     * @return array{entry: array{path: string, provider: string, issue: string, commands: list<never>, uses: list<never>, externals: list<never>}, follow: list<never>}
     */
    private static function issue(string $path, string $provider, string $issue): array
    {
        return [
            'entry' => [
                'path' => $path,
                'provider' => $provider,
                'issue' => $issue,
                'commands' => [],
                'uses' => [],
                'externals' => [],
            ],
            'follow' => [],
        ];
    }

    /** The issue of a CI file that is a limit; it ends CI reading for the inspection (round 30: a limit of any kind, {@see CiRegex::stop()}). */
    private static function limited(CiLimitError $e, ?CiFiles $files): string
    {
        $files?->regex->stop($e->getMessage());

        return CiIssue::TOO_LARGE . $e->getMessage();
    }

    /** `$text` without a UTF-8 byte order mark. */
    private static function withoutBom(string $text): string
    {
        return str_starts_with($text, "\xEF\xBB\xBF") ? substr($text, 3) : $text;
    }

    /**
     * One provider's files: its entry file and, for Semaphore, every file reached through literal
     * `promotions[].pipeline_file` values (each visited once; a file reached only through a manual promotion has
     * all its commands non-gating, and a later automatic reach upgrades it, whatever the order).
     *
     * @return list<array{path: string, provider: string, issue?: string, commands: list<array{text: string, line: int}>, uses: list<string>, externals: list<string>, nonGating?: list<array{text: string, line: int, why?: string}>, nonGatingUses?: list<string>}>
     */
    private static function providerEntries(string $root, string $provider, string $file, CiFiles $files): array
    {
        $queue = [['file' => $file, 'manual' => false]];
        $parsed = [];
        $manual = [];
        for ($head = 0; $head < count($queue); $head++) {
            $item = $queue[$head];
            if (isset($parsed[$item['file']])) {
                // A file first reached by hand and later by an automatic promotion gates: upgrade it, and what it follows.
                if ($manual[$item['file']] && !$item['manual']) {
                    $manual[$item['file']] = false;
                    array_push($queue, ...self::followed($parsed[$item['file']]['follow'], false));
                }
                continue;
            }
            // (round 25: a promoted pipeline is a path the file names: read by its exact name, through no symlink)
            $read = $files->read($root, $item['file'], false, $head > 0);
            if ($read === null) {
                continue;
            }
            $parsed[$item['file']] = isset($read['issue'])
                ? ['entry' => self::issueEntry($item['file'], $provider, $read['issue']), 'follow' => []]
                : self::parseYamlFile($item['file'], $provider, $read['text'], $files, static fn(string $file): ?string => $files->read($root, $file, false, true)['text'] ?? null);
            $manual[$item['file']] = $item['manual'];
            array_push($queue, ...self::followed($parsed[$item['file']]['follow'], $item['manual']));
        }
        $entries = [];
        foreach ($parsed as $path => $result) {
            $entries[] = $manual[$path] ? self::asManual($result['entry']) : $result['entry'];
        }

        return $entries;
    }

    /**
     * The queue items for the files a Semaphore file promotes: manual when it is, or when the promotion is.
     *
     * @param list<array{file: string, manual: bool}> $follow
     * @return list<array{file: string, manual: bool}>
     */
    private static function followed(array $follow, bool $manual): array
    {
        $items = [];
        foreach ($follow as $target) {
            $resolved = self::resolveSemaphore($target['file']);
            if ($resolved !== null) {
                $items[] = ['file' => $resolved, 'manual' => $manual || $target['manual']];
            }
        }

        return $items;
    }

    /**
     * An entry whose file is promoted by hand: nothing it runs gates.
     *
     * @param array{path: string, provider: string, issue?: string, commands: list<array{text: string, line: int}>, uses: list<string>, externals: list<string>, nonGating?: list<array{text: string, line: int, why?: string}>, nonGatingUses?: list<string>} $entry
     * @return array{path: string, provider: string, issue?: string, commands: list<array{text: string, line: int}>, uses: list<string>, externals: list<string>, nonGating?: list<array{text: string, line: int, why?: string}>, nonGatingUses?: list<string>}
     */
    private static function asManual(array $entry): array
    {
        $why = 'the pipeline is a manual promotion';
        $moved = array_map(static fn(array $command): array => $command + ['why' => $why], $entry['commands']);
        $base = [
            'path' => $entry['path'],
            'provider' => $entry['provider'],
            'commands' => [],
            'uses' => [],
            'externals' => $entry['externals'],
        ];
        if (isset($entry['issue'])) {
            $base['issue'] = $entry['issue'];
        }

        return $base + self::nonGatingOf([
            'nonGating' => [...($entry['nonGating'] ?? []), ...$moved],
            'nonGatingUses' => [...($entry['nonGatingUses'] ?? []), ...$entry['uses']],
        ]);
    }

    /** `.semaphore/<target>`, or `null` for a non-literal, absolute or `..`-escaping target. */
    private static function resolveSemaphore(string $target): ?string
    {
        if ($target === '' || preg_match('~[\\\\$:{}]|^/~', $target) === 1) {
            return null;
        }
        $segments = [];
        foreach (explode('/', $target) as $segment) {
            if ($segment === '..') {
                return null;
            }
            if ($segment !== '' && $segment !== '.') {
                $segments[] = $segment;
            }
        }

        return $segments === [] ? null : self::SEMAPHORE_DIR . '/' . implode('/', $segments);
    }

    /**
     * The Jenkinsfile entry; a Scripted Pipeline (anything without a `pipeline {` line), an oversized file and a file
     * over the token or command budget carry an issue and no commands.
     *
     * @return array{path: string, provider: string, issue?: string, commands: list<array{text: string, line: int}>, uses: list<string>, externals: list<string>, nonGating?: list<array{text: string, line: int, why?: string}>}|null
     */
    private static function jenkinsEntry(string $root, CiFiles $files): ?array
    {
        $read = $files->read($root, self::JENKINSFILE, lossy: true);
        if ($read === null) {
            return null;
        }
        $entry = ['path' => self::JENKINSFILE, 'provider' => 'Jenkins'];
        $text = self::withoutBom($read['text'] ?? '');
        $steps = $read['issue'] ?? (strlen($text) > CiFiles::MAX_BYTES ? CiIssue::overSize(CiFiles::MAX_BYTES) : self::jenkinsSteps($text, null, $files));
        if (is_string($steps)) {
            return $entry + ['issue' => $steps, 'commands' => [], 'uses' => [], 'externals' => []];
        }
        if (!$steps['declarative']) {
            return $entry + ['issue' => 'scripted pipeline: arbitrary Groovy is not read', 'commands' => [], 'uses' => [], 'externals' => $steps['externals']];
        }

        return $entry + self::declarative($steps, $text, $files);
    }

    /**
     * The commands of a declarative pipeline, or why they are not read ({@see self::refusal()}); all of them non-gating when Jenkins refuses the
     * pipeline (round 25: a declarative pipeline Jenkins refuses runs no stage).
     *
     * @param array{declarative: bool, commands: list<array{text: string, line: int}>, nonGating: list<array{text: string, line: int, why: string}>, externals: list<string>} $steps
     * @return array{issue?: string, commands: list<array{text: string, line: int}>, uses: list<string>, externals: list<string>, nonGating?: list<array{text: string, line: int, why?: string}>}
     */
    private static function declarative(array $steps, string $text, CiFiles $files): array
    {
        $refusal = self::refusal([...$steps['commands'], ...$steps['nonGating']], $files);
        if ($refusal !== null) {
            return ['issue' => $refusal, 'commands' => [], 'uses' => [], 'externals' => []];
        }
        $refused = CiRefusal::jenkins($text, $files);
        if ($refused !== null) {
            $steps['nonGating'] = [...$steps['nonGating'], ...array_map(static fn(array $command): array => $command + ['why' => $refused], $steps['commands'])];
            $steps['commands'] = [];
        }

        return ['commands' => $steps['commands'], 'uses' => [], 'externals' => $steps['externals']] + self::nonGatingOf(['nonGating' => $steps['nonGating']]);
    }

    /**
     * The steps of a Jenkinsfile text, or why they cannot be read (`$read` is the seam the failure paths are tested through).
     *
     * @param (Closure(string): array{declarative: bool, commands: list<array{text: string, line: int}>, nonGating: list<array{text: string, line: int, why: string}>, externals: list<string>})|null $read
     * @return array{declarative: bool, commands: list<array{text: string, line: int}>, nonGating: list<array{text: string, line: int, why: string}>, externals: list<string>}|string
     */
    public static function jenkinsSteps(string $text, ?Closure $read = null, ?CiFiles $files = null): array|string
    {
        // (round 29: within the inspection's ledger, so the bytes of the file's variables given to each command are charged to the work meter)
        $read ??= static fn(string $text): array => CiRegex::within($files?->regex, static fn(): array => JenkinsSteps::read($text, $files));
        try {
            return $read($text);
        } catch (CiLimitError $e) {
            return self::limited($e, $files);
        } catch (Throwable $e) {
            return 'could not be read: ' . $e::class;
        }
    }
}
