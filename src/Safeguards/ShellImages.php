<?php

declare(strict_types=1);

namespace Trellis\Safeguards;

/**
 * Whether the container image a CI job runs in ships bash (no upstream file; round 21). GitLab Runner and GitHub's container jobs run a script with
 * `bash` when the image has it and with `/bin/sh` (dash, or busybox ash on Alpine) when it does not; {@see CreditGrammar} reads only the productions
 * of POSIX sh for a shell that may be `/bin/sh`. The list is closed: an image is known to have bash only when its repository is one of the Debian,
 * Ubuntu and Red Hat based images below (with a tag that does not name Alpine, BusyBox or a distroless base), or one of the CI images of a vendor
 * (`cimg/…`); an image with a variable in its tag, one that is not a string, and every other image has no bash for the grammar's purposes. The name of
 * the repository may have a variable after the word of a family (`php-$VERSION-apache`).
 */
final class ShellImages
{
    /** The repositories (the last path component) whose images are Debian, Ubuntu or Red Hat based and ship bash. */
    private const FAMILIES = 'php ubuntu debian node python ruby golang openjdk maven gradle centos rockylinux almalinux fedora amazonlinux bash wordpress drupal';
    /** The namespaces whose images are built on Debian or Ubuntu with bash. */
    private const NAMESPACES_RE = '~^(?:cimg|circleci|jenkins)/~';
    private const NO_BASH_RE = '~alpine|busybox|distroless|scratch|minimal|micro|chainguard|wolfi~';

    /** Whether the image is known to ship bash. @param mixed $image a string, or a map with the image in its `name` */
    public static function hasBash(mixed $image): bool
    {
        $image = is_array($image) ? ($image['name'] ?? null) : $image;
        if (!is_string($image) || strlen($image) > 256 || preg_match(self::NO_BASH_RE, strtolower($image)) === 1) {
            return false;
        }
        $path = (string) preg_replace('~^[^/$]*[.:][^/]*/~', '', strtolower(trim($image)));
        $name = (string) preg_replace('~[:@].*$~', '', $path);

        return self::fixedTag(substr($path, strlen($name)), $name) && self::knownFamily($name);
    }

    /** A variable in the tag may name any variant (`php:$TAG`), and a name that is only a variable names anything. */
    private static function fixedTag(string $tag, string $name): bool
    {
        return !str_contains($tag, '$') && !($name !== '' && $name[0] === '$' && !str_contains($name, '/'));
    }

    private static function knownFamily(string $name): bool
    {
        $repository = (string) preg_replace('~^.*/~', '', $name);
        $families = str_replace(' ', '|', self::FAMILIES);

        return preg_match(self::NAMESPACES_RE, $name) === 1 || preg_match('~^(?:' . $families . ')(?:[-_.$]|$)~', $repository) === 1;
    }

    /** The {@see CiCommands} mode of a shell run in `$image`: none when bash is there, {@see CiCommands::POSIX_SH} (and no `pipefail`) when it may not be. */
    public static function modes(mixed $image): int
    {
        return self::hasBash($image) ? 0 : CiCommands::POSIX_SH | CiCommands::NO_PIPEFAIL;
    }
}
