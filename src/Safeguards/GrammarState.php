<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

use Closure;

/**
 * What one reading of a script by {@see CreditGrammar} knows (no upstream file; round 20): the shell options as the script has set them so far, the
 * kinds of the checks that are masked, the place of each credited copy, the captures that wait for a consumer, and the first reason the script is
 * outside the grammar. A plain holder, passed to the classes that read a part of the script ({@see GrammarStatements}, {@see GrammarCredit},
 * {@see GrammarCompounds}, {@see GrammarSets}); the one thing it does is to say which kinds of check a statement runs, once per text.
 */
final class GrammarState
{
    /** The first reason the script is outside the grammar, or `''`. */
    public string $why = '';
    /** @var array<string, true> the kinds of the checks with a copy that is not credited */
    public array $taint = [];
    /** @var array<int, array<string, true>> the kinds of the checks on each logical command */
    public array $lineKinds = [];
    /** @var array<string, true> the kinds of the checks credited at a place that one test of the environment decides at most */
    public array $reach = [];
    /** @var array{0: array<string, true>, 1: list<array<string, mixed>>}|null the check that waits for the next statement to capture its status, and its pipeline */
    public ?array $dangling = null;
    /** The variable whose status the `if` being read ends with an exit of. */
    public ?string $consumer = null;
    /** How many tests of the environment a statement in the compound being read depends on. */
    public int $path = 0;
    /** How many guards the list being credited has in front of its check. */
    public int $local = 0;
    /** How many `cd` statements the script has had so far, in the order it is read: after one, the paths of a test mean files of another directory. */
    public int $cds = 0;
    /** How many of them left the checkout or may have (`cd ..`, `cd "$DIR"`): after one, a guard of any kind is not credited, for the check may not be where the script looks for it. */
    public int $left = 0;
    public readonly GrammarCaptures $captures;
    private ?GrammarPaths $paths = null;
    /** @var array<string, list<string>> */
    private array $memo = [];
    /** @var array<string, array{0: string, 1: list<string>, 2: list<string>}> what {@see GrammarTools::read()} said of each check statement */
    public array $verdicts = [];
    /** @var array<string, array<string, true>> the kinds each statement hides ({@see GrammarTools::hidden()}) */
    public array $hidden = [];

    /**
     * @param bool $posix the shell is `/bin/sh` and not bash ({@see PosixSh})
     * @param (Closure(string, list<string>): bool)|null $script reads the script of a `sh -c '…'` with the options of its shell: whether every check in it is credited
     *        (`null` inside such a script: one level is read)
     */
    public function __construct(public readonly GrammarFacts $facts, public bool $errexit, public bool $pipefail, public readonly bool $posix = false, public readonly ?Closure $script = null)
    {
        $this->captures = new GrammarCaptures();
    }

    public function fail(string $why): void
    {
        $this->why = $this->why === '' ? $why : $this->why;
    }

    /**
     * The kinds of check a statement runs, a negated one or one behind a mask included (the recognizer reads them as a masked invocation, which is still an
     * instance of its kind), and noted for the line it is on.
     *
     * @return list<string>
     */
    public function kindsOf(string $text, int $ln): array
    {
        $kinds = $this->memo[$text] ??= self::recognize($text);
        foreach ($kinds as $kind) {
            $this->lineKinds[$ln][$kind] = true;
        }

        return $kinds;
    }

    /**
     * The kinds of a text: its own, and those of what follows a substitution in it (`out=$(check || true)`): a check there runs apart from the statement, and the
     * recognizer reads no substitution, so the text after the first one is read as a command of its own, which can only add kinds.
     *
     * @return list<string>
     */
    private static function recognize(string $text): array
    {
        $kinds = [...self::invoked($text), ...self::detached($text)];
        $open = min(strpos($text . '$(', '$('), strpos($text . '`', '`'));
        if ($open < strlen($text)) {
            $inner = substr($text, $open + 1);
            $kinds = [...$kinds, ...self::invoked($inner)];
        }

        return array_values(array_unique($kinds));
    }

    /**
     * The kinds of a check that a detached container runs (`docker run -d img phpstan`): the recognizer reads no invocation in it, because the container is left
     * running and its status is lost, but the script has a copy of the check that does not gate, and every other copy of its kind is then not credited
     * (as for `C || true`). The command is read again with the flag taken out.
     *
     * @return list<string>
     */
    private static function detached(string $text): array
    {
        if (preg_match('~\b(?:docker|podman|docker-compose)\b[^|;&]*\s-(?:-detach|[a-zA-Z]*d[a-zA-Z]*)(?=\s)~', $text) !== 1) {
            return [];
        }
        $plain = (string) preg_replace('~(\s)-(?:-detach|([a-zA-Z]*)d([a-zA-Z]*))(?=\s)~', '$1-$2$3', $text);
        $plain = (string) preg_replace('~\s-(?=\s)~', '', $plain);

        return self::invoked($plain);
    }

    /** @return list<string> the kinds of the checks a command invokes, gating or behind a mask */
    public static function invoked(string $text): array
    {
        return [...Shell::recognizeChecks($text), ...Shell::recognizeMaskedChecks($text)];
    }

    /** A statement is read: when it is a `cd`, count it, and count it as leaving the checkout when its target is not a literal directory of it ({@see GrammarTests::cdTarget()}). */
    public function noteCd(string $text): void
    {
        if (GrammarCommands::isCd($text)) {
            $this->cds++;
            $this->left += GrammarTests::cdTarget($text) === null ? 1 : 0;
        }
    }

    /** Whether a statement text runs a check of any kind (the memo of {@see self::kindsOf()}, with no line noted). */
    public function isCheckText(string $text): bool
    {
        return ($this->memo[$text] ??= self::recognize($text)) !== [];
    }

    /** Whether any statement of the script names the path, a parent of it or a child of it ({@see GrammarPaths}). */
    public function touches(string $path): bool
    {
        return $this->paths()->touches($path);
    }

    /** The paths the statements of the script name ({@see GrammarPaths}), read once. */
    public function paths(): GrammarPaths
    {
        return $this->paths ??= new GrammarPaths($this);
    }

    /**
     * Whether a pipeline has a stage that runs a check.
     *
     * @param list<array<string, mixed>> $unit
     */
    public function hasCheck(array $unit): bool
    {
        foreach ($unit as $stage) {
            if (isset($stage['x']) && $this->kindsOf($stage['x'], $stage['ln']) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * The text of a list that is one command, or `null`.
     *
     * @param array<string, mixed> $n
     */
    public static function loneText(array $n): ?string
    {
        $one = ($n['t'] ?? '') === 'list' && count($n['units']) === 1 && count($n['units'][0]) === 1;

        return $one && isset($n['units'][0][0]['x']) ? (string) $n['units'][0][0]['x'] : null;
    }
}
