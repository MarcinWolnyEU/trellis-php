<?php

declare(strict_types=1);

namespace Corpus\BranchGrowth;

final class Grade
{
    public static function letter(int $score): string
    {
        $out = 'F';
        if ($score < 0) {
            return 'invalid';
        }
        if ($score >= 10) {
            $out = 'E';
        } elseif ($score < 5) {
            $out = 'F-';
        }
        switch (intdiv($score, 20)) {
            case 1:
                $out = 'D';
                break;
            case 2:
                $out = 'C-';
                break;
            default:
                break;
        }
        while ($out === 'C-' && $score > 55) {
            $out = 'C';
        }
        for ($cut = 60; $cut <= 90; $cut += 10) {
            if ($score >= $cut) {
                $out = "B{$cut}";
            }
        }
        if ($score > 92 && $score <= 96) {
            $out = 'A-';
        }
        if ($score > 96) {
            $out = 'A';
        }
        return $score >= 100 ? 'A+' : $out;
    }
}
