<?php

declare(strict_types=1);

namespace Trellis\Contract\Schema;

/**
 * The schema factory — peer of zod's `z` namespace, covering exactly the
 * constructors upstream uses (`z.string()`, `z.number()`, `z.boolean()`,
 * `z.literal()`, `z.enum()`, `z.array()`, `z.tuple()`, `z.object()`,
 * `z.strictObject()`, `z.record()`, `z.partialRecord()`, `z.union()`,
 * `z.discriminatedUnion()`, `z.unknown()`, `z.iso.datetime()`).
 *
 * Porting a schema is mechanical:
 *
 *     z.strictObject({ id: dottedIdSchema, value: z.number().int().optional() })
 *     Z::strictObject(['id' => Primitives::dottedId(), 'value' => Z::number()->int()->optional()])
 *
 * Regex arguments are JS regex **sources** without delimiters
 * (`Z::string()->regex('^[a-z]+$', 'message')`).
 */
final class Z
{
    public static function string(): StringSchema
    {
        return new StringSchema();
    }

    public static function number(): NumberSchema
    {
        return new NumberSchema();
    }

    public static function boolean(): BooleanSchema
    {
        return new BooleanSchema();
    }

    /** `z.literal(value)` (or `z.literal([a, b])` with several values). */
    public static function literal(mixed $value): LiteralSchema
    {
        return new LiteralSchema(is_array($value) ? array_values($value) : [$value]);
    }

    /** @param list<string> $values */
    public static function enum(array $values): EnumSchema
    {
        return new EnumSchema($values);
    }

    public static function array(Schema $element): ArraySchema
    {
        return new ArraySchema($element);
    }

    /** @param list<Schema> $items */
    public static function tuple(array $items): TupleSchema
    {
        return new TupleSchema($items);
    }

    /**
     * `z.object(shape)`: unknown keys are stripped.
     *
     * @param array<string, Schema> $shape
     */
    public static function object(array $shape): ObjectSchema
    {
        return new ObjectSchema($shape, ObjectSchema::STRIP);
    }

    /**
     * `z.strictObject(shape)`: unknown keys are rejected.
     *
     * @param array<string, Schema> $shape
     */
    public static function strictObject(array $shape): ObjectSchema
    {
        return new ObjectSchema($shape, ObjectSchema::STRICT);
    }

    /**
     * `z.looseObject(shape)`: unknown keys pass through.
     *
     * @param array<string, Schema> $shape
     */
    public static function looseObject(array $shape): ObjectSchema
    {
        return new ObjectSchema($shape, ObjectSchema::LOOSE);
    }

    public static function record(Schema $key, Schema $value): RecordSchema
    {
        return new RecordSchema($key, $value, false);
    }

    public static function partialRecord(Schema $key, Schema $value): RecordSchema
    {
        return new RecordSchema($key, $value, true);
    }

    /** @param list<Schema> $options */
    public static function union(array $options): UnionSchema
    {
        return new UnionSchema($options);
    }

    /** @param list<ObjectSchema> $options */
    public static function discriminatedUnion(string $discriminator, array $options): DiscriminatedUnionSchema
    {
        return new DiscriminatedUnionSchema($discriminator, $options);
    }

    public static function unknown(): UnknownSchema
    {
        return new UnknownSchema();
    }

    public static function any(): UnknownSchema
    {
        return new UnknownSchema();
    }

    /** `z.iso.datetime()`: an ISO-8601 UTC datetime string (`…Z`). */
    public static function isoDatetime(): StringSchema
    {
        return (new StringSchema())->datetime();
    }
}
