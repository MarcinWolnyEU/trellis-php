<?php

declare(strict_types=1);

namespace Trellis\Cli;

use Closure;
use Trellis\Support\Json;

/**
 * Port of the `Rendered` interface of src/cli/output.ts — the three rendered
 * variants of a command's result; {@see Output::emit()} picks one by format.
 *
 * Each variant may be given lazily (a `Closure` returning the text) so a run
 * renders only the variant it emits. `json` is the value to serialize
 * (`JSON.stringify(json, null, 2)` → {@see Json::pretty()}), or a `Closure`
 * returning the already-encoded JSON text — used where the value carries
 * contract maps that must print `{}` when empty (the §6.4 report through its
 * schema `dump()`).
 */
final readonly class Rendered
{
    /**
     * @param string|Closure(): string $human
     * @param mixed $json a JSON-serializable value, or Closure(): string returning encoded JSON
     * @param string|Closure(): string $md
     */
    public function __construct(
        private string|Closure $human,
        private mixed $json,
        private string|Closure $md,
    ) {}

    public function human(): string
    {
        return \is_string($this->human) ? $this->human : ($this->human)();
    }

    public function md(): string
    {
        return \is_string($this->md) ? $this->md : ($this->md)();
    }

    /** The JSON text (two-space indented, no trailing newline guarantee). */
    public function json(): string
    {
        return $this->json instanceof Closure ? ($this->json)() : Json::pretty($this->json);
    }
}
