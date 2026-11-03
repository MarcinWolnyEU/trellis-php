<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * What the shell analysis reads and keeps (no upstream file): the caps past which a command is not read, and the
 * first words some recognizer can match. {@see ShellSegments} filters by these and {@see Shell} matches on them, so
 * they live in neither.
 */
final class ShellWords
{
    /** The longest command text the recognizers read (16 KiB); a longer one recognizes nothing. */
    public const MAX_COMMAND_BYTES = 16384;
    /** The most whitespace-separated words a command may have; a command with more recognizes nothing. */
    public const MAX_COMMAND_WORDS = 1024;

    /**
     * The first words (without directory or extension) some recognizer can match: the three check kinds, the
     * coverage and runner checks, and every {@see ToolCatalog} command.
     */
    private const TOOL_WORDS = 'pest phpunit simple-phpunit paratest kahlan codecept behat tester phpspec infection artisan run-tests '
        . 'make castor phpcs phpcbf pint parallel-lint phpmnd jsonlint editorconfig-checker phpcheckstyle phpmd php-cs-fixer mago ecs ec php '
        . 'psalm phan exakat phpstan phpcpd jscpd phing robo deptrac composer composer-normalize composer-require-checker '
        . 'composer-unused validate-prefer-lowest zap-baseline zap-full-scan zap-api-scan zap sqlmap rector phpmetrics phpqa '
        . 'php-semver-checker codeclimate phpbench blackfire';

    /** First words besides {@see self::TOOL_WORDS} that hook inspection matches at the start of a candidate. */
    private const HOOK_WORDS = 'lefthook pre-commit grumphp captainhook cghooks';

    /**
     * Whether `$command` is over the caps (bytes or words) beyond which it is not read at all: it has no
     * candidates, and a CI file holding one gets an `issue` ({@see CiConfigs}).
     */
    public static function exceedsCaps(string $command): bool
    {
        return strlen($command) > self::MAX_COMMAND_BYTES
            || (strlen($command) > self::MAX_COMMAND_WORDS && preg_match_all('~\S+~', $command) > self::MAX_COMMAND_WORDS);
    }

    /**
     * Whether a candidate is worth keeping: its first word is a tool word or a hook word, or it is a script
     * reference (`@name`). Everything else (`echo`, `git`, `cd`, …) can match no recognizer, so the analysis memo
     * stores nothing for it and later passes cost a lookup.
     */
    public static function retains(string $candidate): bool
    {
        if (str_starts_with($candidate, '@')) {
            return true;
        }

        return self::startsWithTool($candidate) || isset(self::hookWords()[self::firstWord($candidate)]);
    }

    /** Whether the first word of a candidate is one some recognizer can match. */
    public static function startsWithTool(string $candidate): bool
    {
        return isset(self::toolWords()[self::firstWord($candidate)]);
    }

    /** The first word of a candidate without its directory and its `.phar`/`.py`/`.sh`/`.php` extension. */
    public static function firstWord(string $candidate): string
    {
        $word = substr($candidate, 0, strcspn($candidate, " \t\n"));

        return (string) preg_replace('~\.(?:phar|py|sh|php)$~', '', basename($word));
    }

    /** @return array<string, int> the known first words as a set */
    private static function toolWords(): array
    {
        static $words = null;

        return $words ??= array_flip(explode(' ', self::TOOL_WORDS));
    }

    /** @return array<string, int> */
    private static function hookWords(): array
    {
        static $words = null;

        return $words ??= array_flip(explode(' ', self::HOOK_WORDS));
    }
}
