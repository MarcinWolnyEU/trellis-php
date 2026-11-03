<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * The marks of the logical commands of one value (no upstream file; `CiCommands::logical()` calls it, and the shell it describes is
 * the modes of that class as booleans). The shell the value runs in is followed command by command: its `pipefail` and `errexit` as
 * the `set` commands of the value change them ({@see SetOptions}: an option is turned on only by a `set` at the top level of the script,
 * and off by one anywhere), the state it starts in and the status the value passes on to an `exit` ({@see ExitStatus}, read once and
 * only when a command needs it). Each command is given the marks of what makes its failure lost, and the script as a whole is read for
 * what no single line tells ({@see ScriptFlow}): the commands in the body of a function, the ones that never run, and the ones that
 * start inside a group or a block are marked.
 */
final class CiMarks
{
    /** The text of a command with one of these has more than one statement. */
    private const STATEMENTS = ";&|\n";

    private bool $pipefail;
    private bool $errexit;
    private bool $explicit = false;
    private readonly int $last;
    private readonly bool $never;
    private readonly bool $members;
    /** @var array{lifted: array<int, array{only: int|null, cond?: bool}>, ignored: array<int, int>, piped: array<int, int>}|null */
    private ?array $passed = null;

    /**
     * @param list<array{text: string, first: int, hint: string}> $commands
     * @param array{noPipefail: bool, noErrexit: bool, lastOnly: bool, powershell: bool, unknownShell: bool, posix: bool, expression: bool, cwd: int, names: list<string>} $shell
     */
    private function __construct(private readonly array $commands, private readonly array $shell, private readonly ?CiBudget $budget)
    {
        $this->pipefail = !$shell['noPipefail'];
        $this->errexit = !$shell['noErrexit'];
        $this->never = $shell['lastOnly'];
        $this->last = count($commands) - 1;
        $this->members = self::hasListMembers($commands);
    }

    /**
     * @param list<array{text: string, first: int, hint: string}> $commands
     * @param array{noPipefail: bool, noErrexit: bool, lastOnly: bool, powershell: bool, unknownShell: bool, posix: bool, expression: bool, cwd: int, names: list<string>} $shell the shell the value starts in
     * @param bool $functions the value may define functions
     * @param bool $unread a quote or a substitution of the value stayed open to the cap or the end ({@see CiLines::join()})
     * @return list<array{text: string, first: int, hint: string}>
     */
    public static function apply(array $commands, array $shell, ?CiBudget $budget, bool $functions, bool $unread = false): array
    {
        // a quote or a substitution the join could not close: the lines after it were not read as they were written, so nothing is credited
        $flow = $unread ? array_fill(0, count($commands), ScriptFlow::DEAD) : self::flowOf($commands, $shell, $budget, $functions);

        return (new self($commands, $shell, $budget))->run($flow);
    }

    /**
     * The flags {@see ScriptFlow} (a POSIX shell) and {@see PwshFlow} (PowerShell) give the commands; both for a shell nothing is known
     * about, none for `cmd` and `bat`, whose forms are not read.
     *
     * @param list<array{text: string, first: int, hint: string}> $commands
     * @param array{noPipefail: bool, noErrexit: bool, lastOnly: bool, powershell: bool, unknownShell: bool, posix: bool, expression: bool, cwd: int, names: list<string>} $shell
     * @return array<int, int>
     */
    private static function flowOf(array $commands, array $shell, ?CiBudget $budget, bool $functions): array
    {
        if (!$functions && !$shell['powershell'] && !self::worthReading($commands)) {
            return [];
        }
        $texts = array_column($commands, 'text');
        if ($shell['unknownShell']) {
            $both = self::posixFlow($texts, $shell, $budget);
            foreach (self::pwshFlow($texts, $shell) as $k => $flags) {
                $both[$k] = ($both[$k] ?? 0) | $flags;
            }

            return $both;
        }
        if ($shell['powershell']) {
            return self::pwshFlow($texts, $shell);
        }

        if ($shell['lastOnly']) {
            // (`cmd` and `bat`: no form is read; a script the grammar may not read at all is credited nowhere, round 23)
            return $shell['expression'] ? array_fill(0, count($texts), ScriptFlow::OUTSIDE) : [];
        }

        return self::posixFlow($texts, $shell, $budget);
    }

    /**
     * The flags of a PowerShell script: those of {@see PwshFlow}, or {@see ScriptFlow::OUTSIDE} on every command when the script is outside {@see PwshGrammar}.
     *
     * @param list<string> $texts
     * @param array{noPipefail: bool, noErrexit: bool, lastOnly: bool, powershell: bool, unknownShell: bool, posix: bool, expression: bool, cwd: int, names: list<string>} $shell
     * @return array<int, int>
     */
    private static function pwshFlow(array $texts, array $shell): array
    {
        return PwshGrammar::outside($texts, $shell['expression']) ? array_fill(0, count($texts), ScriptFlow::OUTSIDE) : PwshFlow::scan($texts);
    }

    /**
     * The flags of a script of a POSIX shell: those of {@see ScriptFlow}, and {@see ScriptFlow::OUTSIDE} on the commands the credit grammar
     * takes out ({@see CreditGrammar}). A script that is wholly outside it credits nothing, so the passes of {@see ScriptFlow} are not run.
     *
     * @param list<string> $texts
     * @param array{noPipefail: bool, noErrexit: bool, lastOnly: bool, powershell: bool, unknownShell: bool, posix: bool, expression: bool, cwd: int, names: list<string>} $shell
     * @return array<int, int>
     */
    private static function posixFlow(array $texts, array $shell, ?CiBudget $budget): array
    {
        $verdict = CreditGrammar::judge($texts, $shell);
        $flow = $verdict['all'] ? [] : ScriptFlow::scan($texts, $budget);
        foreach ($verdict['all'] ? array_keys($texts) : array_keys($verdict['lines']) as $k) {
            $flow[$k] = ($flow[$k] ?? 0) | ScriptFlow::OUTSIDE;
        }

        return $flow;
    }

    /**
     * Whether the commands are worth a pass of {@see ScriptFlow} and of {@see CreditGrammar}: there are two or more, or the one has a shape that {@see ScriptDoubts}
     * reads, or runs a check: a check is credited only through the grammar, whatever the value is made of.
     *
     * @param list<array{text: string, first: int, hint: string}> $commands
     */
    private static function worthReading(array $commands): bool
    {
        return count($commands) > 1 || ($commands !== [] && (self::mayBeCompound($commands[0]['text']) || Shell::recognizeChecks($commands[0]['text']) !== []));
    }

    /** Whether a single command has a group, a block, a negation or a list that {@see ScriptDoubts} reads. */
    public static function mayBeCompound(string $text): bool
    {
        return strpbrk($text, '(){}!;&|') !== false || preg_match('~\b(?:if|while|until|fi|done|esac)\b~', $text) === 1;
    }

    /**
     * @param array<int, int> $flow the {@see ScriptFlow} flags of the commands that have any
     * @return list<array{text: string, first: int, hint: string}>
     */
    private function run(array $flow): array
    {
        $commands = $this->commands;
        foreach ($commands as $k => $command) {
            $flags = $flow[$k] ?? 0;
            $commands[$k]['text'] .= $this->marksOf($k, $command['text']) . self::flowMarks($flags);
            $this->afterSet($command['text'], ($flags & (ScriptFlow::NESTED | ScriptFlow::FUNCTION)) !== 0);
        }

        return $commands;
    }

    /** The marks of the flags {@see ScriptFlow} gives a command. */
    private static function flowMarks(int $flags): string
    {
        return $flags === 0 ? '' : (($flags & ScriptFlow::FUNCTION) !== 0 ? ShellMarks::FUNCTION : '')
            . (($flags & ScriptFlow::DEAD) !== 0 ? ShellMarks::DEAD : '') . (($flags & ScriptFlow::NESTED) !== 0 ? ShellMarks::NESTED : '')
            . (($flags & ScriptFlow::OUTSIDE) !== 0 ? ShellMarks::OUTSIDE : '');
    }

    private function marksOf(int $k, string $text): string
    {
        [$ignored, $offLast] = $this->kind($k, $text);
        if ($ignored || $offLast || $this->members || self::readsStatus($text)) {
            $this->passed ??= $this->passedOn();
        }
        $lifted = $this->passed['lifted'][$k] ?? null;
        // `offLast`: the last line of a shell that goes on after a failure: only its last command decides, and the status it passes on is its own
        $context = ($ignored ? $this->ignoredMark($lifted) : $this->contextMark($k)) . ($offLast ? $this->offMark($lifted) : '') . $this->turnsOffMark($k, $text);

        return self::listMarks($text, $lifted, $k < $this->last, !$this->pipefail, $context);
    }

    /**
     * Whether the command is lost because the shell goes on after a failure and it is not the last of the value (`ignored`), or it is
     * the last line of a shell that goes on after a failure and has more than one statement (`offLast`).
     *
     * @return array{0: bool, 1: bool}
     */
    private function kind(int $k, string $text): array
    {
        $before = $k < $this->last;
        $goesOn = $this->never || !$this->errexit;

        return [$before && $goesOn, !$before && $goesOn && strpbrk($text, self::STATEMENTS) !== false];
    }

    /**
     * @param array{only: int|null, cond?: bool}|null $lifted
     */
    private function offMark(?array $lifted): string
    {
        return $lifted === null ? ShellMarks::OFF : $this->ignoredMark($lifted);
    }

    /** A `set +e` in a line that is not the last turns errexit off for the rest of it: the last statement of the line is lost as well. */
    private function turnsOffMark(int $k, string $text): string
    {
        $turnsOff = $k < $this->last && $this->errexit && strpbrk($text, self::STATEMENTS) !== false && ShellMasks::option($text, 'errexit') === false;

        return $turnsOff ? ShellMarks::MID : '';
    }

    /**
     * The state of the shell after the `set` commands of `$text`: `pipefail`, `errexit`, and whether `errexit` was turned off by a `set`.
     * `$nested`: the line starts inside a group, a block or a function body, where a `set` turns nothing on.
     */
    private function afterSet(string $text, bool $nested): void
    {
        $set = SetOptions::option($text, 'errexit', $nested);
        $this->pipefail = SetOptions::option($text, 'pipefail', $nested) ?? $this->pipefail;
        $this->errexit = $set ?? $this->errexit;
        $this->explicit = $set === null ? $this->explicit : !$set;
    }

    /**
     * The mark of a command in a compound that is a member of a list or a pipe: errexit is ignored for everything in it (the analysis
     * reports only the commands whose status is not passed on explicitly).
     */
    private function contextMark(int $k): string
    {
        $inContext = isset($this->passed['ignored'][$k]) || (!$this->pipefail && isset($this->passed['piped'][$k]));

        return $inContext ? ShellMarks::CONTEXT : '';
    }

    /**
     * The mark of a command that is not the last of its value: none when the value passes its status on (the pipe position that is
     * read, when it is one), else the reason it is ignored: an explicit `set +e`, or a shell that goes on after a failure.
     *
     * @param array{only: int|null, cond?: bool}|null $lifted
     */
    private function ignoredMark(?array $lifted): string
    {
        if ($lifted === null) {
            return $this->explicit ? ShellMarks::IGNORED : ShellMarks::NOT_LAST;
        }

        return $lifted['only'] === null ? '' : ShellMarks::only($lifted['only']);
    }

    /**
     * The marks of a command that follow its context: the condition of an `if` is propagated when the branch taken on failure exits, and
     * a line before the last loses what its `&&` lists lose.
     *
     * @param array{only: int|null, cond?: bool}|null $lifted
     * @param string $context the mark of the context the command is in
     */
    private static function listMarks(string $text, ?array $lifted, bool $before, bool $noPipefail, string $context): string
    {
        $pipe = $noPipefail && str_contains($text, '|') ? ShellSegments::NO_PIPEFAIL : '';
        $list = str_contains($text, '&&') || str_contains($text, '||') ? ($before ? ShellMarks::MID : ShellMarks::LAST) : '';

        return $pipe . $context . (isset($lifted['cond']) ? ShellMarks::COND_OK : '') . $list;
    }

    /**
     * Whether a command of the value closes a compound that is a member of a list or a stage of a pipeline (`fi || true`, `) && x`,
     * `done | tee`): errexit is ignored inside the first, and the second is a subshell whose status the pipeline may lose.
     *
     * @param list<array{text: string, first: int, hint: string}> $commands
     */
    private static function hasListMembers(array $commands): bool
    {
        return preg_match('~(?:^|[\s;(])(?:fi|done|esac|\)|\})\s*(?:&&|\|)~m', implode("\n", array_column($commands, 'text'))) === 1;
    }

    /** Whether the command has an `if` or captures a status after `||` (`check || rc=$?`): the value is analysed for them. */
    private static function readsStatus(string $text): bool
    {
        return preg_match('~(?:^|[;&|({]\s*)if\s|\|\|\s*[A-Za-z_]\w*=~', $text) === 1;
    }

    /**
     * The commands whose status the value passes on to an `exit` ({@see ExitStatus}); none in `cmd` and `bat`, whose forms are not read.
     *
     * @return array{lifted: array<int, array{only: int|null, cond?: bool}>, ignored: array<int, int>, piped: array<int, int>}
     */
    private function passedOn(): array
    {
        $powershell = $this->shell['powershell'];
        if ($this->never && !$powershell && !$this->shell['unknownShell']) {
            return ['lifted' => [], 'ignored' => [], 'piped' => []];
        }
        $texts = array_map(static fn(array $command): string => ShellMarks::plain($command['text']), $this->commands);
        $bash = ExitStatus::analyse($texts, $powershell, $this->budget);
        if (!$this->shell['unknownShell']) {
            return $bash;
        }
        // a shell nothing is known about: only what bash and PowerShell both lift
        $shared = array_uintersect_assoc($bash['lifted'], ExitStatus::propagated($texts, true, $this->budget), static fn(array $a, array $b): int => $a <=> $b);

        return ['lifted' => $shared, 'ignored' => $bash['ignored'], 'piped' => $bash['piped']];
    }
}
