<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * Reads CI files under a size budget (no upstream file). The size is checked
 * with `filesize` **before** a file is read (a 210 MB `.gitlab-ci.yml` must
 * not be loaded to be refused), a file over {@see self::MAX_BYTES} is not
 * read, and an aggregate budget across all CI files of one inspection
 * ({@see self::MAX_TOTAL_BYTES}) turns the files past it into issues; so does a budget on the commands read from
 * them ({@see self::chargeCommands()}), which bounds what the shell analysis has to lex and hold. A
 * refused file (over a limit, or resolving through a symlink to a place outside the root) is reported as an `issue` (so `unknown`), never silently
 * skipped.
 */
final class CiFiles
{
    /** The most bytes of one CI file: GitLab's own default limit for a CI configuration. */
    public const MAX_BYTES = 1_048_576;

    /** The most CI bytes one inspection reads (8 MiB). */
    public const MAX_TOTAL_BYTES = 8_388_608;

    /** The most command bytes and commands one inspection reads from its CI files and composer scripts. */
    public const MAX_COMMAND_BYTES = 1_048_576;
    public const MAX_COMMANDS = 8_000;

    /** The most bytes of command text one inspection lets its CI files make the walkers and the lexer look at (a repeated string counted each time). */
    public const MAX_VISITED_BYTES = 8_388_608;
    /** The most `uses:` values and externals one inspection lets its CI files list (the real corpus peaks at 681). */
    public const MAX_USES = 10_000;

    private int $total = 0;
    private int $visited = 0;
    private int $uses = 0;
    private int $commandBytes = 0;
    private int $commands = 0;
    /** @var array<string, array<string, int>> the names in each directory that was listed, by directory */
    private array $listings = [];
    /** The most times a directory is listed again for a name its listing lacks ({@see self::exact()}; round 28). */
    private const MAX_RELISTS = 64;
    /** @var array<string, int> how many times each directory was listed again */
    private array $relisted = [];
    /** The runs of the patterns of the inspection's CI files ({@see CiRegex}). */
    public readonly CiRegex $regex;

    public function __construct()
    {
        $this->regex = new CiRegex();
    }

    /** The bytes of command text charged to the inspection so far. */
    public function visited(): int
    {
        return $this->visited;
    }

    /** Charge `$count` bytes of command text about to be looked at; a {@see CiLimitError} when the inspection's budget is spent. */
    public function chargeVisited(int $count): void
    {
        $this->visited += $count;
        if ($this->visited > self::MAX_VISITED_BYTES) {
            throw new CiLimitError('the CI files of this repository describe more than ' . self::MAX_VISITED_BYTES . ' bytes of commands');
        }
    }

    /** Charge one `uses:` value or external; a {@see CiLimitError} when the inspection's budget is spent. */
    public function chargeUse(): void
    {
        if (++$this->uses > self::MAX_USES) {
            throw new CiLimitError('the CI files of this repository list more than ' . self::MAX_USES . ' uses and externals');
        }
    }

    /**
     * The reason a file that holds at least `$count` commands must be refused before its commands are read, or `null` (round 22: every command of a value is read
     * by the credit grammar, a value of one command too, and the budget of the inspection was charged only after a whole file had been read: eight workflows
     * of 10,000 one-command steps were read in full, 72,000 commands for nothing).
     */
    public function refusedFor(int $count): ?string
    {
        return $this->commands + $count > self::MAX_COMMANDS ? CiIssue::COMMAND_BUDGET . self::MAX_COMMANDS . ' commands or ' . self::MAX_COMMAND_BYTES . ' bytes' : null;
    }

    /**
     * Charge the commands read from one CI file; the reason the file must be refused when the budget is spent, else `null`.
     *
     * @param list<array{text: string}> $commands
     */
    public function chargeCommands(array $commands): ?string
    {
        $bytes = 0;
        foreach ($commands as $command) {
            $bytes += strlen($command['text']);
        }
        if ($this->commandBytes + $bytes > self::MAX_COMMAND_BYTES || $this->commands + count($commands) > self::MAX_COMMANDS) {
            return CiIssue::COMMAND_BUDGET . self::MAX_COMMANDS . ' commands or ' . self::MAX_COMMAND_BYTES . ' bytes';
        }
        $this->commandBytes += $bytes;
        $this->commands += count($commands);

        return null;
    }

    /**
     * `$lossy` is for a file whose consumer decodes like Node (a Jenkinsfile): invalid UTF-8 is replaced by U+FFFD and the file is
     * read. Every other CI file is YAML, which libyaml (GitLab, Travis) and Go's yaml (CircleCI, Semaphore, actionlint) refuse when it
     * is not valid UTF-8; GitHub's own reader is not known to, and refusing is the safe side. Such a file is an `issue`, never read
     * as if its bad bytes were text.
     *
     * Round 25: a path is found by its exact name ({@see self::exact()}), on every system: a CI service reads the file from the git tree, where
     * `CI/A.yml` is not `ci/a.yml` (Windows found it, Linux did not). A path a CI file names (`$named`: a local `include:`, a promoted pipeline) is
     * also read only when no part of it is a symlink: the CI reads the link's own text, which is no configuration.
     *
     * @return array{text: string}|array{issue: string}|null `null` when the file is absent or unreadable
     */
    public function read(string $root, string $rel, bool $lossy = false, bool $named = false): ?array
    {
        if (!$this->exact($root, $rel, !$named)) {
            return null;
        }
        $abs = rtrim($root, '/\\') . '/' . $rel;
        $issue = self::located($root, $abs);
        if ($issue !== '') {
            return $issue === null ? null : ['issue' => $issue];
        }
        // (round 29: once the work meter is spent, no later CI file is read. A file the meter stopped had not charged all its commands, uses and bytes to
        // the budgets of the inspection, and a later file that round 27 refused for one of them was read and credited. Round 30: a limit of any kind)
        $stopped = $this->regex->stopped();
        if ($stopped !== null) {
            return ['issue' => CiIssue::TOO_LARGE . $stopped];
        }
        $size = (int) @filesize($abs);
        $over = $this->overBudget($size);
        if ($over !== null) {
            return ['issue' => $over];
        }
        $bytes = ConfigText::readExact($root, $rel);
        if ($bytes === null) {
            return null;
        }
        $text = $lossy || mb_check_encoding($bytes, 'UTF-8') ? ConfigText::scrubbed($bytes) : null;
        if ($text === null) {
            return ['issue' => 'not read: the file is not valid UTF-8, which a CI service refuses'];
        }
        $this->total += $size;

        return ['text' => $text];
    }

    /** Why a file the path names is not read: `null` when there is no file, `''` when it is a file inside the repository. */
    private static function located(string $root, string $abs): ?string
    {
        if (is_link($abs) && !file_exists($abs)) {
            return 'not read: the file ' . ConfigText::DANGLING;
        }
        if (!is_file($abs)) {
            return null;
        }

        return ConfigText::inside($root, $abs) ? '' : 'not read: the file resolves outside the repository';
    }

    /**
     * Whether every part of a repository path (`/` between the parts) is a name its directory lists, byte for byte; with `$links` false, also that
     * no part of it is a symlink. `.`, `..` and an empty part are never found.
     */
    public function exact(string $root, string $rel, bool $links = true): bool
    {
        $dir = rtrim($root, '/\\');
        $parts = explode('/', $rel);
        foreach ($parts as $i => $part) {
            // (a name that a listing made earlier lacks is looked for once more: the directory may have changed since; round 28: at most MAX_RELISTS times
            // for a directory, since a file can name thousands of paths that do not exist, and each was a listing of the whole directory)
            if ($part === '' || $part === '.' || $part === '..' || (!isset($this->listing($dir)[$part]) && !isset($this->listing($dir, ($this->relisted[$dir] ?? 0) < self::MAX_RELISTS)[$part]))) {
                return false;
            }
            $dir .= '/' . $part;
            if (!self::followed($root, $dir, $links, $i === count($parts) - 1)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a part of a path that is a link is followed: never with `$links` false; a directory only inside the repository (the next listing would
     * read a directory outside); the file itself (the last part) always, since {@see self::read()} says when it is a link to nothing or out of the
     * repository.
     */
    private static function followed(string $root, string $path, bool $links, bool $last): bool
    {
        return !is_link($path) || ($links && ($last || ConfigText::inside($root, $path)));
    }

    /**
     * The names a directory lists (none for one that cannot be listed).
     *
     * @return array<string, int>
     */
    private function listing(string $dir, bool $again = false): array
    {
        if ($again || !isset($this->listings[$dir])) {
            $this->relisted[$dir] = ($this->relisted[$dir] ?? 0) + (int) $again;
            $names = is_dir($dir) ? @scandir($dir) : false;
            $this->listings[$dir] = array_flip(array_map(strval(...), $names === false ? [] : $names));
        }

        return $this->listings[$dir];
    }

    /** Why a file of `$size` bytes is not read (it is over the size limit, or the files before it spent the byte budget), or `null`. */
    private function overBudget(int $size): ?string
    {
        if ($size > self::MAX_BYTES) {
            return CiIssue::overSize(self::MAX_BYTES);
        }

        return $this->total + $size > self::MAX_TOTAL_BYTES
            ? CiIssue::BYTE_BUDGET . self::MAX_TOTAL_BYTES . '-byte budget'
            : null;
    }
}
