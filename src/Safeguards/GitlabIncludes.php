<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

use Closure;

/**
 * The local `include:` files of a GitLab configuration, read and merged the way GitLab merges them (no upstream file; round 24). An included file is part
 * of the configuration: it may set `default:`, `workflow:`, `variables:`, or keys of a job of the same name, and up to round 23 it was recorded as an
 * external and never read. A file of the repository is no unknown: it is read here, within the budgets of the inspection ({@see CiFiles}, the YAML cost
 * model), and merged in front of the file that includes it (docs, "Merge method for include": "After all configuration added with `include` is merged
 * together, the main configuration is merged with the included configuration"; hash maps are merged key by key, anything else is replaced, the including
 * file wins).
 *
 * An entry is read when it is a path of the repository that is written out: a string that is no URL, or a map with the one key `local`; the files it
 * includes are read in turn. Every other entry (`remote:`, `project:`, `template:`, `component:`, an entry with `rules:` or `inputs:`, a path with a
 * wildcard or a variable, a file that is missing or cannot be read, more files or more levels than are read) **stays in `include:`**, and
 * {@see GitlabWalker} takes the credit of the file for it.
 */
final class GitlabIncludes
{
    /** The most files one configuration is merged from, and the most levels of includes. */
    private const MAX_FILES = 32;
    private const MAX_DEPTH = 8;
    /** A path of the repository that is written out: no variable, no wildcard, no `..`. */
    private const PATH_RE = '~^/?(?:[\w.@+-]+/)*[\w.@+-]+\.ya?ml$~';

    /** @var array<string, true> the files that are being read or were read: a file is merged once */
    private array $seen = [];

    /** @param Closure(string): (array<array-key, mixed>|null) $read the mapping of a file of the repository by its path, or `null` when it is absent or not read */
    private function __construct(private readonly Closure $read) {}

    /**
     * The configuration with its local includes merged in; `include:` holds the entries that were not read (no key when every one was).
     *
     * @param array<array-key, mixed> $data the configuration as it is written
     * @param Closure(string): (array<array-key, mixed>|null) $read
     * @return array<array-key, mixed>
     */
    public static function merged(array $data, Closure $read): array
    {
        return isset($data['include']) ? (new self($read))->resolved($data, 0) : $data;
    }

    /**
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    private function resolved(array $data, int $depth): array
    {
        $include = $data['include'] ?? [];
        $base = [];
        $unread = [];
        foreach (is_array($include) && array_is_list($include) ? $include : [$include] as $entry) {
            $file = $this->named($entry, $depth);
            if ($file === null) {
                $unread[] = $entry;

                continue;
            }
            $inner = $this->resolved($file, $depth + 1);
            array_push($unread, ...CiWalk::list($inner['include'] ?? []));
            $base = GitlabJobs::over($base, array_diff_key($inner, ['include' => true]));
        }
        $merged = GitlabJobs::over($base, array_diff_key($data, ['include' => true]));

        return $unread === [] ? $merged : $merged + ['include' => $unread];
    }

    /**
     * The mapping of the file an entry names, or `null` when the entry is not a local path that is written out, or the file is not read.
     *
     * @return array<array-key, mixed>|null
     */
    private function named(mixed $entry, int $depth): ?array
    {
        $path = is_string($entry) ? $entry : (is_array($entry) && array_keys($entry) === ['local'] ? $entry['local'] : null);
        if (!is_string($path) || preg_match(self::PATH_RE, $path) !== 1 || str_contains($path, '..') || $depth >= self::MAX_DEPTH) {
            return null;
        }
        $path = ltrim($path, '/');
        if (isset($this->seen[$path]) || count($this->seen) >= self::MAX_FILES) {
            return null;
        }
        $this->seen[$path] = true;

        return ($this->read)($path);
    }
}
