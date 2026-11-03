<?php

declare(strict_types=1);

namespace Trellis\Metrics;

use RangeException;

/**
 * Port of src/metrics/duplication-index-input.ts — exact integer alphabet
 * ranking with distinct file terminators.
 *
 * Ranks the exact integer alphabet and places a unique positive terminator
 * below every token rank. Zero is reserved for the suffix sorter's global
 * sentinel, so an input token kind of zero remains ordinary content. File
 * start/end/owner arrays retain source mapping, including empty files. Stream
 * and token totals are checked before combined allocation. The alphabet map
 * reserves two numeric cells per entry; its sorted key buffer is separately
 * reserved.
 */
final class DuplicationIndexInput
{
    /** @param list<TokenStream> $streams */
    public static function rankTokenStreams(array $streams, DuplicationWork $work): RankedTokens
    {
        $tokenCount = self::preflight($streams, $work);
        $ranks = self::alphabet($streams, $work);
        $streamCount = count($streams);
        $length = $tokenCount + $streamCount;
        $work->reserve(2 * $length);
        $tokens = [];
        $fileOf = [];
        $fileStart = $work->array($streamCount);
        $fileEnd = $work->array($streamCount);
        $cursor = 0;
        foreach ($streams as $file => $stream) {
            $kinds = $stream->kinds;
            $count = count($kinds);
            $work->charge(4);
            $fileStart[$file] = $cursor;
            $paid = 0;
            for ($i = 0; $i < $count; $i++) {
                if ($i === $paid) {
                    $paid = $work->prepay($i, $count, 4);
                }
                $tokens[] = $ranks[$kinds[$i]];
                $fileOf[] = $file;
            }
            $cursor += $count;
            $fileEnd[$file] = $cursor;
            $tokens[] = $file + 1;
            $fileOf[] = $file;
            $cursor++;
        }
        $work->release(count($ranks) * 2);
        $work->checkpoint();

        return new RankedTokens($tokens, $fileOf, $fileStart, $fileEnd, $tokenCount, count($ranks) + $streamCount);
    }

    /** @param list<TokenStream> $streams */
    private static function preflight(array $streams, DuplicationWork $work): int
    {
        $work->enter('input');
        if (count($streams) > $work->limits['maxStreams']) {
            $work->stop('maxStreams', $work->limits['maxStreams']);
        }
        $count = 0;
        foreach ($streams as $stream) {
            $work->charge();
            $count += count($stream->kinds);
            $work->inputTokens = max($work->inputTokens, $count);
            if ($count > $work->limits['maxTokens']) {
                $work->stop('maxTokens', $work->limits['maxTokens']);
            }
        }

        return $count;
    }

    /**
     * Rank every distinct kind above the stream terminators, in ascending
     * kind order.
     *
     * @param list<TokenStream> $streams
     * @return array<int, int> kind => rank
     */
    private static function alphabet(array $streams, DuplicationWork $work): array
    {
        $ranks = [];
        foreach ($streams as $stream) {
            $kinds = $stream->kinds;
            $count = count($kinds);
            $work->charge();
            $paid = 0;
            for ($i = 0; $i < $count; $i++) {
                if ($i === $paid) {
                    $paid = $work->prepay($i, $count, 1);
                }
                $kind = $kinds[$i];
                if (!is_int($kind) || $kind < 0 || $kind > 0x7fffffff) {
                    throw new RangeException('Expected nonnegative integer token kinds');
                }
                if (!isset($ranks[$kind])) {
                    $work->reserve(2);
                    $ranks[$kind] = 0;
                }
            }
        }
        $work->reserve(count($ranks));
        $work->charge(count($ranks));
        $keys = array_keys($ranks);
        usort($keys, static function (int $a, int $b) use ($work): int {
            $work->charge();

            return $a <=> $b;
        });
        $base = count($streams) + 1;
        $work->charge(count($keys));
        foreach ($keys as $i => $key) {
            $ranks[$key] = $base + $i;
        }
        $work->release(count($keys));

        return $ranks;
    }
}
