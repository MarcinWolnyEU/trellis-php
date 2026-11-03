<?php

declare(strict_types=1);

namespace Trellis\Contract\Schema;

/**
 * `z.union([a, b, …])`: the first option that parses cleanly wins. When all
 * fail and exactly one option failed without aborting, its issues are
 * reported (zod 4); otherwise one `invalid_union` issue ("Invalid input").
 */
final class UnionSchema extends Schema
{
    /** @var list<Schema> */
    private readonly array $options;

    /** @param list<Schema> $options */
    public function __construct(array $options)
    {
        $this->options = array_values($options);
    }

    protected function parseValue(Payload $payload): Payload
    {
        if (count($this->options) === 1) {
            return $this->options[0]->run($payload);
        }
        $results = [];
        foreach ($this->options as $option) {
            $result = $option->run(new Payload($payload->value));
            if ($result->issues === []) {
                $payload->value = $result->value;

                return $payload;
            }
            $results[] = $result;
        }
        $nonAborted = array_values(array_filter($results, static fn(Payload $result): bool => !self::aborted($result)));
        if (count($nonAborted) === 1) {
            $merged = $nonAborted[0];
            array_unshift($merged->issues, ...$payload->issues);

            return $merged;
        }
        self::addIssue($payload, ['code' => 'invalid_union', 'input' => $payload->value]);

        return $payload;
    }

    /** @return list<Schema> */
    public function options(): array
    {
        return $this->options;
    }

    public function isOptionalIn(): bool
    {
        foreach ($this->options as $option) {
            if ($option->isOptionalIn()) {
                return true;
            }
        }

        return false;
    }

    public function isOptionalOut(): bool
    {
        foreach ($this->options as $option) {
            if ($option->isOptionalOut()) {
                return true;
            }
        }

        return false;
    }

    public function dump(mixed $value): mixed
    {
        if (!is_array($value) && !is_object($value)) {
            return $value;
        }
        foreach ($this->options as $option) {
            if ($option->accepts($value)) {
                return $option->dump($value);
            }
        }

        return $value;
    }
}
