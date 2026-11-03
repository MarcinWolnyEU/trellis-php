<?php

declare(strict_types=1);

namespace Trellis\Scripts;

use ArrayObject;
use stdClass;

/**
 * Where {@see JsonSchema} stands while it validates (no upstream peer; split
 * from JsonSchema.php): the schema object being applied, the JSON pointer of
 * the instance it is applied to, the root schema that local `$ref`s resolve
 * against, and the error list that violations go to.
 *
 * A scope for a resolved `$ref` or for a member of the instance shares the
 * error list; an {@see self::isolated()} scope keeps its own, so a combinator
 * (`not`, `allOf`, `anyOf`, `oneOf`) can weigh a subschema's violations
 * before it reports anything.
 *
 * @internal
 */
final class JsonSchemaScope
{
    /** @param ArrayObject<int, string> $errors */
    private function __construct(
        public readonly stdClass $schema,
        private readonly string $path,
        public readonly stdClass $root,
        private readonly ArrayObject $errors,
    ) {}

    /** A whole document: `$schema` is also the root, the instance is the document root, no violations yet. */
    public static function document(stdClass $schema): self
    {
        return new self($schema, '', $schema, new ArrayObject());
    }

    /** `$schema` (a resolved `$ref`) applied to the same instance, reporting into the same list. */
    public function withSchema(stdClass $schema): self
    {
        return new self($schema, $this->path, $this->root, $this->errors);
    }

    /** `$schema` applied to the member `$name` (a property name or an array index), reporting into the same list. */
    public function member(string|int $name, stdClass $schema): self
    {
        return new self($schema, $this->memberPath($name), $this->root, $this->errors);
    }

    /** `$schema` applied to the same instance with an error list of its own. */
    public function isolated(stdClass $schema): self
    {
        return new self($schema, $this->path, $this->root, new ArrayObject());
    }

    /** Record a violation of the instance as `<json pointer>: <message>`. */
    public function fail(string $message): void
    {
        $this->errors->append($this->pointer() . ": {$message}");
    }

    /** Record a violation of the member `$name` of the instance. */
    public function failMember(string|int $name, string $message): void
    {
        $this->errors->append($this->memberPath($name) . ": {$message}");
    }

    /** @param list<string> $errors violations an isolated scope collected, kept in order */
    public function record(array $errors): void
    {
        foreach ($errors as $error) {
            $this->errors->append($error);
        }
    }

    /** @return list<string> one `<json pointer>: <message>` per violation, in the order found */
    public function errors(): array
    {
        return array_values($this->errors->getArrayCopy());
    }

    /** The JSON pointer of the instance, `/` for the document root. */
    public function pointer(): string
    {
        return $this->path === '' ? '/' : $this->path;
    }

    /** The JSON pointer of a member: `~` and `/` in its name escaped as `~0` / `~1`. */
    private function memberPath(string|int $name): string
    {
        return "{$this->path}/" . str_replace(['~', '/'], ['~0', '~1'], (string) $name);
    }
}
