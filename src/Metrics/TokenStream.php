<?php

declare(strict_types=1);

namespace Trellis\Metrics;

/**
 * Port of the `TokenStream` interface of src/metrics/duplication.ts: the
 * normalized token stream of one parsed file (see {@see Duplication} for the
 * normalization rules). Internal detector input, never serialized.
 */
final readonly class TokenStream
{
    /**
     * @param string $path repo-relative POSIX path
     * @param string $packagePath owning package root from discovery
     * @param string $sourceSet discovery source set
     * @param list<int> $kinds normalized token kinds in document order (nonnegative integers)
     * @param list<int> $startLines 1-based line of each token's start
     * @param list<int> $endLines 1-based line of each token's end (its last byte)
     */
    public function __construct(
        public string $path,
        public string $packagePath,
        public string $sourceSet,
        public array $kinds,
        public array $startLines,
        public array $endLines,
    ) {}

    /** A copy with another path and source set (test helper peer of `{ ...stream, path, sourceSet }`). */
    public function with(?string $path = null, ?string $sourceSet = null): self
    {
        return new self(
            $path ?? $this->path,
            $this->packagePath,
            $sourceSet ?? $this->sourceSet,
            $this->kinds,
            $this->startLines,
            $this->endLines,
        );
    }
}
