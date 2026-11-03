<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * CI actions that run a check kind (no upstream file): a small verified
 * table — a verified set, not an exhaustive one; an action that is not listed is
 * not recognized. An action step is the CI enforcement point itself, so it counts like
 * a CI step invoking the check directly, located at the workflow. Matching is
 * on `<slug>@` (case-insensitive), and `docker://` forms for the Oskar images.
 * A step the walker collected as non-gating (`continue-on-error`, a literal
 * `if: false`, a manual workflow) is a non-gating use and only configures the kind. The security-checker action is a catalog
 * tool ({@see ToolCatalog}), not a check kind.
 */
final class CiActions
{
    /** Check kind => action slugs. */
    private const KINDS = [
        Shell::TEST => ['php-actions/phpunit'],
        Shell::TYPECHECK => ['php-actions/phpstan', 'OskarStark/phpstan-ga'],
        Shell::LINT => ['php-actions/phpcs', 'php-actions/phpmd', 'aglipanci/laravel-pint-action', 'OskarStark/php-cs-fixer-ga', '10up/wpcs-action', 'overtrue/phplint'],
    ];

    /** The check kind a `uses:` value runs, or `null`. */
    public static function kindOf(string $uses): ?string
    {
        foreach (self::KINDS as $kind => $slugs) {
            foreach ($slugs as $slug) {
                if (preg_match('~^(?:docker://)?' . preg_quote($slug, '~') . '(?:@|:|$)~i', $uses) === 1) {
                    return $kind;
                }
            }
        }

        return null;
    }
}
