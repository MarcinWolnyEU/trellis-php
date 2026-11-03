<?php

declare(strict_types=1);

namespace Trellis\PhpSecurity;

/**
 * CVSS qualitative severity ratings (FIRST CVSS v3.1/v4.0 §Qualitative
 * Severity Rating Scale) — no upstream peer.
 */
final class Severity
{
    /** Ratings from most to least severe; the order is the display order. */
    public const RATINGS = ['Critical', 'High', 'Medium', 'Low', 'None'];

    /** The rating for a CVSS base score (9.0+ Critical, 7.0+ High, 4.0+ Medium, 0.1+ Low). */
    public static function rating(float $score): string
    {
        return match (true) {
            $score >= 9.0 => 'Critical',
            $score >= 7.0 => 'High',
            $score >= 4.0 => 'Medium',
            $score > 0.0 => 'Low',
            default => 'None',
        };
    }

    /** Sort position of a rating (0 = Critical); unknown ratings sort last. */
    public static function rank(string $rating): int
    {
        $index = array_search($rating, self::RATINGS, true);

        return $index === false ? count(self::RATINGS) : $index;
    }
}
