<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * Why a Travis file is not read as a whole (no upstream file; round 25). Travis does not refuse a file for an unknown key or a value of another type: it
 * repairs or drops what it does not know (docs, "Build Config Validation"), so what runs is not what the file says where the file is not of the types
 * travis-yml defines. The keys {@see TravisWalker} reads must hold the types it reads ({@see self::TABLE}: the phases, `if:`, `env:`, `os:`, `dist:`,
 * `language:`, `jobs:`/`matrix:` and their entries, `stages:`, `branches:`); a value of another type costs the credit of the whole file. Travis keys
 * the walker does not read (and misspelled keys Travis repairs, an open item) are not looked at.
 */
final class TravisRefusal
{
    private const STRINGS = ['or', 'str', ['list', 'scalar']];
    private const PHASES = ['before_install', 'install', 'before_script', 'script', 'after_success', 'after_failure', 'after_script', 'before_deploy', 'after_deploy', 'before_cache'];
    private const TABLE = [
        'strings' => self::STRINGS,
        'phase' => ['or', 'scalar', 'null', ['list', ['or', 'scalar', 'null']]],
        'if' => ['or', 'str', 'bool'],
        'env' => ['or', 'str', 'null', ['list', 'any'], ['map', ['global' => 'any', 'jobs' => 'any', 'matrix' => 'any'], 'null' => true]],
        'entry' => ['or', 'scalar', ['dict', 'any']],
        'jobs' => ['or', ['list', ['dict', 'any']], ['map', ['include' => ['list', '@entry'], 'exclude' => ['list', '@entry'], 'allow_failures' => ['list', '@entry'],
            'fast_finish' => ['or', 'bool', 'str']], 'null' => true]],
        'stages' => ['list', ['or', 'str', ['map', ['name' => 'str', 'if' => '@if'], 'null' => true]]],
        'branches' => ['map', ['only' => self::STRINGS, 'except' => self::STRINGS], 'null' => true],
    ];

    /**
     * Why the file is not read as a whole, or `null`.
     *
     * @param array<array-key, mixed> $data
     */
    public static function of(array $data, CiBudget $budget): ?string
    {
        $spec = ['map', [
            'if' => '@if', 'env' => '@env', 'os' => self::STRINGS, 'dist' => self::STRINGS, 'language' => self::STRINGS, 'jobs' => '@jobs', 'matrix' => '@jobs', 'stages' => '@stages',
            'branches' => '@branches', 'conditions' => 'str',
        ] + array_fill_keys(self::PHASES, '@phase'), 'other' => 'any', 'null' => true];
        $wrong = CiSchema::check($data, $spec, self::TABLE, $budget);
        foreach (['include', 'exclude', 'allow_failures'] as $key) {
            foreach (CiWalk::list(CiWalk::map($data['jobs'] ?? $data['matrix'] ?? null)[$key] ?? null) as $i => $entry) {
                $wrong ??= is_array($entry) ? CiSchema::check($entry, ['map', ['if' => '@if', 'env' => '@env', 'stage' => 'str', 'name' => 'str', 'os' => self::STRINGS, 'dist' => self::STRINGS,
                    'language' => self::STRINGS] + array_fill_keys(self::PHASES, '@phase'), 'other' => 'any', 'null' => true], self::TABLE, $budget, "jobs.{$key}[{$i}]") : null;
            }
        }

        return $wrong === null ? null : "{$wrong} is of a type that is not read";
    }
}
