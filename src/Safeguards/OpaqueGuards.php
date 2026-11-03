<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * Which tests of a script depend on the environment it runs in (no upstream file; round 19, narrowing the allow-list of
 * {@see ScriptDoubts}). A check behind such a guard runs whenever the guard lets it: `if [ -f composer.json ]; then check; fi`,
 * `[ "$PHP" = 8.3 ] && check`, `command -v check >/dev/null && check`, `[ -n "$SKIP" ] && exit 0` before the check. The reading does
 * not know what the environment holds, so the guard is opaque and the check keeps its credit.
 *
 * A test is opaque when it is a `[ … ]`, `[[ … ]]` or `test` whose outcome rests on a file (`-f`, `-d`, `-e`, `-x`, `-s`, `-r`, …), on a
 * variable the script has not assigned before that point (an environment variable) or on a command substitution, or when it is
 * `command -v`, `which`, `type` or `grep -q`. It is not opaque when it is constant (`[[ -n x ]]`, `[ 1 = 1 ]`), or when it reads the status
 * of a command (`$?`, `$!`, `PIPESTATUS`, `rc`, `status`, `failed`, …) or a variable the script assigned: that is deterministic given what
 * the script ran, and the status analysis reads it.
 */
final class OpaqueGuards
{
    /** The operators of a file test. */
    private const FILE_TEST_RE = '~(?<![\w$-])-(?:[bcdefghkLNOGprsStuwx]|nt|ot|ef)(?=\s)~';
    /** The names that hold the status of a command. */
    private const STATUS_NAME_RE = '~^(?:[?!]|rc|ret|retval|status|exit_?code|failed|failure|result|res|err|errors?|code|PIPESTATUS)$~i';
    /** A command that asks the environment. */
    private const PROBE_RE = '~^(?:command\s+-[vV]|which|type|grep\s+-[A-Za-z]*q)(?:\s|$)~';
    private const TEST_RE = '~^(?:\[\[?|test)(?:\s|$)~';

    /** @var array<string, bool> the variables the script has assigned so far, each whether its value comes from the environment (under a guard, or from a substitution or an environment variable) */
    private array $assigned = [];

    /** Whether the command `$text` (a segment, with a leading `!` allowed) is a test that depends on the environment. */
    public function isTest(string $text): bool
    {
        $text = ltrim($text, "! \t");

        return preg_match(self::PROBE_RE, $text) === 1 || (preg_match(self::TEST_RE, $text) === 1 && $this->environmental($text));
    }

    /**
     * Whether `$text` is a test that is not opaque: a constant, or one on the status of a command or on a variable the script assigned. As a statement
     * of its own (`test -n "$rc"`, `[ $rc -ne 0 ]`) it stops the script under `errexit` when it is false, and nothing says what it is.
     */
    public function isDeterministicTest(string $text): bool
    {
        $text = ltrim($text, "! 	");

        return preg_match(self::TEST_RE, $text) === 1 && !$this->environmental($text);
    }

    /**
     * Remember the variables `$text` assigns (`x=1`, `export x=1`, `read x`, `for x in …`): they are not the environment any more, unless the
     * assignment is behind an opaque guard (`[ -d app ] && DIRS=app/`) or takes its value from a substitution or from the environment, in which
     * case a test of the variable is still a test of the environment.
     */
    public function track(string $text, bool $guarded = false): void
    {
        $fromEnvironment = $guarded || str_contains($text, '$(') || str_contains($text, '`') || $this->readsEnvironment($text);
        if (preg_match_all('~(?<![\w$-])([A-Za-z_]\w*)\+?=~', $text, $found) > 0) {
            foreach ($found[1] as $name) {
                $this->assigned[$name] = $fromEnvironment || ($this->assigned[$name] ?? false);
            }
        }
        if (preg_match('~^(?:read\s+(?:-\S+\s+)*|for\s+|getopts\s+\S+\s+|mapfile\s+(?:-\S+\s+)*)([A-Za-z_]\w*)~', $text, $named) === 1) {
            $this->assigned[$named[1]] = $fromEnvironment;
        }
    }

    /** Whether `$text` expands a variable that is not the status of a command and that the script has not assigned from fixed values. */
    private function readsEnvironment(string $text): bool
    {
        preg_match_all('~\$\{?([A-Za-z_]\w*)~', $text, $found);
        foreach ($found[1] as $name) {
            if (preg_match(self::STATUS_NAME_RE, $name) !== 1 && ($this->assigned[$name] ?? true)) {
                return true;
            }
        }

        return false;
    }

    private function environmental(string $text): bool
    {
        if (str_contains($text, '$(') || str_contains($text, '`')) {
            return true;
        }
        preg_match_all('~\$\{?([A-Za-z_]\w*|[?!#@*])~', $text, $found);
        foreach ($found[1] as $name) {
            if (preg_match(self::STATUS_NAME_RE, $name) === 1 || ($this->assigned[$name] ?? null) === false) {
                return false;
            }
        }

        return $found[1] !== [] || preg_match(self::FILE_TEST_RE, $text) === 1;
    }
}
