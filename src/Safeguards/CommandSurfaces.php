<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

use Closure;

/**
 * Evidence surfaces for a command that composer scripts and CI steps run (no
 * upstream file; the shared logic of the inline coverage minimums, the
 * `phpcpd` duplication surface, the tool catalog of {@see ToolChecks} and the
 * check scripts of {@see Scripts}).
 *
 * A composer script whose body matches is **configured**, located at its
 * `composer.json` line, and **structurally-wired** when a CI step reaches it
 * through documented references ({@see Wiring::ciReachableScripts()}). A CI
 * step whose command matches is the enforcement point itself: wired, located
 * at the CI file and line. Nothing is executed and passing is never inferred.
 *
 * A command that **runs but cannot gate** — behind a masking `|| true`, or in
 * a step a walker collected as non-gating (`continue-on-error`, `allow_failure`,
 * a manual job, an epilogue, …) — is still a configuration surface: it is
 * **configured**, located at its line, with a note that it does not gate and
 * why when known ({@see self::nonGating()}). A tool or kind that only such
 * commands match is therefore `configured`, not `absent`; a gating match
 * anywhere keeps the stronger level.
 */
final class CommandSurfaces
{
    /**
     * @param Closure(string): bool $matches whether a script body or CI command is the command
     * @param Closure(array{name: string, body: string, line: int, commands: list<string>}, array{workflow: string, chain: list<string>, depth: int}|null): string $scriptNote
     *        the note for a matching script, given its CI reach (`null` when no CI step reaches it)
     * @param Closure(string, int): string $ciNote the note for a matching CI step, given its file and line
     * @param string $subject what the notes of a non-gating surface name (the tool, kind or budget)
     * @return list<array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}>
     */
    public static function collect(SafeguardContext $ctx, Closure $matches, Closure $scriptNote, Closure $ciNote, string $subject = 'it'): array
    {
        $surfaces = [...self::scriptSurfaces($ctx, $matches, $scriptNote), ...self::ciSurfaces($ctx, $matches, $ciNote)];
        $wired = array_filter($surfaces, static fn(array $surface): bool => $surface['level'] === 'structurally-wired');

        return $wired !== [] ? $surfaces : [...$surfaces, ...self::nonGating($ctx, $matches, $subject)];
    }

    /**
     * The composer scripts whose body matches: configured, wired when a gating CI step reaches them (bounded: {@see Bounded}).
     *
     * @param Closure(string): bool $matches
     * @param Closure(array{name: string, body: string, line: int, commands: list<string>}, array{workflow: string, chain: list<string>, depth: int}|null): string $scriptNote
     * @return list<array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}>
     */
    private static function scriptSurfaces(SafeguardContext $ctx, Closure $matches, Closure $scriptNote): array
    {
        $surfaces = new Bounded();
        $reach = null;
        foreach ($ctx->scripts() as $script) {
            if (!Wiring::scriptRuns($script, $matches)) {
                continue;
            }
            $reach ??= Wiring::ciReachableScripts($ctx);
            $via = $reach[$script['name']] ?? null;
            $surfaces->add([
                'level' => $via !== null ? 'structurally-wired' : 'configured',
                'locations' => [['path' => $ctx->manifestPath(), 'range' => Types::lineRange($script['line'])]],
                'notes' => [$via !== null ? $scriptNote($script, $via) : self::unreachedNote($ctx, $script['name'], $scriptNote($script, null))],
                'findings' => [],
            ]);
        }

        return $surfaces->all();
    }

    /**
     * The gating CI commands that match: the enforcement point itself, wired (bounded).
     *
     * @param Closure(string): bool $matches
     * @param Closure(string, int): string $ciNote
     * @return list<array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}>
     */
    private static function ciSurfaces(SafeguardContext $ctx, Closure $matches, Closure $ciNote): array
    {
        $surfaces = new Bounded();
        foreach ($ctx->workflows as $workflow) {
            foreach ($workflow['commands'] as $command) {
                if ($matches($command['text'])) {
                    $surfaces->add([
                        'level' => 'structurally-wired',
                        'locations' => [['path' => $workflow['path'], 'range' => Types::lineRange($command['line'])]],
                        'notes' => [$ciNote($workflow['path'], $command['line'])],
                        'findings' => [],
                    ]);
                }
            }
        }

        return $surfaces->all();
    }

    /**
     * The `configured` surfaces of the commands that run but cannot gate: composer script commands and CI commands that match only behind a masking `|| true`, and CI commands a walker collected as non-gating (bounded).
     *
     * @param Closure(string): bool $matches
     * @return list<array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}>
     */
    public static function nonGating(SafeguardContext $ctx, Closure $matches, string $subject): array
    {
        $surfaces = new Bounded();
        foreach ($ctx->scripts() as $script) {
            if (!Wiring::scriptRuns($script, $matches) && Wiring::scriptRuns($script, static fn(string $command): bool => self::matchesMasked($matches, $command))) {
                $surfaces->add(self::surface($ctx->manifestPath(), $script['line'], "{$subject}: script '{$script['name']}' runs it only " . self::maskPhrase($script['commands'], $matches) . ', so it does not gate'));
            }
        }
        foreach ($ctx->workflows as $workflow) {
            self::nonGatingCommands($workflow, $matches, $subject, $surfaces);
        }

        return $surfaces->all();
    }

    /**
     * @param array{path: string, commands: list<array{text: string, line: int}>, nonGating?: list<array{text: string, line: int, why?: string}>} $workflow
     * @param Closure(string): bool $matches
     */
    private static function nonGatingCommands(array $workflow, Closure $matches, string $subject, Bounded $surfaces): void
    {
        foreach ($workflow['commands'] as $command) {
            if (!$matches($command['text']) && self::matchesMasked($matches, $command['text'])) {
                $surfaces->add(self::surface($workflow['path'], $command['line'], "{$subject}: {$workflow['path']} runs it " . MaskReason::phrase($command['text']) . ', so it does not gate'));
            }
        }
        foreach ($workflow['nonGating'] ?? [] as $command) {
            if ($matches($command['text']) || self::matchesMasked($matches, $command['text'])) {
                $surfaces->add(self::surface($workflow['path'], $command['line'], self::runsButDoesNotGate($subject, $workflow['path'], $command['why'] ?? null)));
            }
        }
    }

    /**
     * The note of a script no gating CI step reaches: when CI does reference it, but only in a step that does not
     * gate, that is said instead of "no CI workflow references the script".
     */
    public static function unreachedNote(SafeguardContext $ctx, string $script, string $note): string
    {
        $weak = Wiring::ciNonGatingReachableScripts($ctx)[$script] ?? null;
        if ($weak === null) {
            return $note;
        }

        return str_replace(Wiring::NO_REFERENCE, 'CI references the script only in a step that does not gate (' . Wiring::describeReach($script, $weak) . ')', $note);
    }

    /** The note of a command a walker collected as non-gating. */
    public static function runsButDoesNotGate(string $subject, string $path, ?string $why): string
    {
        return "{$subject}: {$path} runs it but it does not gate" . ($why !== null ? " ({$why})" : '');
    }

    /**
     * Why the commands of a script that match only in their masked invocations cannot gate ({@see MaskReason}).
     *
     * @param list<string> $commands
     * @param Closure(string): bool $matches
     */
    private static function maskPhrase(array $commands, Closure $matches): string
    {
        return MaskReason::phraseAll(array_values(array_filter($commands, static fn(string $command): bool => !$matches($command) && self::matchesMasked($matches, $command))));
    }

    /**
     * Whether `$command` matches only in its masked invocations.
     *
     * @param Closure(string): bool $matches
     */
    private static function matchesMasked(Closure $matches, string $command): bool
    {
        return Shell::underMask(static fn(): bool => $matches($command));
    }

    /**
     * @return array{level: string, locations: list<array<string, mixed>>, notes: list<string>, findings: list<array<string, mixed>>}
     */
    private static function surface(string $path, int $line, string $note): array
    {
        return [
            'level' => 'configured',
            'locations' => [['path' => $path, 'range' => Types::lineRange($line)]],
            'notes' => [$note],
            'findings' => [],
        ];
    }
}
