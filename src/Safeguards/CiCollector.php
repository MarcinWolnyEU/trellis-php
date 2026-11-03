<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

use Closure;

/**
 * What one CI walker collects (no upstream file): the one mechanism for
 * gating and non-gating runs. A command or `uses:` value that is reached and
 * runs but cannot fail the build (`continue-on-error`, `allow_failure`, a
 * manual job, an `after_script`, an epilogue, a skipped block, …) is added
 * with a `why`; it lands in `nonGating` / `nonGatingUses` instead of
 * `commands` / `uses`. A thing that is never run (a hidden job, an
 * uncalled function, an unreferenced reusable command) is simply not added.
 * Every command is charged to the {@see CiBudget}.
 *
 * @phpstan-type Walked array{commands: list<string|array{text: string, hint?: string, modes?: int, names?: list<string>}>, nonGating: list<array{text: string, why: string, hint?: string, modes?: int, names?: list<string>}>, uses: list<string>, nonGatingUses: list<string>, externals: list<string>, follow: list<array{file: string, manual: bool}>}
 */
final class CiCollector
{
    /** @var list<string|array{text: string, hint?: string, modes?: int, names?: list<string>}> */
    private array $commands = [];
    /** @var list<array{text: string, why: string, hint?: string, modes?: int, names?: list<string>}> */
    private array $nonGating = [];
    /** @var list<string> */
    private array $uses = [];
    /** @var list<string> */
    private array $nonGatingUses = [];
    /** @var array<string, true> */
    private array $externals = [];
    /** @var list<array{file: string, manual: bool}> */
    private array $follow = [];
    /** @var array<array-key, array<array-key, string>> the words of {@see self::names()} built so far, by name and value */
    private array $words = [];
    /** @var array<array-key, array<array-key, string>> the words of {@see self::arguments()} built so far */
    private array $given = [];

    /** `$modes` are the {@see CiCommands} modes of every command this collector is given (the shell of the provider). */
    public function __construct(public readonly CiBudget $budget, private readonly int $modes = 0) {}

    /**
     * One command, non-gating when `$why` is given; `$hint` is the text to locate it by.
     * Charged to the budget unless `$charged` (it came from {@see CiWalk::strings()}, which charges).
     *
     * @param list<string> $names the variables the file sets for the command (an `env:`): a test of one is no test of the environment ({@see GrammarFacts})
     */
    public function command(string $text, ?string $why = null, ?string $hint = null, bool $charged = false, int $modes = 0, array $names = []): void
    {
        if (!$charged) {
            $this->budget->command();
            $this->budget->bytes(strlen($text));
        }
        $this->add($text, $why, $hint, $modes, $names);
    }

    /**
     * The items of a script that the runner writes into one shell script (a GitLab job's `before_script`, `script` and `run`), as one command, charged
     * before they are joined (round 29: an alias of a long item repeated 1,500 times was joined first, a fatal at 128M).
     *
     * @param list<string> $items
     * @param list<string> $names
     */
    public function script(array $items, ?string $why, int $modes, array $names): void
    {
        $this->budget->command();
        $this->budget->bytes(array_sum(array_map(strlen(...), $items)) + count($items) - 1);
        $this->add(implode("\n", $items), $why, null, $modes, $names);
    }

    /**
     * The command strings of a value (a string or a nested list; charged by {@see CiWalk::strings()}).
     *
     * @param list<string> $names the variables the file sets for the commands
     */
    public function commands(mixed $value, ?string $why = null, int $modes = 0, array $names = []): void
    {
        foreach (CiWalk::strings($value, $this->budget) as $text) {
            $this->add($text, $why, null, $modes, $names);
        }
    }

    /**
     * The words {@see CiEnvironment::names()} gives a command for the variables the file sets, each built once for the file and shared by the commands
     * it is given to (round 29): they were built again, and kept, for each job.
     *
     * @param array<string, list<string>|null> $variables
     * @return list<string>
     */
    public function names(array $variables): array
    {
        return CiEnvironment::names($variables, $this->words);
    }

    /**
     * The words {@see CiEnvironment::arguments()} gives a GitHub command, each built once for the file (round 29).
     *
     * @param array<array-key, mixed> $env
     * @param Closure(string): (list<string>|null) $values
     * @return list<string>
     */
    public function arguments(string $script, array $env, Closure $values): array
    {
        return CiEnvironment::arguments($script, $env, $values, $this->given);
    }

    /** A `uses:` value, non-gating when `$why` is given. */
    public function uses(string $uses, ?string $why = null): void
    {
        $this->budget->use();
        $this->budget->bytes(strlen($uses));
        if ($why === null) {
            $this->uses[] = $uses;
        } else {
            $this->nonGatingUses[] = $uses;
        }
    }

    /** The start of an external that says a step was not read at all (a shell that is not a shell): its note has no "is not followed". */
    public const NOT_READ = 'not read: ';

    /** A construct that pulls configuration from elsewhere, recorded and never followed. */
    public function external(string $label): void
    {
        $this->budget->use();
        $this->budget->bytes(strlen($label));
        $this->externals[$label] = true;
    }

    /** A file to read next (Semaphore promotions); `$manual` when it is promoted by hand. */
    public function follow(string $file, bool $manual = false): void
    {
        $this->follow[] = ['file' => $file, 'manual' => $manual];
    }

    /**
     * @return Walked
     */
    public function result(): array
    {
        return [
            'commands' => $this->commands,
            'nonGating' => $this->nonGating,
            'uses' => $this->uses,
            'nonGatingUses' => $this->nonGatingUses,
            'externals' => array_keys($this->externals),
            'follow' => $this->follow,
        ];
    }

    /** @param list<string> $names */
    private function add(string $text, ?string $why, ?string $hint, int $modes, array $names): void
    {
        $modes |= $this->modes;
        $extra = ($hint === null ? [] : ['hint' => $hint]) + ($modes === 0 ? [] : ['modes' => $modes]) + ($names === [] ? [] : ['names' => $names]);
        if ($why !== null) {
            $this->nonGating[] = ['text' => $text, 'why' => $why] + $extra;
        } else {
            $this->commands[] = $extra === [] ? $text : ['text' => $text] + $extra;
        }
    }
}
