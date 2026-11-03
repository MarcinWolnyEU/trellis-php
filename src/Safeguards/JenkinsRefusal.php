<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * Why Jenkins refuses a Declarative Pipeline before any stage runs (no upstream file; round 25). The declarative validator of
 * pipeline-model-definition fails the build on a pipeline that is not of its model (its `Messages.properties`: `Missing required section "{0}"`,
 * `Undefined section "{0}"`, `Duplicate stage name: "{0}"`, `Unknown conditional {0}`, `Invalid condition "{0}"`, `Invalid {0} type "{1}"`), so no
 * step of the file runs. Read here, on the tokens of {@see GroovyTokens}: the sections of `pipeline { }` (`agent` among them) and of a stage; a stage
 * has exactly one of `steps`, `stages`, `parallel` and `matrix`, and its name is the name of no other stage; the conditions of `when { }` and of
 * `post { }`; the types of `options { }` and `tools { }` that Jenkins and its common plugins define. What `steps { }` hold is not looked at (an
 * unknown step fails at run time, where it stands).
 */
final class JenkinsRefusal
{
    private const ROOT = 'agent environment options parameters triggers tools stages post libraries';
    private const STAGE = 'agent environment input options tools when steps stages parallel matrix post failFast';
    private const MATRIX = 'axes excludes stages agent environment input options tools when post';
    private const WHEN = 'branch buildingTag changelog changeset changeRequest environment equals expression tag not allOf anyOf triggeredBy beforeAgent beforeInput beforeOptions';
    private const POST = 'always changed fixed regression aborted failure success unstable unsuccessful cleanup notBuilt';
    private const OPTIONS = 'buildDiscarder checkoutToSubdirectory disableConcurrentBuilds disableResume disableRestartFromStage newContainerPerStage overrideIndexTriggers'
        . ' preserveStashes quietPeriod retry skipDefaultCheckout skipStagesAfterUnstable timeout timestamps parallelsAlwaysFailFast ansiColor copyArtifactPermission'
        . ' durabilityHint githubProjectProperty gitLabConnection rateLimitBuilds lock withCredentials withAWS withEnv sidebarLinks office365ConnectorWebhooks'
        . ' gitlabBuilds logstash warnError catchError throttleJobProperty';
    private const TOOLS = 'maven jdk gradle ant nodejs go git dotnetsdk msbuild allure sonarQubeScanner terraform dockerTool python groovy jfrog';

    /** @var list<array{type: string, text: string, line: int, endLine: int, first: bool, triple: bool}> */
    private array $tokens;
    /** @var array<array-key, int> the closing brace of each opening one (by token index) */
    private array $braces = [];
    /** @var array<array-key, int> the closing parenthesis of each opening one (by token index) */
    private array $parens = [];
    /** @var array<string, true> the names of the stages seen */
    private array $stages = [];
    /** Whether an agent is in effect where the stage being read stands (`agent none` at the top: no). */
    private bool $agent = true;
    /** Not a refusal: a stage that runs steps without an agent fails before them (round 25, from the fuzz; docs: with `agent none` at the top level
     * "each stage section will need to contain its own agent section"). */
    public const NO_AGENT = 'a stage runs steps with no agent (agent none at the top and none of its own), so it fails before its steps';

    /** @param list<array{type: string, text: string, line: int, endLine: int, first: bool, triple: bool}> $tokens */
    private function __construct(array $tokens, private readonly CiBudget $budget)
    {
        $this->tokens = $tokens;
        $braces = [];
        $parens = [];
        foreach ($tokens as $i => $token) {
            $text = $token['type'] === 'punct' ? $token['text'] : '';
            if ($text === '{') {
                $braces[] = $i;
            } elseif ($text === '(') {
                $parens[] = $i;
            } elseif ($text === '}' && $braces !== []) {
                $this->braces[array_pop($braces)] = $i;
            } elseif ($text === ')' && $parens !== []) {
                $this->parens[array_pop($parens)] = $i;
            }
        }
    }

    /** Why Jenkins refuses the pipeline of a Jenkinsfile's text, or `null` (also for a text without a `pipeline { }`). */
    public static function of(string $text, CiBudget $budget): ?string
    {
        $tokens = GroovyTokens::tokenize($text);
        $reader = new self($tokens, $budget);
        foreach ($tokens as $i => $token) {
            if ($token['first'] && $token['type'] === 'ident' && $token['text'] === 'pipeline' && isset($reader->braces[$i + 1])) {
                return $reader->pipeline($i + 1);
            }
        }

        return null;
    }

    private function pipeline(int $open): ?string
    {
        $sections = $this->sections($open);
        $wrong = $this->unknown($sections, self::ROOT, 'pipeline');
        if ($wrong !== null || !isset($sections['agent'])) {
            return $wrong ?? 'the pipeline has no agent';
        }
        $this->agent = !$this->none($sections['agent']);

        return $this->postReason($sections) ?? $this->listed($sections, 'options', self::OPTIONS) ?? $this->listed($sections, 'tools', self::TOOLS)
            ?? (isset($sections['stages']) ? $this->stagesReason($sections['stages'][0]) : null);
    }

    /** Why the stages of a `stages { }` block are refused. */
    private function stagesReason(?int $open): ?string
    {
        foreach ($open === null ? [] : $this->statements($open) as [$name, $at, $brace]) {
            if ($name !== 'stage' || $brace === null) {
                return 'stages { } holds something that is not a stage';
            }
            $wrong = $this->stage($at, $brace);
            if ($wrong !== null) {
                return $wrong;
            }
        }

        return null;
    }

    private function stage(int $at, int $brace): ?string
    {
        $name = $this->stageName($at);
        if (isset($this->stages[$name])) {
            return 'two stages have the name ' . CiSchema::path('', $name);
        }
        $this->stages[$name] = true;
        $sections = $this->sections($brace);
        $outer = $this->agent;
        $this->agent = isset($sections['agent']) ? !$this->none($sections['agent']) : $outer;
        try {
            return $this->stageReason($sections) ?? $this->inner($sections);
        } finally {
            $this->agent = $outer;
        }
    }

    /** The name of a stage (the string of `stage('…')`), or a name of its own for a stage without one. */
    private function stageName(int $at): string
    {
        $label = $this->tokens[$at + 2] ?? null;

        return ($this->tokens[$at + 1]['text'] ?? '') === '(' && $label !== null && $label['type'] === 'string' ? $label['text'] : "\0" . $at;
    }

    /**
     * Why the sections of a stage are refused (or the stage cannot run its steps), not looking into the stages it holds.
     *
     * @param array<string, array{0: int|null, 1: int}> $sections
     */
    private function stageReason(array $sections): ?string
    {
        return $this->bodyReason($sections) ?? $this->postReason($sections) ?? $this->whenReason($sections['when'][0] ?? null)
            ?? $this->listed($sections, 'options', self::OPTIONS . ' ' . self::STEPS_IN_OPTIONS) ?? $this->listed($sections, 'tools', self::TOOLS);
    }

    /**
     * Why the sections of a stage are refused before its `post`, `when`, `options` and `tools`: a section a stage does not have, none or more than one
     * of `steps`, `stages`, `parallel` and `matrix`, or steps with no agent to run them.
     *
     * @param array<string, array{0: int|null, 1: int}> $sections
     */
    private function bodyReason(array $sections): ?string
    {
        $bodies = array_intersect_key($sections, ['steps' => 1, 'stages' => 1, 'parallel' => 1, 'matrix' => 1]);
        $wrong = $this->unknown($sections, self::STAGE, 'stage') ?? (count($bodies) !== 1 ? 'a stage has none, or more than one, of steps, stages, parallel and matrix' : null);

        return $wrong ?? (isset($sections['steps']) && !$this->agent ? self::NO_AGENT : null);
    }

    /**
     * Whether an `agent` section is `agent none`.
     *
     * @param array{0: int|null, 1: int} $section
     */
    private function none(array $section): bool
    {
        return $section[0] === null && ($this->tokens[$section[1] + 1]['text'] ?? '') === 'none';
    }

    /** Options a stage may have beside the pipeline's. */
    private const STEPS_IN_OPTIONS = 'skipDefaultCheckout';

    /** @param array<string, array{0: int|null, 1: int}> $sections */
    private function inner(array $sections): ?string
    {
        if (isset($sections['stages'])) {
            return $this->stagesReason($sections['stages'][0]);
        }
        if (isset($sections['parallel'])) {
            return $this->stagesReason($sections['parallel'][0]);
        }
        if (isset($sections['matrix']) && $sections['matrix'][0] !== null) {
            $matrix = $this->sections($sections['matrix'][0]);

            return $this->unknown($matrix, self::MATRIX, 'matrix') ?? (isset($matrix['stages']) ? $this->stagesReason($matrix['stages'][0]) : null);
        }

        return null;
    }

    /** Why the conditions of a `when { }` are refused. */
    private function whenReason(?int $open): ?string
    {
        foreach ($open === null ? [] : $this->statements($open) as [$name, , $brace]) {
            if (!in_array($name, explode(' ', self::WHEN), true)) {
                return 'when { } holds a condition Jenkins does not have: ' . CiSchema::path('', $name);
            }
            if (in_array($name, ['not', 'allOf', 'anyOf'], true)) {
                $wrong = $this->whenReason($brace);
                if ($wrong !== null) {
                    return $wrong;
                }
            }
        }

        return null;
    }

    /** @param array<string, array{0: int|null, 1: int}> $sections */
    private function postReason(array $sections): ?string
    {
        return $this->listed($sections, 'post', self::POST);
    }

    /**
     * Why the entries of a section are refused: one is not on its list.
     *
     * @param array<string, array{0: int|null, 1: int}> $sections
     */
    private function listed(array $sections, string $section, string $list): ?string
    {
        $open = $sections[$section][0] ?? null;
        foreach ($open === null ? [] : $this->statements($open) as [$name]) {
            if (!in_array($name, explode(' ', $list), true)) {
                return "{$section} { } holds " . CiSchema::path('', $name) . ', which Jenkins does not have there';
            }
        }

        return null;
    }

    /** @param array<string, array{0: int|null, 1: int}> $sections */
    private function unknown(array $sections, string $list, string $where): ?string
    {
        foreach (array_keys($sections) as $name) {
            if (!in_array($name, explode(' ', $list), true)) {
                return "the {$where} has a section Jenkins does not have: " . CiSchema::path('', $name);
            }
        }

        return null;
    }

    /**
     * The sections of a block by name, each with the brace that opens its body (`null` for one without a body) and where its word stands.
     *
     * @return array<string, array{0: int|null, 1: int}>
     */
    private function sections(int $open): array
    {
        $sections = [];
        foreach ($this->statements($open) as [$name, $at, $brace]) {
            $sections[$name] ??= [$brace, $at];
        }

        return $sections;
    }

    /**
     * The statements of a block: the word each starts with, where it stands, and the brace that opens its body (or `null`). A statement starts after the
     * opening brace, after a `;`, or at the start of a line, outside parentheses and inner blocks.
     *
     * @return list<array{0: string, 1: int, 2: int|null}>
     */
    private function statements(int $open): array
    {
        $close = $this->braces[$open] ?? $open;
        $found = [];
        $start = true;
        for ($i = $open + 1; $i < $close; $i++) {
            $this->budget->node();
            $token = $this->tokens[$i];
            if (($start || $token['first']) && $token['type'] === 'ident') {
                $found[] = [$token['text'], $i, null];
            }
            $start = $token['type'] === 'punct' && $token['text'] === ';';
            $i = $this->skipped($i, $found);
        }

        return $found;
    }

    /**
     * Where the reading of statements goes on after a token: past the parentheses or the block it opens (a block is the body of the statement before
     * it, when that has none yet).
     *
     * @param list<array{0: string, 1: int, 2: int|null}> $found
     */
    private function skipped(int $i, array &$found): int
    {
        if (isset($this->parens[$i])) {
            return $this->parens[$i];
        }
        if (!isset($this->braces[$i])) {
            return $i;
        }
        $last = count($found) - 1;
        if ($last >= 0 && $found[$last][2] === null) {
            $found[$last][2] = $i;
        }

        return $this->braces[$i];
    }
}
